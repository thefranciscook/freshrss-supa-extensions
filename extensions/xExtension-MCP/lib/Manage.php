<?php

declare(strict_types=1);

/**
 * The tools that change subscriptions: categories, feeds, OPML import. Only offered when the person ticked
 * "also let it manage my subscriptions" on the consent page (scope feeds:manage).
 * Goes through the same FreshRSS functions as the web UI and the Google Reader API, so limits, defaults and
 * cleanup (favicons, saved queries of a deleted feed) behave the same.
 *
 * FreshRSS keeps names and URLs HTML-encoded in the database: what comes in is encoded, what goes out is decoded.
 */
final class Mcp_Manage {

	public const TOOLS = ['create_category', 'add_feed', 'move_feed', 'remove_feed', 'rename_category', 'import_opml'];
	private const OPML_MAX_BYTES = 2_000_000;
	/** import_opml fetches the new feeds right away for at most this long; the rest come with the next scheduled refresh */
	private const IMPORT_FETCH_SECONDS = 20;
	private const IMPORT_LIST_MAX = 200;

	/** @return list<array<string,mixed>> */
	public static function definitions(): array {
		$category = 'A category id or name from list_feeds (case does not matter). A name that doesn\'t exist yet creates that category.';
		$write = static fn(bool $destructive, bool $openWorld = false): array => [
			'readOnlyHint' => false, 'destructiveHint' => $destructive, 'idempotentHint' => true, 'openWorldHint' => $openWorld,
		];
		return [
			[
				'name' => 'create_category',
				'title' => 'Create a category',
				'description' => 'Create a new, empty category. If one with this name (any case) already exists, nothing changes '
					. 'and that one is returned with created=false.',
				'inputSchema' => ['type' => 'object', 'required' => ['name'], 'properties' => [
					'name' => ['type' => 'string', 'description' => 'The category name.'],
				]],
				'annotations' => $write(false),
			],
			[
				'name' => 'add_feed',
				'title' => 'Subscribe to a feed',
				'description' => 'Subscribe to an RSS, Atom or JSON feed and fetch its articles right away. The url can also be a '
					. 'website\'s address: FreshRSS looks for the feed it announces. Returns the new feed\'s id and how many articles it fetched.',
				'inputSchema' => ['type' => 'object', 'required' => ['url'], 'properties' => [
					'url' => ['type' => 'string', 'description' => 'The feed\'s (or website\'s) http(s) address.'],
					'category' => ['type' => 'string', 'description' => $category . ' Leave out for the default category.'],
				]],
				'annotations' => $write(false, true),
			],
			[
				'name' => 'move_feed',
				'title' => 'Move a feed',
				'description' => 'Move a feed to another category. Its articles stay as they are.',
				'inputSchema' => ['type' => 'object', 'required' => ['feed_id', 'category'], 'properties' => [
					'feed_id' => ['type' => 'string', 'description' => 'The feed id from list_feeds.'],
					'category' => ['type' => 'string', 'description' => $category],
				]],
				'annotations' => $write(false),
			],
			[
				'name' => 'remove_feed',
				'title' => 'Unsubscribe from a feed',
				'description' => 'Unsubscribe from a feed and delete all its stored articles, starred ones included. This cannot be '
					. 'undone (subscribing again only brings back the articles the feed still publishes), so only do it when the person '
					. 'clearly asked for this feed to go. Returns the feed\'s url so it can be added again.',
				'inputSchema' => ['type' => 'object', 'required' => ['feed_id'], 'properties' => [
					'feed_id' => ['type' => 'string', 'description' => 'The feed id from list_feeds.'],
				]],
				'annotations' => $write(true),
			],
			[
				'name' => 'rename_category',
				'title' => 'Rename a category',
				'description' => 'Give a category a new name. Its feeds stay in it.',
				'inputSchema' => ['type' => 'object', 'required' => ['category_id', 'name'], 'properties' => [
					'category_id' => ['type' => 'string', 'description' => 'The category id from list_feeds (or its current name).'],
					'name' => ['type' => 'string', 'description' => 'The new name.'],
				]],
				'annotations' => $write(false),
			],
			[
				'name' => 'import_opml',
				'title' => 'Import an OPML file',
				'description' => 'Subscribe to every feed in an OPML document (the usual export format of feed readers and podcast apps), '
					. 'creating its categories (outline folders) as needed. Feeds already followed are skipped. The new feeds are fetched '
					. 'for up to ' . self::IMPORT_FETCH_SECONDS . ' seconds; the rest arrive with the next scheduled refresh.',
				'inputSchema' => ['type' => 'object', 'required' => ['content'], 'properties' => [
					'content' => ['type' => 'string', 'description' => 'The OPML XML itself (not a URL), up to 2 MB.'],
					'category' => ['type' => 'string', 'description' => 'Put every imported feed in this category instead of the OPML\'s '
						. 'own folders. ' . $category],
				]],
				'annotations' => $write(false, true),
			],
		];
	}

	/**
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>
	 */
	public function call(string $name, array $args): array {
		$result = match ($name) {
			'create_category' => $this->createCategory($args),
			'add_feed' => $this->addFeed($args),
			'move_feed' => $this->moveFeed($args),
			'remove_feed' => $this->removeFeed($args),
			'rename_category' => $this->renameCategory($args),
			'import_opml' => $this->importOpml($args),
			default => throw new InvalidArgumentException('Unknown tool ' . $name),
		};
		invalidateHttpCache();  // so open FreshRSS tabs and API clients see the change
		return $result;
	}

	// ── Tools ──────────────────────────────────────────────────────────────────

	/**
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>
	 */
	private function createCategory(array $args): array {
		$name = self::name($args, 'name');
		$existing = $this->categoryNamed($name);
		if ($existing !== null) {
			return ['created' => false, 'category' => self::cat($existing), 'note' => 'A category with this name already exists.'];
		}
		return ['created' => true, 'category' => self::cat($this->newCategory($name))];
	}

	/**
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>
	 */
	private function addFeed(array $args): array {
		$url = self::str($args, 'url');
		if ($url === '') {
			throw new InvalidArgumentException('url is required');
		}
		if (preg_match('#^([a-z][a-z0-9+.-]*):#i', $url, $m) && !in_array(strtolower($m[1]), ['http', 'https'], true)
			&& !preg_match('#^[^/:]+:\d+(/|$)#', $url)) {  // (host:port without a scheme is fine)
			throw new InvalidArgumentException('Only http and https feeds can be added');
		}
		$feedDAO = FreshRSS_Factory::createFeedDao();
		$encoded = self::enc($url);
		$known = $feedDAO->searchByUrl($encoded) ?? $feedDAO->searchByUrl(self::enc((string)FreshRSS_http_Util::checkUrl($url)));
		if ($known !== null) {
			return ['added' => false, 'already_subscribed' => true, 'feed' => $this->feedInfo($known)];
		}
		$limits = FreshRSS_Context::systemConf()->limits;
		if ($limits['max_feeds'] > 0 && $feedDAO->count() >= $limits['max_feeds']) {
			throw new InvalidArgumentException('This account already has the most feeds allowed (' . $limits['max_feeds'] . ').');
		}
		[$cat, $catCreated] = $this->categoryFor(self::str($args, 'category'));

		$kind = preg_match('/(?:\b|_)json(?:\b|_)/i', $url) === 1 ? FreshRSS_Feed::KIND_JSONFEED : FreshRSS_Feed::KIND_RSS;
		try {
			$feed = FreshRSS_feed_Controller::addFeed($encoded, cat_id: $cat->id(), kind: $kind);
		} catch (FreshRSS_AlreadySubscribed_Exception $e) {
			// The address led to a feed that is already followed (e.g. a website whose feed is subscribed)
			$this->dropIfCreated($cat, $catCreated);
			$name = self::plain($e->feedName());
			$match = array_values(array_filter($feedDAO->listFeeds(), static fn(FreshRSS_Feed $f) => self::plain($f->name()) === $name));
			return ['added' => false, 'already_subscribed' => true]
				+ (count($match) === 1 ? ['feed' => $this->feedInfo($match[0])] : ['feed' => ['name' => $name]]);
		} catch (FreshRSS_BadUrl_Exception) {
			$this->dropIfCreated($cat, $catCreated);
			throw new InvalidArgumentException('Not a valid address: ' . $url);
		} catch (FreshRSS_Feed_Exception | FreshRSS_FeedNotAdded_Exception | Minz_Exception $e) {
			$this->dropIfCreated($cat, $catCreated);
			$reason = trim(preg_replace('/\s*\[[^\]]*\]\s*$/', '', $e->getMessage()) ?? '');  // (drop the trailing "[url]")
			throw new InvalidArgumentException('Could not subscribe to ' . $url . ': no feed found there, or the site could not be '
				. 'reached' . ($reason !== '' ? ' (' . $reason . ')' : '') . '. Check the address, or look for a link to the RSS/Atom '
				. 'feed on the site and try that.');
		}
		$fresh = $feedDAO->searchById($feed->id()) ?? $feed;
		return ['added' => true, 'feed' => $this->feedInfo($fresh), 'articles' => $fresh->nbEntries()]
			+ ($catCreated ? ['category_created' => true] : []);
	}

	/**
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>
	 */
	private function moveFeed(array $args): array {
		$feed = $this->feedById($args);
		$target = self::str($args, 'category');
		if ($target === '') {
			throw new InvalidArgumentException('category is required: the id or name of the category to move the feed to');
		}
		$from = $this->categoryById($feed->categoryId());
		[$cat, $catCreated] = $this->categoryFor($target);
		if ($cat->id() === $feed->categoryId()) {
			return ['moved' => false, 'feed' => $this->feedInfo($feed), 'note' => 'The feed is already in that category.'];
		}
		if (!FreshRSS_feed_Controller::moveFeed($feed->id(), $cat->id())) {
			$this->dropIfCreated($cat, $catCreated);
			throw new RuntimeException('FreshRSS could not move the feed');
		}
		$moved = FreshRSS_Factory::createFeedDao()->searchById($feed->id()) ?? $feed;
		return ['moved' => true, 'feed' => $this->feedInfo($moved), 'from' => $from === null ? null : self::cat($from), 'to' => self::cat($cat)]
			+ ($catCreated ? ['category_created' => true] : []);
	}

	/**
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>
	 */
	private function removeFeed(array $args): array {
		$feed = $this->feedById($args);
		$info = $this->feedInfo($feed);
		$articles = $feed->nbEntries();
		if (!FreshRSS_feed_Controller::deleteFeed($feed->id())) {
			throw new RuntimeException('FreshRSS could not remove the feed');
		}
		Minz_Log::notice('MCP: removed feed ' . $feed->id() . ' (' . $info['url'] . ')');
		return ['removed' => true, 'feed' => $info, 'articles_deleted' => $articles];
	}

	/**
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>
	 */
	private function renameCategory(array $args): array {
		$ref = self::str($args, 'category_id');
		if ($ref === '') {
			throw new InvalidArgumentException('category_id is required');
		}
		$cat = ctype_digit($ref) ? $this->categoryById((int)$ref) : $this->categoryNamed($ref);
		if ($cat === null) {
			throw new InvalidArgumentException('No category ' . (ctype_digit($ref) ? 'with id ' : 'named ') . $ref . '. Use list_feeds to see them.');
		}
		if ($cat->id() === FreshRSS_CategoryDAO::DEFAULTCATEGORYID) {
			throw new InvalidArgumentException('"' . self::plain($cat->name()) . '" is FreshRSS\'s default category, and its name can\'t be '
				. 'changed. To use another name, create_category and move its feeds there with move_feed.');
		}
		$name = self::name($args, 'name');
		$old = self::plain($cat->name());
		if ($old === $name) {
			return ['renamed' => false, 'category' => self::cat($cat), 'note' => 'The category already has this name.'];
		}
		$other = $this->categoryNamed($name);
		if ($other !== null && $other->id() !== $cat->id()) {
			throw new InvalidArgumentException('Another category is already called "' . self::plain($other->name()) . '" (id ' . $other->id()
				. '). Move its feeds with move_feed instead, or pick another name.');
		}
		$this->refuseTagName($name);
		$ok = FreshRSS_Factory::createCategoryDao()->updateCategory($cat->id(),
			['name' => self::enc($name), 'kind' => $cat->kind(), 'attributes' => $cat->attributes()]);
		if ($ok === false) {
			throw new RuntimeException('FreshRSS could not rename the category');
		}
		return ['renamed' => true, 'category' => ['id' => (string)$cat->id(), 'name' => $name], 'old_name' => $old];
	}

	/**
	 * @param array<string,mixed> $args
	 * @return array<string,mixed>
	 */
	private function importOpml(array $args): array {
		$content = is_string($args['content'] ?? null) ? trim($args['content']) : '';
		if ($content === '') {
			throw new InvalidArgumentException('content is required: the OPML document itself');
		}
		if (strlen($content) > self::OPML_MAX_BYTES) {
			throw new InvalidArgumentException('That OPML is too big (over 2 MB). Split it into smaller files.');
		}
		$feedDAO = FreshRSS_Factory::createFeedDao();
		$catDAO = FreshRSS_Factory::createCategoryDao();
		$feedsBefore = $feedDAO->listFeeds();
		$known = [];
		foreach ($feedsBefore as $f) {
			$known[self::urlKey(self::plain($f->url()))] = true;
		}
		// FreshRSS's import would overwrite the name, website and settings of feeds that are already followed: leave them out
		[$content, $urls, $already] = self::withoutKnownFeeds($content, static fn(string $url): bool => isset($known[self::urlKey($url)]));
		if ($urls === []) {
			if ($already > 0) {
				return ['feeds_added' => 0, 'already_subscribed' => $already, 'note' => 'Every feed in it is already followed.'];
			}
			throw new InvalidArgumentException('No feeds found: an OPML lists each feed as <outline xmlUrl="…"/>.');
		}
		$forced = null;
		$forcedCreated = false;
		if (self::str($args, 'category') !== '') {
			[$forced, $forcedCreated] = $this->categoryFor(self::str($args, 'category'));
		}

		$catsBefore = $catDAO->listCategories(prePopulateFeeds: false);

		$import = new FreshRSS_Import_Service(Minz_User::name());
		// Not a trusted source: cURL options (cookies, proxies, headers) and dynamic OPML folders in the file are ignored
		$import->importOpml($content, $forced, false);

		$added = array_diff_key($feedDAO->listFeeds(), $feedsBefore);
		$newCats = array_diff_key($catDAO->listCategories(prePopulateFeeds: false), $catsBefore);
		$addedKeys = [];
		foreach ($added as $f) {
			$addedKeys[self::urlKey(self::plain($f->url()))] = true;
		}
		$failed = array_values(array_filter(array_unique($urls), static fn(string $url) => !isset($addedKeys[self::urlKey($url)])));

		// Fetch what we can now, so the feeds aren't empty until the next refresh
		$start = microtime(true);
		$pending = 0;
		foreach ($added as $f) {
			if (microtime(true) - $start > self::IMPORT_FETCH_SECONDS) {
				$pending++;
				continue;
			}
			try {
				FreshRSS_feed_Controller::actualizeFeedsAndCommit($f->id());
			} catch (Throwable $e) {
				Minz_Log::warning('MCP import: could not fetch ' . $f->url() . ': ' . $e->getMessage());
			}
		}

		$list = [];
		$broken = [];
		foreach ($added as $f) {
			$f = $feedDAO->searchById($f->id()) ?? $f;
			if ($f->inError()) {
				$broken[] = ['id' => (string)$f->id(), 'name' => self::plain($f->name()), 'url' => self::plain($f->url())];
			}
			if (count($list) < self::IMPORT_LIST_MAX) {
				$list[] = $this->feedInfo($f);
			}
		}
		$cats = array_values(array_map(static fn(FreshRSS_Category $c) => self::cat($c), $newCats));
		if ($forcedCreated && $forced !== null) {
			$cats[] = self::cat($forced);
		}
		return array_filter([
			'feeds_added' => count($added),
			'feeds' => $list,
			'more_feeds_not_listed' => count($added) > self::IMPORT_LIST_MAX ? count($added) - self::IMPORT_LIST_MAX : null,
			'categories_created' => $cats,
			'already_subscribed' => $already,
			'failed' => $failed,
			'feeds_with_errors' => $broken,
			'not_fetched_yet' => $pending,
			'note' => implode(' ', array_filter([
				$broken !== [] ? 'The feeds_with_errors were added but could not be fetched (wrong address, or the site is down); '
					. 'remove_feed takes them out.' : '',
				$pending > 0 ? $pending . ' new feeds will get their articles at the next scheduled refresh.' : '',
			])) ?: null,
		], static fn($v) => $v !== null && $v !== []);
	}

	// ── Helpers ────────────────────────────────────────────────────────────────

	/** @param array<string,mixed> $args */
	private function feedById(array $args): FreshRSS_Feed {
		$id = self::str($args, 'feed_id');
		if (!ctype_digit($id)) {
			throw new InvalidArgumentException('feed_id must be a feed id (digits) from list_feeds');
		}
		$feed = FreshRSS_Factory::createFeedDao()->searchById((int)$id);
		if ($feed === null) {
			throw new InvalidArgumentException('No feed with id ' . $id . '. Use list_feeds to see the ids.');
		}
		return $feed;
	}

	/**
	 * The category a feed should go to: by id, by name (any case), or a new one with that name. Empty = the default category.
	 * @return array{0:FreshRSS_Category,1:bool} the category, and whether it was just created
	 */
	private function categoryFor(string $ref): array {
		$catDAO = FreshRSS_Factory::createCategoryDao();
		if ($ref === '') {
			$catDAO->checkDefault();
			$default = $catDAO->getDefault();
			if ($default === null) {
				throw new RuntimeException('FreshRSS has no default category');
			}
			return [$default, false];
		}
		if (ctype_digit($ref)) {
			$cat = $this->categoryById((int)$ref);
			if ($cat === null) {
				throw new InvalidArgumentException('No category with id ' . $ref . '. Use list_feeds to see them, or pass a name to create one.');
			}
			return [$cat, false];
		}
		$cat = $this->categoryNamed($ref);
		return $cat !== null ? [$cat, false] : [$this->newCategory(self::name(['name' => $ref], 'name')), true];
	}

	private function categoryById(int $id): ?FreshRSS_Category {
		return $id > 0 ? FreshRSS_Factory::createCategoryDao()->searchById($id) : null;
	}

	private function categoryNamed(string $name): ?FreshRSS_Category {
		$wanted = mb_strtolower(trim($name));
		foreach (FreshRSS_Factory::createCategoryDao()->listCategories(prePopulateFeeds: false) as $cat) {
			if (mb_strtolower(self::plain($cat->name())) === $wanted) {
				return $cat;
			}
		}
		return null;
	}

	private function newCategory(string $name): FreshRSS_Category {
		$catDAO = FreshRSS_Factory::createCategoryDao();
		$limits = FreshRSS_Context::systemConf()->limits;
		if ($limits['max_categories'] > 0 && $catDAO->count() >= $limits['max_categories']) {
			throw new InvalidArgumentException('This account already has the most categories allowed (' . $limits['max_categories'] . ').');
		}
		$this->refuseTagName($name);
		$id = $catDAO->addCategory(['name' => self::enc($name)]);
		$cat = $id === false ? null : $catDAO->searchById($id);
		if ($cat === null) {
			throw new RuntimeException('FreshRSS could not create the category ' . $name);
		}
		return $cat;
	}

	/** A category added for a feed that then couldn't be added is taken away again */
	private function dropIfCreated(FreshRSS_Category $cat, bool $created): void {
		if ($created && $cat->id() > FreshRSS_CategoryDAO::DEFAULTCATEGORYID) {
			FreshRSS_Factory::createCategoryDao()->deleteCategory($cat->id());
		}
	}

	/** FreshRSS doesn't allow a category and a label (tag) with the same name */
	private function refuseTagName(string $name): void {
		if (FreshRSS_Factory::createTagDao()->searchByName(self::enc($name)) !== null) {
			throw new InvalidArgumentException('There is already a label called "' . $name . '", and categories and labels can\'t share a name.');
		}
	}

	/** @return array<string,mixed> */
	private function feedInfo(FreshRSS_Feed $feed): array {
		$cat = $feed->category() ?? $this->categoryById($feed->categoryId());
		return [
			'id' => (string)$feed->id(),
			'name' => self::plain($feed->name()),
			'url' => self::plain($feed->url()),
			'website' => self::plain($feed->website()),
			'category' => $cat === null ? null : self::cat($cat),
		];
	}

	/** @return array{id:string,name:string} */
	private static function cat(FreshRSS_Category $cat): array {
		return ['id' => (string)$cat->id(), 'name' => self::plain($cat->name())];
	}

	/**
	 * An OPML document without the feeds that are already followed. Parsed locally: nothing is fetched, no external entities.
	 * @param callable(string):bool $isKnown
	 * @return array{0:string,1:list<string>,2:int} the OPML left to import, the feed URLs in it, how many were left out
	 */
	public static function withoutKnownFeeds(string $xml, callable $isKnown): array {
		$dom = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$ok = trim($xml) !== '' && $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		if (!$ok || $dom->documentElement === null) {
			throw new InvalidArgumentException('That is not valid OPML (XML parse error). Pass the file\'s content exactly as it is.');
		}
		$urls = [];
		$drop = [];
		foreach ($dom->getElementsByTagName('outline') as $outline) {
			$url = trim($outline->getAttribute('xmlUrl') ?: $outline->getAttribute('xmlurl'));
			if ($url === '') {
				continue;
			}
			if ($isKnown($url)) {
				$drop[] = $outline;
			} else {
				$urls[] = $url;
			}
		}
		foreach ($drop as $outline) {
			// Keep anything nested in it (a feed outline with children is unusual, but its children are then folder content)
			while ($outline->firstChild !== null) {
				$outline->parentNode?->insertBefore($outline->firstChild, $outline);
			}
			$outline->parentNode?->removeChild($outline);
		}
		return [$drop === [] ? $xml : (string)$dom->saveXML(), $urls, count($drop)];
	}

	/** Loose URL identity, to tell which OPML entries were already followed, added or failed */
	public static function urlKey(string $url): string {
		$url = mb_strtolower(trim($url));
		$url = preg_replace('#^(https?:)?//(www\.)?#', '', $url) ?? $url;
		return rtrim($url, '/');
	}

	/** @param array<string,mixed> $a */
	private static function name(array $a, string $key): string {
		$name = self::str($a, $key);
		$name = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name) ?? '');
		if ($name === '') {
			throw new InvalidArgumentException($key . ' is required');
		}
		if (mb_strlen($name) > 100) {
			throw new InvalidArgumentException($key . ' is too long (100 characters at most)');
		}
		return $name;
	}

	/** Encoded the way FreshRSS stores names and URLs typed in its forms */
	private static function enc(string $s): string {
		return htmlspecialchars($s, ENT_COMPAT, 'UTF-8');
	}

	private static function plain(string $s): string {
		return html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	/** @param array<string,mixed> $a */
	private static function str(array $a, string $key): string {
		$v = $a[$key] ?? null;
		return is_string($v) ? trim($v) : (is_int($v) ? (string)$v : '');
	}
}
