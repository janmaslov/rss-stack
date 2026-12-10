<?php
declare(strict_types=1);

header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $_SERVER['REQUEST_URI'] !== '/v1/chat/completions') {
	http_response_code(404);
	exit;
}

try {
	$chat = json_decode(file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR);
	$message = null;
	foreach ($chat['messages'] ?? [] as $turn) {
		if (($turn['role'] ?? null) === 'user' && is_string($turn['content'] ?? null)) {
			$message = $turn['content'];
		}
	}
	$parts = explode("\n--- Article ---\n", str_replace("\r\n", "\n", $message ?? ''), 2);
	if (count($parts) !== 2 || trim($parts[1]) === '') {
		throw new InvalidArgumentException('Missing article separator or article text');
	}
	[$policy, $article] = $parts;
	$feedHeader = explode("\n", $article, 2)[0];
	$feedName = str_starts_with($feedHeader, 'Feed: ')
		? html_entity_decode(trim(substr($feedHeader, 6)), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
	$questions = [];
	$kinds = [];
	foreach (explode("\n", trim($policy)) as $line) {
		if (trim($line) === '') {
			continue;
		}
		if (!preg_match('/^(Keep|Skip)(?:\s+\[([^\[\]]+)\])?:\s*(\S.*)$/iu', trim($line), $match)) {
			throw new InvalidArgumentException('Start each rule with Keep: or Skip:, or name a publication as in Skip [Game Informer]:');
		}
		if ($match[2] !== '') {
			$publication = trim($match[2]);
			if ($publication === '' || $feedName === '') {
				throw new InvalidArgumentException('A scoped rule requires a publication name and a Feed: {feed_name} line immediately after the article separator');
			}
			if (mb_strtolower($publication) !== mb_strtolower($feedName)) {
				continue;
			}
		}
		$key = 'rule_' . count($questions);
		$kinds[$key] = strtolower($match[1]);
		$questions[$key] = [
			'type' => 'choice', 'instructions' => 'Does this rule describe the article itself? ' . $match[3],
			'criteria' => ['yes' => 'The article matches this rule.', 'no' => 'The article does not match this rule.'],
		];
	}
	if (!in_array('keep', $kinds, true)) {
		throw new InvalidArgumentException('At least one Keep rule must apply to this feed');
	}
} catch (InvalidArgumentException | JsonException $error) {
	http_response_code(422);
	error_log('RSS curation prompt: ' . $error->getMessage());
	echo json_encode(['error' => $error->getMessage()]);
	exit;
}

try {
	$curl = curl_init((getenv('LLAMA_URL') ?: 'http://llama:8080') . '/v1/systemone');
	curl_setopt_array($curl, [
		CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3,
		CURLOPT_TIMEOUT => max(1, (int)(getenv('CURATION_DECISION_TIMEOUT') ?: 30)),
		CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
		CURLOPT_POSTFIELDS => json_encode(['state' => $article, 'questions' => $questions], JSON_THROW_ON_ERROR),
	]);
	$response = curl_exec($curl);
	$status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
	if (!is_string($response) || $status !== 200) {
		$detail = is_string($response) ? (json_decode($response, true)['error']['message'] ?? null) : null;
		// The decision endpoint currently reports an oversized input as a server error.
		if (is_string($detail) && preg_match('/\binput \((\d+) tokens\) is too large to process\b/i', $detail, $size)) {
			http_response_code(422);
			error_log('RSS curation input exceeds the decision model limit (' . $size[1] . ' tokens). Shorten the rules or reduce Max content length in LLM Classification.');
			echo '{"error":"Input exceeds the decision model limit"}';
			exit;
		}
		throw new RuntimeException('Decision service HTTP ' . $status . ', cURL ' . curl_errno($curl));
	}
	$answers = json_decode($response, true, flags: JSON_THROW_ON_ERROR)['answers'] ?? [];
	$matched = ['keep' => false, 'skip' => false];
	$scores = [];
	foreach ($kinds as $key => $kind) {
		$choice = $answers[$key]['choice'] ?? null;
		if (!in_array($choice, ['yes', 'no'], true)) {
			throw new RuntimeException('Missing or invalid answer for ' . $key);
		}
		if ($choice === 'yes') {
			$matched[$kind] = true;
		}
		$scores[$key] = [$choice, $answers[$key]['probabilities'][$choice] ?? null];
	}
	$decision = $matched['keep'] && !$matched['skip'] ? 'include' : 'exclude';
	if (getenv('CURATION_LOG_SCORES') === '1') {
		error_log(json_encode(['article' => substr(hash('sha256', $article), 0, 16), 'policy' => substr(hash('sha256', $policy), 0, 12),
			'decision' => $decision, 'scores' => $scores], JSON_THROW_ON_ERROR));
	}
	echo json_encode(['choices' => [[
		'message' => ['role' => 'assistant', 'content' => json_encode(['tags' => [$decision]])],
		'finish_reason' => 'stop',
	]]], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
	error_log('RSS curation inference: ' . $error->getMessage());
	http_response_code(502);
	echo '{"error":"Decision service failed"}';
}
