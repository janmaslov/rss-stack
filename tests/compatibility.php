<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$settings = FreshRSS_Context::userConf();
$settings->extensions_enabled = ['RSS Curation' => true, 'LLM Classification' => true];
$settings->save();
Minz_ExtensionManager::enableByList($settings->extensions_enabled, 'user');
foreach (array_keys($settings->extensions_enabled) as $name) {
    check(Minz_ExtensionManager::isExtensionEnabled($name), "$name did not load");
}

$prompt = "Keep: It contains reporting.\nSkip: It is a promotion.\nSkip [Other publication]: It is commentary."
    . "\n--- Article ---\nFeed: {feed_name}\nTitle: {title}\nArticle: {content}";
configure('LLM Classification', ['api_url' => 'http://127.0.0.1:8189/v1', 'user_prompt' => $prompt,
    'model' => 'd3-flash', 'enable_tags' => '1', 'tag_prefix' => 'rss-curation-decision-',
    'allowed_tags' => "include\nexclude", 'search_filter' => '#rss-curation-classify', 'max_content_length' => '4000']);
$categories = FreshRSS_Factory::createCategoryDao();
$blogs = $categories->addCategory(['name' => 'Blogs']);
configure('RSS Curation', ['scope' => 'category', 'id' => (string)$blogs, 'filter' => 'off']);

// Native names may arrive as plain text or as already encoded feed metadata.
$categoryId = $categories->addCategory(['name' => 'R&D <Draft>']);
$escapedName = 'Research &amp; development';
$sampleId = FreshRSS_Factory::createFeedDao()->addFeed(['category' => $categoryId, 'name' => $escapedName,
    'url' => 'http://127.0.0.1:8190/feeds/unused', 'website' => '', 'description' => '', 'lastUpdate' => 0]);
$view = Minz_ExtensionManager::findExtension('RSS Curation');
$page = Dom\HTMLDocument::createFromString($view->getConfigureView(), LIBXML_NOERROR, 'UTF-8');
$labels = array_map(static fn($node) => $node->textContent, iterator_to_array($page->querySelectorAll('h2, legend')));
check(in_array('R&D <Draft>', $labels, true) && in_array('Research & development', $labels, true), 'Settings lost a category or subscription display name');
FreshRSS_Factory::createFeedDao()->updateFeed($sampleId, ['category' => $blogs]);
$categories->deleteCategory($categoryId);
$page = Dom\HTMLDocument::createFromString($view->getConfigureView(), LIBXML_NOERROR, 'UTF-8');
check(count($page->querySelectorAll('h2')) === count($categories->listSortedCategories())
    && !str_contains($page->body->textContent, 'R&D <Draft>'), 'Settings retained the removed category');
echo "PASS  settings reflect new and deleted categories and preserve display names\n";

$tags = FreshRSS_Factory::createTagDao();
$include = $tags->addTag(['name' => 'Include', 'attributes' => '{}']);
$exclude = $tags->addTag(['name' => 'Exclude', 'attributes' => '{}']);
$token = bin2hex(random_bytes(20));
$settings->queries = [['name' => 'Curated', 'get' => 'a', 'state' => FreshRSS_Entry::STATE_ALL,
    'search' => '(!label:"Exclude" #rss-curation-always) OR (!label:"Exclude" #rss-curation-classify #rss-curation-decision-include) OR (!label:"Exclude" label:"Include")',
    'shareRss' => true, 'token' => $token]];
$settings->save();

$feeds = FreshRSS_Factory::createFeedDao();
$cases = [
    // Category, retrieve full text, feed filter, expected tag
    'pass' => [$blogs, false, 'inherit', 'always'],
    'enrich-only' => [$blogs, true, 'inherit', 'always'],
    'filter-only' => [$blogs, false, 'on', 'decision-include'],
    'expanded' => [1, true, 'inherit', 'decision-include'],
    'promotion' => [1, false, 'inherit', 'decision-exclude'],
    'failed-crawl' => [1, true, 'inherit', 'failed-crawl'],
    'failed-decision' => [1, false, 'inherit', 'failed-classification'],
];
$entries = [];
foreach ($cases as $name => [$category, $enrich, $filter, $tag]) {
    $id = $feeds->addFeed(['category' => $category, 'name' => $name, 'url' => "http://127.0.0.1:8190/feeds/$name",
        'website' => 'http://127.0.0.1:8190/site', 'description' => '', 'lastUpdate' => 0]);
    configure('RSS Curation', ['scope' => 'feed', 'id' => (string)$id, 'filter' => $filter, 'enrich' => $enrich ? '1' : '0']);
    $entries[$name] = $entry = refresh($id);
    check(in_array('rss-curation-' . $tag, $entry->tags(), true), "$name expected $tag, saw " . implode(', ', $entry->tags()));
    $native = "Publisher summary for $name.";
    if ($enrich && $tag !== 'failed-crawl') {
        check(str_contains($entry->content(false), 'Evidence from the full text')
            && str_contains($entry->content(false), 'https://publisher.example/study')
            && !str_contains($entry->content(false), 'data-widget'), "$name lost the reading copy or retained widget markup");
        $reader = Dom\HTMLDocument::createFromString('<article>' . $entry->content(false) . '</article><article id="next">Next story</article>', LIBXML_NOERROR, 'UTF-8');
        check($reader->querySelector('article + article#next')?->textContent === 'Next story'
            && $reader->querySelector('figure img')?->getAttribute('src') === 'https://publisher.example/chart.png'
            && $reader->querySelector('figcaption')?->textContent === 'Recorded measurements', "$name damaged the next article, figure or caption");
        check(trim(strip_tags($entry->attributeArray('rss_curation')['feed_content'])) === $native, "$name lost its native summary");
    } else {
        check(trim(strip_tags($entry->content(false))) === $native, "$name lost its native content");
    }
}
$calls = file('/tmp/curation-calls', FILE_IGNORE_NEW_LINES);
check(count(array_keys($calls, 'decision', true)) === 4 && count($calls) === 7, 'Unexpected crawl or decision calls: ' . json_encode($calls));
$published = [$entries['pass'], $entries['enrich-only'], $entries['filter-only'], $entries['expanded']];
checkPublished($published, $token);
echo "PASS  native and expanded articles, all four modes, rule precedence, failed crawl and failed classification\n";

$before = $entries['expanded'];
$unchanged = refresh($before->feedId());
check($before->id() === $unchanged->id() && $before->hash() === $unchanged->hash()
    && file('/tmp/curation-calls', FILE_IGNORE_NEW_LINES) === $calls, 'Unchanged refresh repeated work or changed identity');
file_put_contents('/tmp/curation-revision', '1');
$revised = refresh($before->feedId());
check($before->id() === $revised->id() && $before->hash() !== $revised->hash()
    && $before->content(false) === $revised->content(false)
    && str_contains($revised->attributeArray('rss_curation')['feed_content'] ?? '', 'expanded revised')
    && in_array('rss-curation-failed-crawl', $revised->tags(), true), 'Failed revision did not preserve ID and last good reading copy');
array_pop($published);
checkPublished($published, $token);
echo "PASS  unchanged refresh skips work, failed publisher revision retains the reading copy\n";

check($tags->tagEntry($include, $revised->id(), true), 'Failed to Include an entry');
checkPublished([...$published, $revised], $token);
check($tags->tagEntry($exclude, $revised->id(), true), 'Failed to Exclude an entry');
checkPublished($published, $token);
echo "PASS  shared RSS body, manual Include, and Exclude precedence\n";

$entryDao = FreshRSS_Factory::createEntryDao();
check($entryDao->markRead($entries['pass']->id()) === 1 && $entryDao->markFavorite($entries['pass']->id()) === 1,
    'Could not seed a read and starred historical entry');
$baseline = [
    'rows' => storedRows(), 'queries' => $settings->queries, 'prompt' => $prompt,
    'upstream' => $settings->extensions['LLM Classification'],
    'rss' => publishedItems($token), 'calls' => fixtureCalls(),
];
file_put_contents('/tmp/curation-baseline.json', json_encode($baseline, JSON_THROW_ON_ERROR));
