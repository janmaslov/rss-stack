<?php
declare(strict_types=1);

require_once __DIR__ . '/CurationOutputEditor.php';
require_once __DIR__ . '/CurationSubscriptions.php';

trait CurationOutputs {
	use CurationOutputEditor;

	private const OUTPUT_CONFIG = 'rss_curation_outputs';
	private const OUTPUT_TAG = 'rss-curation-output-';
	private const ARTICLE_TEMPLATE = "Feed: {feed_name}\nTitle: {title}\nArticle: {content}";

	private bool $sharingReadState = false;

	private function registerSubscriptionHooks(): void {
		$this->registerHook(Minz_HookType::FeedBeforeActualize, static fn(FreshRSS_Feed $feed) =>
			$feed->attributeString(CurationSubscriptions::KEY) === null ? $feed : null);
		$this->registerHook(Minz_HookType::FeedsAfterActualize, function (): void {
			try {
				(new CurationSubscriptions())->synchronize();
			} catch (Throwable $error) {
				Minz_Log::error('Reading lists: ' . $error->getMessage());
			}
		});
		$this->registerHook(Minz_HookType::EntriesRead, function (array $ids, bool $read): void {
			if ($this->sharingReadState) {
				return;
			}
			$this->sharingReadState = true;
			try {
				(new CurationSubscriptions())->shareReadState($ids, $read);
			} finally {
				$this->sharingReadState = false;
			}
		});
	}

	public function outputDefinitions(): array {
		return FreshRSS_Context::userConf()->attributeArray(self::OUTPUT_CONFIG)['outputs'] ?? [];
	}

	public function sharedRules(): string {
		return FreshRSS_Context::userConf()->attributeArray(self::OUTPUT_CONFIG)['shared_rules'] ?? '';
	}

	private function curatedTemplate(): string {
		$template = $this->getFile(self::PROMPT_FILENAME) ?? '';
		$shared = $this->sharedRules();
		return $template !== '' && $shared !== '' ? $shared . "\n" . $template : $template;
	}

	public function defaultOutput(): array {
		return [
			'name' => 'Important',
			'rules' => "Keep: A concrete world event or a Swiss or German political decision has substantial, lasting consequences for many people.\n"
				. "Keep: A technology breakthrough, setback, cryptography development or security issue has concrete consequences for widely used software, infrastructure or its users.\n"
				. "Keep: A game studio opens or closes, or a major strategy or platform change affects the games industry or developers broadly.\n"
				. "Skip: The main news is a routine game reveal, patch or cosmetic content update.",
			'enabled' => true, 'categories' => [], 'feeds' => [], 'passthrough' => false,
		];
	}

	private function outputEligible(FreshRSS_Entry $entry, array $output): bool {
		if (!$output['enabled']) {
			return false;
		}
		$restricted = $output['feeds'] !== [] || $output['categories'] !== [];
		if ($restricted && !in_array($entry->feedId(), $output['feeds'], true)
			&& !in_array($entry->feed()?->categoryId(), $output['categories'], true)) {
			return false;
		}
		$tags = $entry->tags();
		return in_array('rss-curation-classify', $tags, true)
			|| ($restricted && $output['passthrough'] && in_array('rss-curation-always', $tags, true));
	}

	private function outputPrompt(FreshRSS_Entry $entry, array $output): string {
		$rules = $output['rules'];
		$shared = $this->sharedRules();
		return ($shared === '' ? $rules : $shared . "\n" . $rules) . "\n--- Article ---\n"
			. $this->buildUserPrompt($entry, self::ARTICLE_TEMPLATE);
	}

	/** A malformed or failed response stays distinguishable from an editorial exclusion. */
	private function outputDecision(string $system, string $prompt): ?string {
		if (!$this->getUserConfigurationBool('enable_tags')) {
			return null;
		}
		$result = $this->callLlm($system, $prompt);
		$tags = array_values($result['tags'] ?? []);
		return in_array($tags, [['include'], ['exclude']], true) ? $tags[0] : null;
	}

	public function classifyOutputs(FreshRSS_Entry $entry): FreshRSS_Entry {
		$outputs = array_filter($this->outputDefinitions(), fn(array $output) => $this->outputEligible($entry, $output));
		if ($outputs === []) {
			return $entry;
		}
		$old = $entry->isUpdated() ? $this->loadExistingEntry($entry)?->attributeArray(self::OUTPUT_CONFIG) : [];
		$system = $this->getSystemPrompt();
		$record = [];
		$tags = $entry->tags();
		foreach ($outputs as $id => $output) {
			$prompt = $this->outputPrompt($entry, $output);
			$hash = hash('sha256', $system . "\0" . $prompt);
			$decision = null;
			if (($old[$id]['hash'] ?? '') === $hash) {
				$decision = $old[$id]['decision'];
			} else {
				try {
					$decision = $this->outputDecision($system, $prompt);
				} catch (Exception $e) {
					Minz_Log::warning('LLM Classification, custom feed ' . $id . ': ' . $e->getMessage());
				}
			}
			if ($decision === null) {
				$tags[] = 'rss-curation-failed-output-' . $id;
			} else {
				$record[$id] = ['hash' => $hash, 'decision' => $decision];
				if ($decision === 'include') {
					$tags[] = self::OUTPUT_TAG . $id;
				}
			}
		}
		$entry->_attribute(self::OUTPUT_CONFIG, $record ?: null);
		$entry->_tags($tags);
		return $entry;
	}

	/** Compare the two policies against stored reading copies. Manual Exclude wins in either view. */
	private function previewOutput(?array $saved, array $draft): array {
		$rows = [];
		$system = $this->getSystemPrompt();
		$scopes = [];
		foreach ([$saved, $draft] as $output) {
			if (empty($output['enabled'])) {
				continue;
			}
			$selectors = [];
			foreach (['feeds' => 'f:', 'categories' => 'c:'] as $key => $prefix) {
				if ($output[$key] !== []) {
					$selectors[] = $prefix . implode(',', $output[$key]);
				}
			}
			$mode = $output['passthrough'] ? '(#rss-curation-classify OR #rss-curation-always)' : '#rss-curation-classify';
			$scopes[] = $selectors === [] ? $mode : '(' . $mode . ' (' . implode(' OR ', $selectors) . '))';
		}
		if ($scopes === []) {
			return [];
		}
		$search = '!label:"Exclude" (' . implode(' OR ', array_unique($scopes)) . ')';
		$entries = FreshRSS_Factory::createEntryDao()->listWhere(filters: new FreshRSS_BooleanSearch($search), limit: 5);
		foreach ($entries as $entry) {
			$wasEligible = $saved !== null && $this->outputEligible($entry, $saved);
			$isEligible = $this->outputEligible($entry, $draft);
			if (!$wasEligible && !$isEligible) {
				continue;
			}
			// Reuse the result when only the name or source selection changed.
			$decisions = [];
			$row = ['title' => html_entity_decode($entry->title(), ENT_QUOTES | ENT_HTML5, 'UTF-8')];
			foreach (['before' => $wasEligible ? $saved : null, 'after' => $isEligible ? $draft : null] as $key => $output) {
				if ($output === null) {
					$row[$key] = 'Out of scope';
				} else {
					$prompt = $this->outputPrompt($entry, $output);
					$decisions[$prompt] ??= match ($this->outputDecision($system, $prompt)) {
						'include' => 'Selected', 'exclude' => 'Skipped', default => 'Unavailable',
					};
					$row[$key] = $decisions[$prompt];
				}
			}
			$rows[] = $row;
		}
		return $rows;
	}
}
