<?php
declare(strict_types=1);

trait CurationOutputEditor {
	public string $outputMessage = '';
	public bool $outputSaved = false;
	public ?array $outputDraft = null;
	public ?array $outputPreview = null;

	public function outputVersion(array $definition): string {
		return hash('sha256', json_encode($definition, JSON_THROW_ON_ERROR));
	}

	private function handleOutputAction(): bool {
		if (!Minz_Request::hasParam('output_action') && !Minz_Request::hasParam('output_id') && !Minz_Request::hasParam('shared_version')) {
			return false;
		}
		$this->outputMessage = '';
		$this->outputSaved = false;
		$this->outputPreview = $this->outputDraft = null;
		$action = Minz_Request::paramString('output_action');
		try {
			if ($action === 'preview') {
				$id = Minz_Request::paramString('output_id');
				$previous = $this->outputDefinitions()[$id] ?? null;
				$draft = $this->readOutputDraft($id, $previous);
				$this->outputPreview = $this->previewOutput($previous, $draft);
			} elseif (in_array($action, ['save', 'delete', 'shared'], true)) {
				$this->saveOutputAction($action);
			} else {
				throw new InvalidArgumentException('Unknown custom feed action.');
			}
		} catch (InvalidArgumentException $e) {
			$this->outputMessage = $e->getMessage();
		} catch (Exception $e) {
			Minz_Log::error('LLM Classification, custom feed editor: ' . $e->getMessage());
			$this->outputMessage = 'The action could not be completed. See the FreshRSS logs for details.';
		}
		return true;
	}

	private function validateRules(string $rules, bool $shared = false): void {
		$hasGeneralKeep = false;
		foreach (explode("\n", $rules) as $line) {
			$line = trim($line);
			if ($line === '') {
				continue;
			}
			if (!preg_match('/^(Keep|Skip)(?:\s+\[([^\[\]]+)\])?:\s*(\S.*)$/iu', $line, $match)
				|| ($match[2] !== '' && trim($match[2]) === '')) {
				throw new InvalidArgumentException('Use one Keep: or Skip: rule per line. A publication name can go in brackets before the colon.');
			}
			if (strcasecmp($match[1], 'Keep') === 0) {
				if ($shared) {
					throw new InvalidArgumentException('Shared exclusions accept only Skip rules.');
				}
				$hasGeneralKeep = $hasGeneralKeep || $match[2] === '';
			}
		}
		if (!$shared && !$hasGeneralKeep) {
			throw new InvalidArgumentException('Add a Keep rule that applies to every selected source.');
		}
	}

	private function scopeIds(string $field): array {
		if (!Minz_Request::hasParam($field)) {
			return [];
		}
		$values = Minz_Request::params()[$field];
		if (!is_array($values)) {
			throw new InvalidArgumentException('Invalid source selection.');
		}
		$ids = [];
		foreach ($values as $value) {
			$id = is_scalar($value) ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
			if ($id === false) {
				throw new InvalidArgumentException('Invalid source ID.');
			}
			$ids[] = $id;
		}
		sort($ids, SORT_NUMERIC);
		return array_values(array_unique($ids));
	}

	private function readOutputDraft(string $id, ?array $previous): array {
		$draft = [
			'name' => Minz_Request::paramString('output_name', plaintext: true),
			'rules' => str_replace("\r\n", "\n", Minz_Request::paramString('output_rules', plaintext: true)),
			'enabled' => Minz_Request::paramBoolean('output_enabled'),
			'categories' => $this->scopeIds('output_categories'), 'feeds' => $this->scopeIds('output_feeds'),
			'passthrough' => Minz_Request::paramBoolean('output_passthrough'),
		];
		$this->outputDraft = ['id' => $id, 'version' => Minz_Request::paramString('output_version')] + $draft;
		if ($id !== '' && ($previous === null || !hash_equals($this->outputVersion($previous), Minz_Request::paramString('output_version')))) {
			throw new InvalidArgumentException('This feed has changed. Reopen the settings to edit the latest version.');
		}
		if ($draft['name'] === '' || mb_strlen($draft['name']) > 100) {
			throw new InvalidArgumentException('Use a feed name between 1 and 100 characters.');
		}
		if ($draft['passthrough'] && !$draft['categories'] && !$draft['feeds']) {
			throw new InvalidArgumentException('Select a category or subscription to include pass-through sources.');
		}
		foreach ($draft['categories'] as $category) {
			if (!in_array($category, $previous['categories'] ?? [], true) && FreshRSS_Factory::createCategoryDao()->searchById($category) === null) {
				throw new InvalidArgumentException('A selected category no longer exists.');
			}
		}
		foreach ($draft['feeds'] as $feed) {
			if (!in_array($feed, $previous['feeds'] ?? [], true) && FreshRSS_Factory::createFeedDao()->searchById($feed) === null) {
				throw new InvalidArgumentException('A selected subscription no longer exists.');
			}
		}
		$this->validateRules($draft['rules']);
		return $draft;
	}

	/** Keep the definition and its native query in one FreshRSS configuration-file replacement. */
	private function saveOutputAction(string $action): void {
		$user = Minz_User::name() ?? '';
		$lock = fopen(USERS_PATH . '/' . $user . '/curation-outputs.lock', 'c');
		if ($lock === false) {
			throw new RuntimeException('Could not open the custom feed settings lock.');
		}
		try {
			if (!flock($lock, LOCK_EX)) {
				throw new RuntimeException('Could not lock custom feed settings.');
			}
			// A second request may have finished between rendering or submitting the form and acquiring the lock.
			$conf = FreshRSS_UserConfiguration::getForUser($user);
			if ($conf === null) {
				throw new RuntimeException('Could not read user configuration.');
			}
			$settings = $conf->attributeArray(self::OUTPUT_CONFIG) ?? [];
			$queries = $conf->queries;
			if ($action === 'shared') {
				$current = $settings['shared_rules'] ?? '';
				if (!hash_equals(hash('sha256', $current), Minz_Request::paramString('shared_version'))) {
					throw new InvalidArgumentException('Shared exclusions have changed. Reopen the settings before editing.');
				}
				$rules = str_replace("\r\n", "\n", Minz_Request::paramString('shared_rules', plaintext: true));
				$this->validateRules($rules, shared: true);
				$settings['shared_rules'] = $rules;
			} else {
				$outputs = $settings['outputs'] ?? [];
				$id = Minz_Request::paramString('output_id');
				$previous = $outputs[$id] ?? null;
				$key = $this->managedQueryKey($queries, $previous, $id);
				if ($action === 'delete') {
					if ($previous === null || $previous['enabled'] || !hash_equals($this->outputVersion($previous), Minz_Request::paramString('output_version'))) {
						throw new InvalidArgumentException('Disable and save the feed before deleting its current version.');
					}
					unset($outputs[$id]);
					if ($key !== null) {
						unset($queries[$key]);
					}
				} else {
					$draft = $this->readOutputDraft($id, $previous);
					$this->checkOutputName($draft['name'], $id, $outputs, $key, $queries);
					$id = $id !== '' ? $id : 'f' . bin2hex(random_bytes(10));
					$query = $key === null ? [] : $queries[$key];
					// Honor a native token rotation or query deletion; never revive a revoked URL.
					$draft['token'] = $query['token'] ?? FreshRSS_UserQuery::generateToken($id);
					$draft['query_id'] = $key ?? ($queries === [] ? 0 : max(array_keys($queries)) + 1);
					$outputs[$id] = $draft;
					$query['name'] = htmlspecialchars($draft['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
					$query['token'] = $draft['token'];
					$query['search'] = $this->outputSearch($id);
					$query['get'] = 'a';
					$query['state'] = FreshRSS_Entry::STATE_ALL;
					$query['shareRss'] = $draft['enabled']
						&& ($key === null || !$previous['enabled'] || !empty($query['shareRss']));
					if (!$draft['enabled']) {
						$query['shareOpml'] = false;
					}
					unset($query['url']); // FreshRSS derives the reader URL from the current search.
					$queries[$draft['query_id']] = $query;
				}
				$settings['outputs'] = $outputs;
			}
			$conf->_attribute(self::OUTPUT_CONFIG, $settings);
			$conf->queries = $queries;
			if (!$conf->save()) {
				throw new RuntimeException('Could not save user configuration.');
			}
			// Keep the active request's view in sync with the saved values.
			$active = FreshRSS_Context::userConf();
			$active->_attribute(self::OUTPUT_CONFIG, $settings);
			$active->queries = $conf->queries;
			$this->outputDraft = null;
			$this->outputSaved = true;
			$this->outputMessage = $action === 'delete' ? 'Custom feed deleted.' : 'Settings saved.';
		} finally {
			fclose($lock);
		}
		if ($action !== 'shared') {
			// A failed subscription update is retried by the ordinary refresh job.
			(new CurationSubscriptions())->synchronize();
		}
	}

	private function outputSearch(string $id): string {
		return '!label:"Exclude" #' . self::OUTPUT_TAG . $id;
	}

	private function managedQueryKey(array $queries, ?array $previous, string $id): ?int {
		if ($previous === null) {
			return null;
		}
		foreach ($queries as $key => $query) {
			if (($query['token'] ?? '') === $previous['token']) {
				return $key;
			}
		}
		$key = $previous['query_id'];
		if (isset($queries[$key]['search'])) {
			$search = $this->outputSearch($id);
			$canonical = (new FreshRSS_BooleanSearch($search))->toString(expandUserQueries: false);
			if (in_array($queries[$key]['search'], [$search, $canonical], true)) {
				return $key;
			}
		}
		return null;
	}

	private function checkOutputName(string $name, string $id, array $outputs, ?int $ownQuery, array $queries): void {
		$names = ['Curated'];
		foreach ($outputs as $otherId => $output) {
			if ($otherId !== $id) {
				$names[] = $output['name'];
			}
		}
		foreach ($queries as $key => $query) {
			if ($key !== $ownQuery) {
				$names[] = html_entity_decode($query['name'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
			}
		}
		if (in_array(mb_strtolower($name), array_map('mb_strtolower', $names), true)) {
			throw new InvalidArgumentException('Choose a name that is not already used by a feed or saved query.');
		}
	}
}
