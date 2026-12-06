<?php
declare(strict_types=1);

// Exercise the authenticated settings route, including FreshRSS's form fields, session and CSRF check.
$client = curl_init();
curl_setopt_array($client, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
	CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 20]);
function page(string $url, ?array $data = null): Dom\HTMLDocument {
	global $client;
	curl_setopt($client, CURLOPT_URL, $url);
	if ($data === null) {
		curl_setopt($client, CURLOPT_HTTPGET, true);
	} else {
		curl_setopt($client, CURLOPT_POSTFIELDS, http_build_query($data));
	}
	$html = curl_exec($client);
	if (!is_string($html) || curl_getinfo($client, CURLINFO_RESPONSE_CODE) !== 200) {
		throw new RuntimeException('Unexpected response on the FreshRSS web form.');
	}
	return Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
}

function formFor(Dom\HTMLDocument $page, string $field, ?string $value = null): Dom\Element {
	foreach ($page->querySelectorAll('form') as $form) {
		$input = $form->querySelector('input[name="' . $field . '"]');
		if ($input !== null && ($value === null || $input->getAttribute('value') === $value)) {
			return $form;
		}
	}
	throw new RuntimeException("Expected a rendered form for $field.");
}

function submit(Dom\Element $form, array $changes, ?string $action = null): Dom\HTMLDocument {
	$data = [];
	foreach ($form->querySelectorAll('input[name], textarea[name]') as $field) {
		$type = $field->getAttribute('type');
		if ($type === 'checkbox' && !$field->hasAttribute('checked')) {
			continue;
		}
		$data[$field->getAttribute('name')] = $field->localName === 'textarea' ? $field->textContent : $field->getAttribute('value');
	}
	if (empty($data['_csrf'])) {
		throw new RuntimeException('Rendered form is missing its CSRF token.');
	}
	if ($action !== null) {
		$button = $form->querySelector('button[name="output_action"][value="' . $action . '"]');
		if ($button === null) {
			throw new RuntimeException("Missing $action button.");
		}
		$data['output_action'] = $action;
	}
	$url = $form->getAttribute('action');
	if (!str_starts_with($url, 'http://127.0.0.1/')) {
		$url = str_starts_with($url, '/') ? 'http://127.0.0.1' . $url : 'http://127.0.0.1/i/' . $url;
	}
	return page($url, array_replace($data, $changes));
}

$login = formFor(page('http://127.0.0.1/i/?c=auth&a=login'), 'username');
submit($login, ['username' => 'tester', 'passwordPlain' => 'isolated-test']);
$editor = 'http://127.0.0.1/i/?c=extension&a=configure&e=LLM+Classification';
$new = formFor(page($editor), 'output_id', '');
$created = submit($new, ['output_name' => 'Web form test', 'output_rules' => 'Keep: It contains reporting.'], 'save');
$current = formFor($created, 'output_name', 'Web form test');
$id = $current->querySelector('input[name=output_id]')->getAttribute('value');
if ($id === '' || $current->querySelector('input[name=output_version]')->getAttribute('value') === '') {
	throw new RuntimeException('The web form did not save a new feed.');
}
$renamed = submit($current, ['output_name' => 'Research & reporting'], 'save');
if (formFor($renamed, 'output_name', 'Research & reporting')->querySelector('input[name=output_id]')->getAttribute('value') !== $id) {
	throw new RuntimeException('The web form failed to rename the existing feed.');
}
$queries = page('http://127.0.0.1/i/?c=configure&a=queries');
if (!str_contains($queries->saveHtml(), 'Research &amp; reporting')) {
	throw new RuntimeException('Renamed feed is missing from FreshRSS Queries.');
}
echo "PASS  HTTP login, CSRF-protected editor, creation, rename and native Queries page\n";
