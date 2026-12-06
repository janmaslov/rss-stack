<?php
declare(strict_types=1);

/** Materialize saved queries for readers that only display actual subscriptions. */
final class CurationSubscriptions extends Minz_ModelPdo {
	public const KEY = 'rss_curation_subscription';

	private FreshRSS_FeedDAO $feeds;
	private FreshRSS_EntryDAO $entries;

	public function __construct() {
		parent::__construct();
		$this->feeds = FreshRSS_Factory::createFeedDao();
		$this->entries = FreshRSS_Factory::createEntryDao();
	}

	/** Only feeds created with our stable output ID belong to this integration. */
	private function managed(): array {
		return array_filter($this->feeds->listFeeds(), static fn($feed) => $feed->attributeString(self::KEY) !== null);
	}

	public function synchronize(): void {
		$user = Minz_User::name();
		if ($user === null || $user === Minz_User::INTERNAL_USER) {
			return;
		}
		$lock = fopen(USERS_PATH . '/' . $user . '/curation-outputs.lock', 'c');
		if (!$lock) {
			throw new RuntimeException('Cannot open the reading list lock.');
		}
		try {
			if (!flock($lock, LOCK_EX)) {
				throw new RuntimeException('Cannot lock reading lists.');
			}
			// An editor may have completed while this refresh was processing publishers.
			$conf = FreshRSS_UserConfiguration::getForUser($user);
			if ($conf === null) {
				throw new RuntimeException('Reading account configuration unavailable.');
			}
			$queries = $this->queries($conf);
			$this->beginTransaction();
			try {
				$managed = $this->managed();
				$existing = [];
				$copyIds = [];
				foreach ($managed as $feed) {
					$ids = $this->entries->listIdsWhere('f', $feed->id(), limit: 0);
					if ($ids === null) {
						throw new RuntimeException('Could not identify existing subscription entries.');
					}
					$copyIds += array_fill_keys($ids, true);
				}
				$changed = false;
				foreach ($managed as $feed) {
					$key = $feed->attributeString(self::KEY);
					$existing[$key] = $feed;
					$this->forwardLabels($feed->id());
					if (!isset($queries[$key])) {
						$this->syncEntries($feed->id(), []);
						if ($this->feeds->deleteFeed($feed->id()) !== 1) {
							throw new RuntimeException('Could not retire reading list.');
						}
						$changed = true;
					}
				}
				foreach ($queries as $key => $query) {
					$url = $query->sharedUrlRss(false);
					if ($url === '') {
						$url = Minz_Url::display(['c' => 'index', 'a' => 'rss', 'params' => [
							'get' => 'a', 'search' => $query->getSearch()->toString(), 'state' => $query->getState(),
						]], '', true);
					}
					$name = $query->getName();
					$feed = $existing[$key] ?? null;
					if ($feed === null) {
						$id = $this->createFeed($key, $name, $url);
						$changed = true;
					} else {
						$id = $feed->id();
						if ($feed->name() !== $name || $feed->url(false) !== $url || $feed->priority() !== FreshRSS_Feed::PRIORITY_CATEGORY) {
							if (!$this->feeds->updateFeed($id, ['name' => $name, 'url' => $url, 'priority' => FreshRSS_Feed::PRIORITY_CATEGORY])) {
								throw new RuntimeException('Could not update reading list.');
							}
							$changed = true;
						}
					}
					$ids = $this->entries->listIdsWhere('a', state: $query->getState(), filters: $query->getSearch(), order: 'ASC', limit: 0);
					if ($ids === null) {
						throw new RuntimeException('Could not evaluate the saved query.');
					}
					$originals = array_values(array_filter($ids, static fn($entryId) => !isset($copyIds[$entryId])));
					if ($this->syncEntries($id, $originals)) {
						$changed = true;
					}
				}
				$this->commit();
			} catch (Throwable $error) {
				if ($this->inTransaction()) {
					$this->rollBack();
				}
				throw $error;
			}
			if ($changed) {
				invalidateHttpCache($user);
				FreshRSS_UserDAO::touch();
			}
		} finally {
			fclose($lock);
		}
	}

	private function queries(FreshRSS_UserConfiguration $conf): array {
		$definitions = $conf->attributeArray('rss_curation_outputs')['outputs'] ?? [];
		$result = [];
		foreach ($conf->queries as $index => $raw) {
			if (($raw['get'] ?? 'a') !== 'a') {
				continue;
			}
			$key = null;
			if (($raw['name'] ?? '') === 'Curated' && str_contains($raw['search'] ?? '', 'rss-curation-')) {
				$key = 'curated';
			} else {
				foreach ($definitions as $id => $definition) {
					if ($definition['enabled'] && ($definition['token'] === ($raw['token'] ?? null) ||
						($definition['query_id'] === $index && str_contains($raw['search'] ?? '', '#rss-curation-output-' . $id)))) {
						$key = $id;
						break;
					}
				}
			}
			if ($key !== null) {
				$result[$key] = new FreshRSS_UserQuery($raw, FreshRSS_Context::categories(), FreshRSS_Context::labels());
			}
		}
		return $result;
	}

	private function createFeed(string $key, string $name, string $url): int {
		$categories = FreshRSS_Factory::createCategoryDao();
		$category = $categories->searchByName('Reading lists')?->id() ?? $categories->addCategory(['name' => 'Reading lists']);
		if (!$category || $this->feeds->searchByUrl($url) !== null) {
			throw new RuntimeException('Could not create reading list: category unavailable or feed URL already subscribed.');
		}
		$id = $this->feeds->addFeed(['category' => $category, 'name' => $name, 'url' => $url,
			'website' => '', 'description' => '', 'lastUpdate' => time(), 'priority' => FreshRSS_Feed::PRIORITY_CATEGORY,
			'ttl' => -1, 'attributes' => [self::KEY => $key]]);
		if (!$id) {
			throw new RuntimeException('Could not create reading list.');
		}
		return $id;
	}

	private function forwardLabels(int $feed): void {
		$tags = FreshRSS_Factory::createTagDao();
		$rows = $this->fetchAssoc('SELECT e.id, e.guid, t.id AS tag FROM `_entry` e
			JOIN `_entrytag` et ON et.id_entry=e.id JOIN `_tag` t ON t.id=et.id_tag
			WHERE e.id_feed=:feed AND t.name IN (\'Include\',\'Exclude\')', [':feed' => $feed]);
		if ($rows === null) {
			throw new RuntimeException('Could not read manual corrections.');
		}
		foreach ($rows as $row) {
			if ($this->entries->searchById((string)$row['guid']) !== null &&
				(!$tags->tagEntry((int)$row['tag'], (string)$row['guid'], true) ||
				 !$tags->tagEntry((int)$row['tag'], (string)$row['id'], false))) {
				throw new RuntimeException('Could not apply manual correction to publisher article.');
			}
		}
	}

	private function syncEntries(int $feed, array $ids): bool {
		// Compare just IDs and publisher hashes before loading any article bodies.
		$rows = $this->fetchAssoc('SELECT c.id, c.guid, c.is_favorite, o.id AS original,
			CASE WHEN c.hash=o.hash THEN 1 ELSE 0 END AS current_hash FROM `_entry` c
			LEFT JOIN `_entry` o ON o.id=CAST(c.guid AS BIGINT) WHERE c.id_feed=:feed', [':feed' => $feed]);
		if ($rows === null) {
			throw new RuntimeException('Could not read subscription entries.');
		}
		$copies = array_column($rows, null, 'guid');
		$wanted = array_fill_keys($ids, true);
		$changed = false;
		foreach ($copies as $source => $copy) {
			if (isset($wanted[$source])) {
				continue;
			}
			if ($copy['is_favorite'] && $copy['original'] !== null &&
				$this->entries->markFavorite([(string)$source], true) === false) {
				throw new RuntimeException('Could not preserve the publisher bookmark.');
			}
			$stmt = $this->pdo->prepare('DELETE FROM `_entry` WHERE id_feed=? AND id=?');
			if (!$stmt || !$stmt->execute([$feed, $copy['id']])) {
				throw new RuntimeException('Could not withdraw the subscription entry.');
			}
			$changed = true;
		}
		foreach ($ids as $source) {
			$copy = $copies[$source] ?? null;
			if (!empty($copy['current_hash'])) {
				continue;
			}
			$original = $this->entries->searchById($source);
			if ($original === null) {
				throw new RuntimeException('Publisher entry disappeared during synchronization.');
			}
			$values = $original->toArray();
			$values['guid'] = $source;
			$values['id_feed'] = $feed;
			$values['tags'] = '';
			// Keep reader-facing metadata such as enclosures, but never duplicate adapter records.
			unset($values['attributes']['rss_curation'], $values['attributes']['rss_curation_outputs']);
			if ($copy === null) {
				$values['id'] = uTimeString();
				$values['is_favorite'] = false;
				if (!$this->entries->addEntry($values, false) || $this->entries->searchIdByGuid($feed, $source) === null) {
					throw new RuntimeException('Could not insert the subscription entry.');
				}
			} else {
				$values['is_read'] = $values['is_favorite'] = $values['lastUserModified'] = null;
				if (!$this->entries->updateEntry($values)) {
					throw new RuntimeException('Could not update the subscription entry.');
				}
			}
			$changed = true;
		}
		if ($changed && $this->feeds->updateCachedValues($feed) === false) {
			throw new RuntimeException('Could not update subscription counts.');
		}
		return $changed;
	}

	public function shareReadState(array $ids, bool $read): void {
		$managed = $this->managed();
		if (!$managed) {
			return;
		}
		// Read only identity and status, even when a client submits hundreds of IDs.
		$feedIds = implode(',', array_map('intval', array_keys($managed)));
		$related = [];
		foreach (array_chunk($ids, 200) as $batch) {
			$parameters = [];
			foreach (array_values($batch) as $i => $id) {
				$parameters[':item' . $i] = (string)$id;
			}
			$in = implode(',', array_keys($parameters));
			$roots = "SELECT CASE WHEN id_feed IN ($feedIds) THEN CAST(guid AS BIGINT) ELSE id END AS root
				FROM `_entry` WHERE id IN ($in) AND is_read=" . (int)$read;
			// Each row has one publisher ID. Match copies only in our managed subscriptions.
			$rows = $this->fetchColumn("SELECT e.id FROM ($roots) r JOIN `_entry` e
				ON (e.id=r.root OR (e.id_feed IN ($feedIds) AND e.guid=CAST(r.root AS CHAR(32))))
				WHERE e.is_read=" . (int)!$read, 0, $parameters);
			if ($rows === null) {
				throw new RuntimeException('Could not look up related reader entries.');
			}
			foreach ($rows as $row) {
				$related[(string)$row] = (string)$row;
			}
		}
		if ($related && $this->entries->markRead(array_values($related), $read) === false) {
			throw new RuntimeException('Could not synchronize subscription read states.');
		}
	}
}
