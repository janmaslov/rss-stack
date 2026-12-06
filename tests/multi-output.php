<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/reading-lists.php';

function outputPost(array $fields): void {
    configure('LLM Classification', $fields);
}

function createOutput(LlmClassificationExtension $ext, array $fields): string {
    $before = $ext->outputDefinitions();
    outputPost(['output_action' => 'save', 'output_id' => ''] + $fields);
    $created = array_diff_key($ext->outputDefinitions(), $before);
    check(count($created) === 1, 'Expected to create ' . $fields['output_name']);
    $id = (string)array_key_first($created);
    check(ctype_xdigit($id) && $created[$id]['name'] === $fields['output_name']
        && $created[$id]['rules'] === $fields['output_rules'] && $created[$id]['token'] !== '',
        'New output lost its identity, name, token or rules');
    return $id;
}

function editFields(LlmClassificationExtension $ext, string $id, string $action = 'save'): array {
    $def = $ext->outputDefinitions()[$id];
    $fields = ['output_action' => $action, 'output_id' => $id, 'output_version' => $ext->outputVersion($def),
        'output_name' => $def['name'], 'output_rules' => $def['rules'],
        'output_categories' => array_map('strval', $def['categories']), 'output_feeds' => array_map('strval', $def['feeds'])];
    foreach (['enabled', 'passthrough'] as $flag) {
        if ($def[$flag]) {
            $fields['output_' . $flag] = '1';
        }
    }
    return $fields;
}

function refreshWithCalls(int $feed, string $name, array $kinds): FreshRSS_Entry {
    $offset = count(fixtureCalls());
    $entry = refresh($feed);
    $observed = array_slice(fixtureCalls(), $offset);
    $expected = [];
    foreach ($kinds as $kind) {
        $expected[] = $kind === 'crawl' ? "crawl https://publisher.example/$name" : "$kind $name shared";
    }
    sort($expected);
    sort($observed);
    check($observed === $expected, "$name expected " . json_encode($expected) . ', received ' . json_encode($observed));
    return $entry;
}

function checkRevoked(string $token): void {
    $request = curl_init('http://127.0.0.1/api/query.php?user=tester&f=rss&t=' . $token);
    curl_setopt_array($request, [CURLOPT_TIMEOUT => 5, CURLOPT_RETURNTRANSFER => true]);
    check(curl_exec($request) !== false && curl_getinfo($request, CURLINFO_RESPONSE_CODE) === 404,
        'Revoked subscription URL did not return HTTP 404');
}

$ext = Minz_ExtensionManager::findExtension('LLM Classification');
$settings = FreshRSS_Context::userConf();
$baseline = json_decode(file_get_contents('/tmp/curation-baseline.json'), true, flags: JSON_THROW_ON_ERROR);
$curatedToken = $baseline['queries'][0]['token'];
check($ext->outputDefinitions() === [] && $ext->sharedRules() === '', 'Single-output account gained custom rules');
check($ext->getFile('prompt.md') === $baseline['prompt']
    && $settings->extensions['LLM Classification'] === $baseline['upstream']
    && $settings->queries === $baseline['queries'], 'Baseline classifier settings, prompt or Curated query changed');
check(storedRows() === $baseline['rows'] && publishedItems($curatedToken) === $baseline['rss']
    && fixtureCalls() === $baseline['calls'], 'Baseline entries, subscriptions, labels, reader state, RSS or calls changed');
echo "PASS  existing single-output account retains entries, labels, reader state, classifier settings and private RSS\n";

$categories = FreshRSS_Factory::createCategoryDao();
$desk = $categories->addCategory(['name' => 'News desk']);
$blogs = $categories->searchByName('Blogs')->id();
$feeds = FreshRSS_Factory::createFeedDao();
$ids = [];
foreach (['multi-both' => $desk, 'multi-minor' => 1, 'multi-world' => 1, 'multi-embargo' => $desk,
          'multi-outage' => $desk, 'multi-base-outage' => $desk, 'multi-pass' => $blogs,
          'multi-pass-opted' => $blogs, 'multi-other-pass' => $blogs, 'multi-disabled' => $desk] as $name => $category) {
    $ids[$name] = $feeds->addFeed(['category' => $category, 'name' => $name, 'url' => "http://127.0.0.1:8190/feeds/$name",
        'website' => 'http://127.0.0.1:8190/site', 'description' => '', 'lastUpdate' => 0]);
}
configure('RSS Curation', ['scope' => 'feed', 'id' => (string)$ids['multi-both'], 'filter' => 'inherit', 'enrich' => '1']);
$sharedRule = 'Skip: It is under embargo.';
$page = Dom\HTMLDocument::createFromString($ext->getConfigureView(), LIBXML_NOERROR, 'UTF-8');
$sharedVersion = $page->querySelector('input[name="shared_version"]')?->getAttribute('value');
outputPost(['output_action' => 'shared', 'shared_version' => $sharedVersion, 'shared_rules' => $sharedRule]);
check($ext->sharedRules() === $sharedRule, 'Shared rule was not saved');

$important = createOutput($ext, ['output_name' => 'Important', 'output_rules' => 'Keep: It affects many people.', 'output_enabled' => '1']);
$importantQueryId = $ext->outputDefinitions()[$important]['query_id'] ?? null;
check(is_int($importantQueryId) && ($settings->queries[$importantQueryId]['token'] ?? null) === $ext->outputDefinitions()[$important]['token'],
    'Important did not retain its native query ID');
// A reader can save the same search for just one subscription and reorder it ahead of Important.
$readerQueryId = max(array_keys($settings->queries)) + 20;
$readerQuery = $settings->queries[$importantQueryId];
$readerQuery['name'] = 'World desk bookmark';
$readerQuery['get'] = 'f_' . $ids['multi-world'];
$readerQuery['token'] = FreshRSS_UserQuery::generateToken($readerQuery['name']);
$readerQuery = (new FreshRSS_UserQuery($readerQuery, FreshRSS_Context::categories(), FreshRSS_Context::labels()))->toArray();
$settings->queries = $baseline['queries'] + [$readerQueryId => $readerQuery] + $settings->queries;
check($settings->save(), 'Could not seed the sparse native bookmark');
$selectedFeeds = array_map('strval', [$ids['multi-minor'], $ids['multi-pass'], $ids['multi-pass-opted']]);
$notebook = createOutput($ext, ['output_name' => 'Notebook', 'output_rules' => 'Keep: It carries field notes.', 'output_enabled' => '1',
    'output_categories' => [(string)$desk], 'output_feeds' => $selectedFeeds]);
$importantToken = $ext->outputDefinitions()[$important]['token'];
$notebookToken = $ext->outputDefinitions()[$notebook]['token'];
check(($settings->queries[$readerQueryId] ?? null) === $readerQuery, 'Creating Notebook moved or changed the native bookmark');
check(count(array_unique([$importantToken, $notebookToken, $curatedToken])) === 3, 'Private RSS tokens collided');
check($settings->attributeArray('rss_curation_outputs')['outputs'] === $ext->outputDefinitions()
    && $settings->attributeArray('rss_curation_outputs')['shared_rules'] === $sharedRule, 'User settings did not store the policies');
foreach ([$important => $importantToken, $notebook => $notebookToken] as $id => $token) {
    $queries = array_filter($settings->queries, static fn($q) => ($q['token'] ?? '') === $token);
    check(count($queries) === 1 && str_contains(reset($queries)['search'], '#rss-curation-output-' . $id), 'Missing native output query');
    checkPublished([], $token);
}
check(publishedItems($curatedToken) === $baseline['rss'] && fixtureCalls() === $baseline['calls'],
    'Saving rules or creating feeds reprocessed historical entries');

$entries = [];
$cases = [
    'multi-pass' => [],                                   // Explicit subscription without pass-through opt-in.
    'multi-embargo' => ['curated', 'important', 'notebook'],
    'multi-base-outage' => ['curated', 'important', 'notebook'],
    'multi-world' => ['curated', 'important'],             // No category or subscription match for Notebook.
    'multi-outage' => ['curated', 'important', 'notebook'],
    'multi-both' => ['crawl', 'curated', 'important', 'notebook'],
    'multi-minor' => ['curated', 'important', 'notebook'], // Explicit subscription outside selected category.
];
foreach ($cases as $name => $kinds) {
    $entries[$name] = refreshWithCalls($ids[$name], $name, $kinds);
}
$entryDao = FreshRSS_Factory::createEntryDao();
$history = array_map(static fn($id) => $entryDao->searchById((string)$id), array_keys($baseline['rss']));
$curated = [...$history, $entries['multi-pass'], $entries['multi-both'], $entries['multi-outage']];
$importantEntries = [$entries['multi-base-outage'], $entries['multi-world'], $entries['multi-both']];
$notebookEntries = [$entries['multi-both'], $entries['multi-minor'], $entries['multi-outage'], $entries['multi-base-outage']];
checkPublished($curated, $curatedToken);
checkPublished($importantEntries, $importantToken);
checkPublished($notebookEntries, $notebookToken);
checkReadingLists(['curated' => 'Curated', $important => 'Important', $notebook => 'Notebook'], $entries['multi-both']);
$importantSubscription = subscriptionFor($important)->id();
check(in_array('rss-curation-failed-output-' . $important, $entries['multi-outage']->tags(), true)
    && in_array('rss-curation-failed-classification', $entries['multi-base-outage']->tags(), true),
    'Unavailable decisions were not distinguishable from an editorial skip');
echo "PASS  independent decisions, shared exclusions, scope union, one crawl for overlapping RSS and failures isolated in both directions\n";

$tags = FreshRSS_Factory::createTagDao();
$include = $tags->searchByName('Include')->id();
$exclude = $tags->searchByName('Exclude')->id();
$minor = $entries['multi-minor'];
$both = $entries['multi-both'];
check($tags->tagEntry($include, $minor->id(), true), 'Could not set manual Include');
checkPublished([...$curated, $minor], $curatedToken);
checkPublished($importantEntries, $importantToken);
checkPublished($notebookEntries, $notebookToken);
check($tags->tagEntry($include, $both->id(), true) && $tags->tagEntry($exclude, $both->id(), true), 'Could not set both labels');
$exceptBoth = static fn($entries) => array_filter($entries, static fn($entry) => $entry->id() !== $both->id());
checkPublished($exceptBoth([...$curated, $minor]), $curatedToken);
checkPublished($exceptBoth($importantEntries), $importantToken);
checkPublished($exceptBoth($notebookEntries), $notebookToken);
check($tags->tagEntry($exclude, $both->id(), false) && $tags->tagEntry($include, $both->id(), false)
    && $tags->tagEntry($include, $minor->id(), false), 'Could not remove manual labels');
checkPublished($curated, $curatedToken);
checkPublished($importantEntries, $importantToken);
checkPublished($notebookEntries, $notebookToken);
echo "PASS  manual Include affects Curated, Exclude wins across subscriptions, removal restores automatic membership\n";

$draftRule = 'Keep: It concerns a minor release.';
$draft = editFields($ext, $important, 'preview');
$draft['output_rules'] = $draftRule;
$draft['output_name'] = 'Temporary preview name';
$draft['output_feeds'] = [(string)$ids['multi-both'], (string)$ids['multi-minor']];
$configFile = USERS_PATH . '/tester/config.php';
$configBefore = file_get_contents($configFile);
$rowsBefore = storedRows();
$requestsBefore = count(file('/tmp/curation-requests'));
outputPost($draft);
$page = Dom\HTMLDocument::createFromString($ext->getConfigureView(), LIBXML_NOERROR, 'UTF-8');
$preview = [];
foreach ($page->querySelectorAll('tr') as $row) {
    $cells = $row->querySelectorAll('td');
    if ($cells->length === 2 && $row->querySelector('th') !== null) {
        $preview[trim($row->querySelector('th')->textContent)] = [trim($cells[0]->textContent), trim($cells[1]->textContent)];
    }
}
foreach (['multi-both' => ['Selected', 'Skipped'], 'multi-minor' => ['Skipped', 'Selected'],
          'multi-world' => ['Selected', 'Out of scope'], 'multi-outage' => ['Unavailable', 'Out of scope']] as $name => $statuses) {
    check(($preview["$name reporting"] ?? null) === $statuses, "$name expected " . json_encode($statuses) . ', preview was ' . json_encode($preview));
}
$requests = array_slice(file('/tmp/curation-requests', FILE_IGNORE_NEW_LINES), $requestsBefore);
check($requests !== [] && array_unique($requests) === ['/v1/systemone'], 'Preview fetched feeds or crawled: ' . json_encode($requests));
check(storedRows() === $rowsBefore && file_get_contents($configFile) === $configBefore && $ext->getFile('prompt.md') === $baseline['prompt'],
    'Preview changed stored entries, reader state, policies or queries');
checkPublished($importantEntries, $importantToken);
echo "PASS  draft preview shows entrants, departures, unavailable and out-of-scope decisions using only stored articles\n";

$stale = editFields($ext, $notebook);
$edit = $stale;
$edit['output_name'] = 'Field notebook';
$edit['output_passthrough'] = '1';
outputPost($edit);
$renamed = $ext->outputDefinitions()[$notebook];
check($renamed['name'] === 'Field notebook' && $renamed['passthrough'] && $renamed['token'] === $notebookToken,
    'Rename or pass-through edit lost output identity or private URL');
outputPost($stale);
check($ext->outputDefinitions()[$notebook] === $renamed, 'A stale editor overwrote the newer definition');
$opted = refreshWithCalls($ids['multi-pass-opted'], 'multi-pass-opted', ['notebook']);
$otherPass = refreshWithCalls($ids['multi-other-pass'], 'multi-other-pass', []);
$curated = [...$curated, $opted, $otherPass];
$notebookEntries[] = $opted;
checkPublished($curated, $curatedToken);
checkPublished($notebookEntries, $notebookToken);
checkPublished($importantEntries, $importantToken);

$unchanged = refreshWithCalls($ids['multi-both'], 'multi-both', []);
check($unchanged->id() === $both->id() && $unchanged->hash() === $both->hash() && $unchanged->tags() === $both->tags(),
    'Unchanged refresh changed article identity, hash or output tags');
$edit = editFields($ext, $important);
// FreshRSS's native Queries editor generates a fresh token and round-trips the search through UserQuery::toArray().
$revokedImportantToken = $importantToken;
$queries = $settings->queries;
$nativeEdit = $queries[$importantQueryId];
$importantToken = FreshRSS_UserQuery::generateToken($nativeEdit['name']);
$nativeEdit['token'] = $importantToken;
$queries[$importantQueryId] = (new FreshRSS_UserQuery($nativeEdit, FreshRSS_Context::categories(), FreshRSS_Context::labels()))->toArray();
$settings->queries = $queries;
check($settings->save(), 'Could not rotate the native Important token');
checkRevoked($revokedImportantToken);
checkPublished($importantEntries, $importantToken);
checkPublished([$entries['multi-world']], $readerQuery['token']);
// A different prompt from the preview avoids hitting FreshRSS's HTTP response cache.
$edit['output_rules'] = $draftRule . "\nSkip [Other publication]: It is commentary.";
outputPost($edit);
$saved = $ext->outputDefinitions()[$important];
check(subscriptionFor($important)?->id() === $importantSubscription && subscriptionFor($important)->name() === htmlspecialchars($saved['name'], ENT_QUOTES),
	'Renaming the subscription changed its ID or left a stale title');
check($saved['rules'] === $edit['output_rules'], 'Edited rules were not saved');
check($saved['token'] === $importantToken && $saved['query_id'] === $importantQueryId
    && ($settings->queries[$importantQueryId]['token'] ?? null) === $importantToken
    && ($settings->queries[$readerQueryId] ?? null) === $readerQuery
    && array_keys($settings->queries) === array_keys($queries), 'Output edit lost the rotation, changed query IDs or overwrote the native bookmark');
checkRevoked($revokedImportantToken);
checkPublished([$entries['multi-world']], $readerQuery['token']);
refreshWithCalls($ids['multi-both'], 'multi-both', []);
checkPublished($importantEntries, $importantToken);
touch('/tmp/curation-multi-revision');
// The crawler returns the same reading copy. Only the edited specialist prompt requires fresh inference.
$revised = refreshWithCalls($ids['multi-both'], 'multi-both', ['crawl', 'draft']);
check($revised->id() === $both->id() && $revised->hash() !== $both->hash() && $revised->content(false) === $both->content(false)
    && str_contains($revised->attributeArray('rss_curation')['feed_content'], 'revised'), 'Revision lost identity or either reading copy');
$importantEntries = $exceptBoth($importantEntries);
checkPublished($importantEntries, $importantToken);
checkPublished($curated, $curatedToken);
checkPublished($notebookEntries, $notebookToken);
echo "PASS  rename, stale editor protection, explicit pass-through, unchanged refresh and one crawl on publisher revision\n";

$retiringFeed = subscriptionFor($notebook);
$retiringCopy = $entryDao->searchByGuid($retiringFeed->id(), $minor->id());
check($retiringCopy !== null && $entryDao->markFavorite($retiringCopy->id(), true) !== false, 'Missing favourite on retiring list');
$disable = editFields($ext, $notebook);
unset($disable['output_enabled']);
outputPost($disable);
check(!$ext->outputDefinitions()[$notebook]['enabled'], 'Unchecking enabled did not disable the output');
checkRevoked($notebookToken);
check(subscriptionFor($notebook) === null && $entryDao->searchById($minor->id())->isFavorite(),
	'Retiring a list lost its favourite or retained its subscription');
$disabled = refreshWithCalls($ids['multi-disabled'], 'multi-disabled', ['curated', 'draft']);
$curated[] = $disabled;
outputPost(['output_enabled' => '1'] + editFields($ext, $notebook));
check($ext->outputDefinitions()[$notebook]['token'] === $notebookToken, 'Re-enabling changed the URL');
checkPublished($notebookEntries, $notebookToken);
$disable = editFields($ext, $notebook);
unset($disable['output_enabled']);
outputPost($disable);
$beforeDelete = storedRows();
outputPost(editFields($ext, $notebook, 'delete'));
check(!isset($ext->outputDefinitions()[$notebook]) && storedRows() === $beforeDelete, 'Deletion removed stored data or retained the output');
check(array_filter($settings->queries, static fn($q) => ($q['token'] ?? '') === $notebookToken) === [], 'Deleted native query remains');
checkRevoked($notebookToken);
checkPublished($curated, $curatedToken);
checkPublished($importantEntries, $importantToken);
check(($settings->queries[$readerQueryId] ?? null) === $readerQuery
    && ($settings->queries[$importantQueryId]['token'] ?? null) === $importantToken, 'Deletion moved or changed a surviving native query');
checkRevoked($revokedImportantToken);
checkPublished([$entries['multi-world']], $readerQuery['token']);
check($ext->getFile('prompt.md') === $baseline['prompt'] && $settings->extensions['LLM Classification'] === $baseline['upstream']
    && ($settings->queries[0] ?? null) === $baseline['queries'][0], 'Output management changed the upstream configuration or original query');
echo "PASS  disable stops classification and publication, re-enable restores the URL, delete preserves articles and sibling feeds\n";
echo "PASS  sparse native bookmark retains its ID across CRUD, specialist edit preserves the rotated URL and the old URL stays revoked\n";
