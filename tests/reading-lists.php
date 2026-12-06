<?php
declare(strict_types=1);

/** Use the same repeated i= parameters as NetNewsWire's Google Reader client. */
function readerApi(string $path, string $auth = '', ?string $post = null): string {
	$request = curl_init('http://127.0.0.1/api/greader.php/' . $path);
	curl_setopt_array($request, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
	if ($auth !== '') {
		curl_setopt($request, CURLOPT_HTTPHEADER, ['Authorization: GoogleLogin auth=' . $auth]);
	}
	if ($post !== null) {
		curl_setopt($request, CURLOPT_POSTFIELDS, $post);
	}
	$body = curl_exec($request);
	check(is_string($body) && curl_getinfo($request, CURLINFO_RESPONSE_CODE) === 200, 'Reader API failed at ' . strtok($path, '?'));
	return trim($body);
}

function subscriptionFor(string $output): ?FreshRSS_Feed {
	foreach (FreshRSS_Factory::createFeedDao()->listFeeds() as $feed) {
		if ($feed->attributeString(CurationSubscriptions::KEY) === $output) {
			return $feed;
		}
	}
	return null;
}

function checkReadingLists(array $outputs, FreshRSS_Entry $original): void {
	$entryDao = FreshRSS_Factory::createEntryDao();
	$login = readerApi('accounts/ClientLogin', post: http_build_query(['Email' => 'tester', 'Passwd' => 'reader-test']));
	check(preg_match('/^Auth=(.+)$/m', $login, $m) === 1, 'Missing FreshRSS API login');
	$auth = trim($m[1]);
	$api = 'reader/api/0/';
	$token = readerApi($api . 'token', $auth);
	$list = json_decode(readerApi($api . 'subscription/list?output=json', $auth), true, flags: JSON_THROW_ON_ERROR)['subscriptions'];
	$family = [$original->id()];
	$expectedCalls = fixtureCalls();
	foreach ($outputs as $key => $name) {
		$feed = subscriptionFor($key);
		check($feed !== null && $feed->name() === $name, 'Missing managed ' . $name);
		$subscription = array_values(array_filter($list, static fn($sub) => $sub['id'] === 'feed/' . $feed->id()))[0] ?? [];
		check(($subscription['title'] ?? null) === $name && $subscription['categories'][0]['label'] === 'Reading lists', 'Wrong subscription metadata');
		$items = json_decode(readerApi($api . 'stream/contents/feed/' . $feed->id() . '?output=json&n=100', $auth), true)['items'];
		$copy = $entryDao->searchByGuid($feed->id(), $original->id());
		check($copy !== null && $copy->content(false) === $original->content(false) && $copy->link() === $original->link()
			&& $copy->isRead() === $original->isRead(), 'Reading copy differs');
		check(count(array_filter($items, static fn($item) => $item['origin']['streamId'] === 'feed/' . $feed->id()
			&& $item['id'] === sprintf('tag:google.com,2005:reader/item/%016x', (int)$copy->id()))) === 1, 'Reader cannot open the copy');
		$family[] = $copy->id();
	}
	check(count(array_unique($family)) === count($outputs) + 1, 'Client IDs collided');

	// Exercise a reply from the publisher and a repeated-ID-field batch from a subscription.
	$wasRead = $original->isRead();
	$lastFeed = $feed->id();
	$batch = $entryDao->listIdsWhere('f', $lastFeed, limit: 0);
	foreach ([[$family[0]], $batch, [$family[1]]] as $i => $ids) {
		$read = $i === 1 ? $wasRead : !$wasRead;
		$request = 'T=' . urlencode($token) . ($read ? '&a=' : '&r=') . 'user/-/state/com.google/read';
		foreach ($ids as $id) {
			$request .= sprintf('&i=tag:google.com,2005:reader/item/%016x', (int)$id);
		}
		check(readerApi($api . 'edit-tag', $auth, $request) === 'OK', 'Article status write failed');
		$unread = json_decode(readerApi($api . 'stream/items/ids?' . http_build_query(['s' => 'user/-/state/com.google/reading-list',
			'xt' => 'user/-/state/com.google/read', 'n' => 1000]), $auth), true)['itemRefs'];
		foreach ($family as $id) {
			check(in_array($id, array_column($unread, 'id'), true) !== $read, 'Read states diverged in next sync');
		}
	}
	$entryDao->markRead($family[0], $wasRead);
	$tags = FreshRSS_Factory::createTagDao();
	$exclude = $tags->searchByName('Exclude')->id();
	check($entryDao->markFavorite($family[1], true) !== false && $tags->tagEntry($exclude, $family[1]), 'Could not correct a copy');
	FreshRSS_feed_Controller::actualizeFeedsAndCommit($lastFeed);
	check($entryDao->searchById($original->id())->isFavorite() === true, 'Withdrawing the copy lost its bookmark');
	foreach (array_slice($family, 1) as $id) {
		check($entryDao->searchById($id) === null, 'Exclude failed to withdraw a copy');
	}
	check($tags->tagEntry($exclude, $original->id(), false), 'Could not undo Exclude');
	FreshRSS_feed_Controller::actualizeFeedsAndCommit($lastFeed);
	check($entryDao->searchByGuid($lastFeed, $original->id()) !== null, 'Undoing Exclude did not restore eligible copies');
	check(fixtureCalls() === $expectedCalls, 'Reading list operations caused extra publisher processing');
	echo "PASS  three reader subscriptions, shared article and batch read state, global Exclude and bookmark preservation\n";
}
