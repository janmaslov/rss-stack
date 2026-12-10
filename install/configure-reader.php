<?php
declare(strict_types=1);

// Run as www-data after the FreshRSS web installer has created the account.
require '/var/www/FreshRSS/cli/_cli.php';
require_once LIB_PATH . '/Minz/Url.php';

$user = cliInitUser($argv[1] ?? FreshRSS_Context::systemConf()->default_user);
$settings = FreshRSS_Context::userConf();
$extensions = ['RSS Curation' => true, 'LLM Classification' => true];
foreach (array_keys($extensions) as $name) {
    if (Minz_ExtensionManager::findExtension($name) === null) {
        fail("Missing extension: $name");
    }
}
$settings->extensions_enabled = $extensions + $settings->extensions_enabled;
if (!$settings->save()) {
    fail('Could not enable the curation extensions.');
}
Minz_ExtensionManager::enableByList($extensions, 'user');
$classifier = Minz_ExtensionManager::findExtension('LLM Classification');
if (!$classifier->hasFile('prompt.md')) {
    $prompt = file_get_contents(__DIR__ . '/starting-prompt.txt');
    if ($prompt === false || trim($prompt) === '') {
        fail('Could not load the starter reading rules.');
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    Minz_Request::_params([
        'api_url' => 'http://127.0.0.1:8189/v1', 'model' => 'd3-flash',
        'user_prompt' => $prompt,
        'enable_tags' => '1', 'tag_prefix' => 'rss-curation-decision-', 'allowed_tags' => "include\nexclude",
        'search_filter' => '#rss-curation-classify', 'max_content_length' => '4000', 'timeout' => '150',
        'max_retries' => '2',
    ]);
    $classifier->handleConfigureAction();
}

$tags = FreshRSS_Factory::createTagDao();
foreach (['Include', 'Exclude'] as $name) {
    if ($tags->searchByName($name) === null && !$tags->addTag(['name' => $name, 'attributes' => '{}'])) {
        fail("Could not create the $name label.");
    }
}
if (!in_array('Curated', array_column($settings->queries, 'name'), true)) {
    $queries = $settings->queries;
    $queries[] = [
        'name' => 'Curated', 'get' => 'a', 'state' => FreshRSS_Entry::STATE_ALL,
        'search' => '(!label:"Exclude" #rss-curation-always) OR (!label:"Exclude" #rss-curation-classify #rss-curation-decision-include) OR (!label:"Exclude" label:"Include")',
        'shareRss' => false, 'token' => FreshRSS_UserQuery::generateToken('curated'),
    ];
    $settings->queries = $queries;
    if (!$settings->save()) {
        fail('Could not save the Curated query.');
    }
}
(new CurationSubscriptions())->synchronize();
echo "Curation is ready for $user. Add a feed in FreshRSS.\n";
