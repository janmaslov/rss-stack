<?php
declare(strict_types=1);

use fivefilters\Readability\Readability;

final class RssCurationExtension extends Minz_Extension {
	private const ATTRIBUTE = 'rss_curation';
	private const PREFIX = 'rss-curation-';
	public const SETTINGS = 'rss_curation_settings';
	private WeakMap $publisherHashes;

	public function init(): void {
		$this->publisherHashes = new WeakMap();
		$this->registerHook(Minz_HookType::EntryBeforeInsert, $this->prepare(...), -10);
		$this->registerHook(Minz_HookType::EntryBeforeInsert, $this->finish(...), 10);
	}

	public function handleConfigureAction(): void {
		if (!Minz_Request::isPost()) {
			return;
		}
		$id = Minz_Request::paramInt('id');
		$type = Minz_Request::paramString('scope');
		$filter = Minz_Request::paramString('filter');
		if (!in_array($filter, ['on', 'off', 'inherit'], true)) {
			throw new Minz_BadRequestException('Invalid reading rule setting');
		}
		$settings = $filter === 'inherit' ? [] : ['filter' => $filter === 'on'];
		if ($type === 'feed') {
			$dao = FreshRSS_Factory::createFeedDao();
			$feed = $dao->searchById($id);
			if ($feed === null) {
				throw new Minz_BadRequestException('Unknown subscription');
			}
			if (Minz_Request::paramBoolean('enrich')) {
				$settings['enrich'] = true;
			}
			$saved = $dao->updateFeedAttribute($feed, self::SETTINGS, $settings ?: null);
		} elseif ($type === 'category' && $filter !== 'inherit') {
			$dao = FreshRSS_Factory::createCategoryDao();
			$category = $dao->searchById($id);
			if ($category === null) {
				throw new Minz_BadRequestException('Unknown category');
			}
			$category->_attribute(self::SETTINGS, $settings);
			$saved = $dao->updateCategory($id, [
				'name' => $id === FreshRSS_CategoryDAO::DEFAULTCATEGORYID ? FreshRSS_CategoryDAO::DEFAULT_CATEGORY_NAME : $category->name(),
				'kind' => $category->kind(), 'attributes' => $category->attributes(),
			]) !== false;
		} else {
			throw new Minz_BadRequestException('Invalid processing settings');
		}
		if (!$saved) {
			throw new Minz_ExtensionException('Could not save processing settings');
		}
	}

	public function prepare(FreshRSS_Entry $entry): FreshRSS_Entry {
		$this->publisherHashes[$entry] = $entry->hash();
		$feed = $entry->feed();
		$settings = $feed?->attributeArray(self::SETTINGS) ?? [];
		$category = $feed?->category()?->attributeArray(self::SETTINGS) ?? [];
		$filter = $settings['filter'] ?? $category['filter'] ?? true;

		// FreshRSS searches article tags by substring, including tags supplied by publishers.
		$tags = array_filter($entry->tags(), static fn(string $tag): bool =>
			stripos(html_entity_decode($tag, ENT_QUOTES | ENT_HTML5), self::PREFIX) === false);
		$record = [];
		try {
			if ($settings['enrich'] ?? false) {
				$original = $entry->content(false);
				$fullText = $this->fetchArticle(html_entity_decode($entry->link(), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
				if (mb_strlen(self::plainText($fullText)) >= mb_strlen(self::plainText($original))) {
					$record['feed_content'] = $original;
					$entry->_content($fullText);
				}
			}
			$tags[] = self::PREFIX . ($filter ? 'classify' : 'always');
		} catch (Throwable $error) {
			if ($entry->isUpdated()) {
				$previous = FreshRSS_Factory::createEntryDao()->searchByGuid($entry->feedId(), $entry->guid());
				if (isset($previous?->attributeArray(self::ATTRIBUTE)['feed_content']) && $previous->link() === $entry->link()) {
					$record['feed_content'] = $entry->content(false);
					$entry->_content($previous->content(false));
				}
			}
			$tags[] = self::PREFIX . 'failed-crawl';
			Minz_Log::warning('RSS Curation, feed ' . $entry->feedId() . ', ' . $error->getMessage());
		}
		$entry->_attribute(self::ATTRIBUTE, $record ?: null);
		$entry->_tags(array_values($tags));
		return $entry;
	}

	public function finish(FreshRSS_Entry $entry): FreshRSS_Entry {
		$tags = $entry->tags();
		if (in_array(self::PREFIX . 'classify', $tags, true)
				&& !array_intersect([self::PREFIX . 'decision-include', self::PREFIX . 'decision-exclude'], $tags)) {
			$tags[] = self::PREFIX . 'failed-classification';
			$entry->_tags($tags);
		}
		// The upstream classifier also modifies tags. Compare only publisher changes on the next refresh.
		if (isset($this->publisherHashes[$entry])) {
			$entry->_hash($this->publisherHashes[$entry]);
		}
		return $entry;
	}

	private static function plainText(string $html): string {
		$html = preg_replace('~</(?:p|h[1-6]|li|div|blockquote|td)>|<br\s*/?>~i', ' ', $html) ?? $html;
		$text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
	}

	private function fetchArticle(string $url): string {
		if (!in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
				|| !parse_url($url, PHP_URL_HOST) || parse_url($url, PHP_URL_USER) !== null) {
			throw new RuntimeException('Article requires a public HTTP or HTTPS URL');
		}
		$token = getenv('CRAWL4AI_API_TOKEN') ?: '';
		$tokenFile = getenv('CRAWL4AI_API_TOKEN_FILE');
		if ($token === '' && $tokenFile) {
			$token = trim((string)file_get_contents($tokenFile));
			if ($token === '') {
				throw new RuntimeException('Crawler token file is missing or empty');
			}
		}
		$data = $this->post((getenv('CRAWL4AI_URL') ?: 'http://crawl4ai:11235') . '/crawl', [
			'urls' => [$url],
			'crawler_config' => ['type' => 'CrawlerRunConfig', 'params' => [
				'page_timeout' => 25000, 'wait_until' => 'domcontentloaded', 'delay_before_return_html' => 0.8,
			]],
		], $token, 45);
		$page = $data['results'][0] ?? [];
		$status = (int)($page['redirected_status_code'] ?? $page['status_code'] ?? 0);
		if (empty($page['success']) || $status < 200 || $status >= 300 || empty($page['html'])) {
			throw new RuntimeException('Crawl did not return an article (HTTP ' . $status . ')');
		}
		require_once __DIR__ . '/vendor/autoload.php';
		$base = ($page['redirected_url'] ?? '') ?: $url;
		$article = (new Readability(fixRelativeURLs: true, originalURL: $base))->parse($page['html']);
		$body = $article->contentElement;
		if ($body === null) {
			throw new RuntimeException('No readable article body');
		}
		// Embedded widget markup in data attributes interferes with FreshRSS reader formatting.
		foreach ($body->querySelectorAll('*') as $element) {
			foreach ($element->getAttributeNames() as $name) {
				if (str_starts_with($name, 'data-') && str_contains($element->getAttribute($name), '<')) {
					$element->removeAttribute($name);
				}
			}
		}
		$html = FreshRSS_SimplePieCustom::sanitizeHTML($body->innerHTML, $base);
		if (mb_strlen(self::plainText($html)) < 120) {
			throw new RuntimeException('Extracted text too short to verify');
		}
		return $html;
	}

	private function post(string $url, array $request, string $token, int $timeout): array {
		$headers = ['Content-Type: application/json', 'Accept: application/json'];
		if ($token !== '') {
			$headers[] = 'Authorization: Bearer ' . $token;
		}
		$curl = curl_init($url);
		curl_setopt_array($curl, [
			CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($request, JSON_THROW_ON_ERROR),
			CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => $timeout,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
		]);
		for ($attempt = 0; ; $attempt++) {
			$response = curl_exec($curl);
			$status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
			if (is_string($response) && $status >= 200 && $status < 300) {
				$result = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
				if (!is_array($result)) {
					throw new RuntimeException('Service returned an invalid JSON object');
				}
				return $result;
			}
			if ($attempt === 0 && ($response === false || in_array($status, [429, 500, 502, 503, 504], true))) {
				usleep(250000);
				continue;
			}
			throw new RuntimeException('Service request failed (HTTP ' . $status . ', cURL ' . curl_errno($curl) . ')');
		}
	}
}
