<?php
declare(strict_types=1);

require '/var/www/FreshRSS/cli/_cli.php';
require_once LIB_PATH . '/Minz/Url.php';
cliInitUser('tester');

function check(bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function configure(string $extension, array $fields): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    Minz_Request::_params($fields);
    Minz_ExtensionManager::findExtension($extension)->handleConfigureAction();
}

function refresh(int $id): FreshRSS_Entry {
    $feed = FreshRSS_Factory::createFeedDao()->searchById($id);
    $feed->clearCache();
    FreshRSS_feed_Controller::actualizeFeedsAndCommit($id);
    $rows = iterator_to_array(FreshRSS_Factory::createEntryDao()->listWhere('f', $id, FreshRSS_Entry::STATE_ALL, limit: 3));
    check(count($rows) === 1, 'Expected one stored entry in ' . $feed->name());
    return reset($rows);
}

function publishedItems(string $token): array {
    $request = curl_init('http://127.0.0.1/api/query.php?user=tester&f=rss&nb=100&t=' . $token);
    curl_setopt_array($request, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_FAILONERROR => true]);
    $body = curl_exec($request);
    $xml = is_string($body) ? simplexml_load_string($body) : false;
    check($xml !== false && isset($xml->channel), 'Shared query did not return RSS');
    $actual = [];
    foreach ($xml->channel->item as $item) {
        $actual[(string)$item->guid] = trim((string)$item->description);
    }
    ksort($actual);
    return $actual;
}

function checkPublished(array $expected, string $token): void {
    $actual = publishedItems($token);
    $want = [];
    foreach ($expected as $entry) {
        $want[$entry->id()] = trim($entry->content(false));
    }
    ksort($want);
    check($actual === $want, 'Shared RSS membership or reading body differs: ' . json_encode(array_keys($actual)));
}

function storedRows(): array {
    $db = new PDO('sqlite:' . DATA_PATH . '/users/tester/db.sqlite');
    $db->exec('PRAGMA query_only=ON');
    $tables = [];
    foreach (['entry', 'tag', 'entrytag', 'category', 'feed'] as $table) {
        $rows = $db->query("SELECT * FROM $table ORDER BY 1, 2")->fetchAll(PDO::FETCH_NUM);
        $tables[$table] = hash('sha256', serialize($rows));
    }
    return $tables;
}

function fixtureCalls(): array {
    return file('/tmp/curation-calls', FILE_IGNORE_NEW_LINES) ?: [];
}
