<?php
declare(strict_types=1);

// All fixture files and HTTP traffic stay inside the disposable container.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/ready') {
    echo 'Ready';
    return;
}
file_put_contents('/tmp/curation-requests', "$path\n", FILE_APPEND | LOCK_EX);
if (in_array($path, ['/', '/site', '/favicon.ico'], true)) {
    http_response_code(204);
    return;
}
if (str_starts_with($path, '/feeds/')) {
    $name = basename($path);
    $revision = $name === 'expanded' && is_file('/tmp/curation-revision') ? ' revised' : '';
    if ($name === 'multi-both' && is_file('/tmp/curation-multi-revision')) {
        $revision = ' revised';
    }
    header('Content-Type: application/rss+xml');
    echo <<<XML
        <rss version="2.0"><channel><title>$name</title><link>http://127.0.0.1:8190/site</link><description>Trial</description>
        <item><title>$name reporting</title><guid isPermaLink="false">$name</guid><link>https://publisher.example/$name</link>
        <description>Publisher summary for $name$revision.</description></item></channel></rss>
        XML;
    return;
}

header('Content-Type: application/json');
$request = json_decode(file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR);
if ($path === '/crawl') {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer fixture-token') {
        http_response_code(401);
        return;
    }
    $url = $request['urls'][0];
    file_put_contents('/tmp/curation-calls', "crawl $url\n", FILE_APPEND | LOCK_EX);
    $failed = str_ends_with($url, '/failed-crawl') || (str_ends_with($url, '/expanded') && is_file('/tmp/curation-revision'));
    $paragraph = str_repeat('Our reporter measured the effects and published the results. ', 8);
    // An ordinary unclosed paragraph plus media and inert widget metadata exercise HTML recovery.
    $html = '<html><body><article><h1>Research report</h1><p>Evidence from the full text. ' . $paragraph
        . '<p data-widget="&lt;figure&gt;">A chart accompanies the <a href="/study">study</a>.</p><figure><img src="/chart.png" alt="Measurement chart"><figcaption>Recorded measurements</figcaption></figure></article></body></html>';
    echo json_encode(['results' => [['success' => !$failed, 'status_code' => 301, 'redirected_status_code' => $failed ? 503 : 200,
        'redirected_url' => $url, 'html' => $html]]]);
    return;
}
if ($path === '/v1/systemone') {
    $state = $request['state'];
    $questions = $request['questions'];
    if (!preg_match('/^Title: ([a-z-]+) reporting$/m', $state, $title)
        || !str_contains($state, 'Feed: ' . $title[1])
        || (!str_contains($state, 'Evidence from the full text') && !str_contains($state, 'Publisher summary'))) {
        http_response_code(400);
        return;
    }
    $name = $title[1];
    if (in_array($name, ['multi-both', 'expanded'], true) && !str_contains($state, 'Evidence from the full text')) {
        http_response_code(400);
        return;
    }
    $matches = [
        'It contains reporting.' => $name !== 'multi-world',
        'It is a promotion.' => in_array($name, ['promotion', 'multi-minor'], true),
        'It affects many people.' => $name !== 'multi-minor',
        'It carries field notes.' => true,
        'It concerns a minor release.' => $name === 'multi-minor',
        'It is under embargo.' => $name === 'multi-embargo',
    ];
    $rules = [];
    $answers = [];
    foreach ($questions as $key => $question) {
        $rule = str_replace('Does this rule describe the article itself? ', '', $question['instructions']);
        if ($key !== 'rule_' . count($rules) || $question['type'] !== 'choice' || !array_key_exists($rule, $matches)) {
            http_response_code(400);
            return;
        }
        $rules[] = $rule;
        $answers[$key] = ['choice' => $matches[$rule] ? 'yes' : 'no'];
    }
    $shared = in_array('It is under embargo.', $rules, true);
    $policy = array_values(array_diff($rules, ['It is under embargo.']));
    $kind = match ($policy) {
        ['It contains reporting.', 'It is a promotion.'] => 'curated',
        ['It affects many people.'] => 'important',
        ['It carries field notes.'] => 'notebook',
        ['It concerns a minor release.'] => 'draft',
        default => 'unexpected',
    };
    $log = $kind === 'curated' && !$shared && !str_starts_with($name, 'multi-')
        ? 'decision' : "$kind $name" . ($shared ? ' shared' : '');
    file_put_contents('/tmp/curation-calls', "$log\n", FILE_APPEND | LOCK_EX);
    if ($kind === 'unexpected' || ($kind === 'important' && $name === 'multi-outage')) {
        http_response_code(503);
        return;
    }
    if ($kind === 'curated' && in_array($name, ['failed-decision', 'multi-base-outage'], true)) {
        unset($answers['rule_0']);
    }
    echo json_encode(['answers' => $answers]);
    return;
}
http_response_code(404);
