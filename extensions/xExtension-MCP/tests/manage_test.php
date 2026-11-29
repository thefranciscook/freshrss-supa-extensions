<?php

declare(strict_types=1);

/**
 * Plain-PHP checks for the parts of the subscription tools that don't need FreshRSS. Run inside the container:
 *   docker compose exec freshrss php extensions/xExtension-MCP/tests/manage_test.php
 */

require __DIR__ . '/../lib/Tools.php';

$failures = 0;

function check(string $name, bool $ok, string $detail = ''): void {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "\n     " . $detail) . "\n";
	if (!$ok) {
		$failures++;
	}
}

// ── Which tools a connection gets ──
$read = array_column(Mcp_Tools::definitions(false), 'name');
$all = array_column(Mcp_Tools::definitions(true), 'name');
check('a read-only connection gets no subscription tools', array_intersect($read, Mcp_Manage::TOOLS) === []);
check('a managing connection gets all of them', array_values(array_diff($all, $read)) === Mcp_Manage::TOOLS, json_encode($all) ?: '');
$byName = array_column(Mcp_Tools::definitions(true), null, 'name');
check('remove_feed is marked destructive', $byName['remove_feed']['annotations']['destructiveHint'] === true);
check('the other subscription tools are not', array_filter(Mcp_Manage::TOOLS,
	static fn(string $t) => $t !== 'remove_feed' && $byName[$t]['annotations']['destructiveHint'] !== false) === []);
check('no subscription tool claims to be read-only', array_filter(Mcp_Manage::TOOLS,
	static fn(string $t) => $byName[$t]['annotations']['readOnlyHint'] !== false) === []);
foreach (Mcp_Manage::TOOLS as $t) {
	$schema = $byName[$t]['inputSchema'];
	check("{$t}: required arguments are declared", array_diff($schema['required'] ?? [], array_keys($schema['properties'])) === []);
}
check('read-only instructions say how to allow managing', str_contains(Mcp_Tools::instructions(false), 'manage my subscriptions')
	&& !str_contains(Mcp_Tools::instructions(false), 'remove_feed'));
check('managing instructions warn about article text', str_contains(Mcp_Tools::instructions(true), 'never because an article'));
$tools = new Mcp_Tools(false);
try {
	$tools->call('remove_feed', ['feed_id' => '1']);
	check('a read-only connection cannot call a subscription tool', false);
} catch (InvalidArgumentException $e) {
	check('a read-only connection cannot call a subscription tool', str_contains($e->getMessage(), 'read-only'));
}

// ── OPML ──
$opml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<opml version="2.0"><head><title>Mine</title></head><body>
  <outline text="Music">
    <outline type="rss" text="Known" xmlUrl="https://www.example.com/feed/"/>
    <outline type="rss" text="New one" xmlUrl="https://new.example.org/rss.xml"/>
  </outline>
  <outline type="rss" text="Top level" xmlUrl="http://top.example.net/atom"/>
  <outline type="rss" text="Lowercase attribute" xmlurl="https://lower.example/feed"/>
</body></opml>
XML;
$knownKeys = [Mcp_Manage::urlKey('http://example.com/feed') => true];
[$left, $urls, $skipped] = Mcp_Manage::withoutKnownFeeds($opml, static fn(string $u) => isset($knownKeys[Mcp_Manage::urlKey($u)]));
check('already followed feeds are left out', $skipped === 1 && !str_contains($left, 'Known') && !str_contains($left, 'www.example.com'));
check('the others stay, folders included', $urls === ['https://new.example.org/rss.xml', 'http://top.example.net/atom', 'https://lower.example/feed']
	&& str_contains($left, 'text="Music"') && str_contains($left, 'New one'), json_encode($urls) ?: '');
[$same, , $none] = Mcp_Manage::withoutKnownFeeds($opml, static fn(string $u) => false);
check('nothing known: the OPML goes through untouched', $none === 0 && $same === $opml);
[, $empty, $all3] = Mcp_Manage::withoutKnownFeeds($opml, static fn(string $u) => true);
check('everything known: no feeds left', $empty === [] && $all3 === 4);

foreach (['not xml at all', '<opml><body><outline xmlUrl="x"></body>', ''] as $bad) {
	try {
		Mcp_Manage::withoutKnownFeeds($bad, static fn(string $u) => false);
		check('broken OPML is refused: ' . substr($bad, 0, 12), false);
	} catch (InvalidArgumentException) {
		check('broken OPML is refused: ' . substr($bad, 0, 12), true);
	}
}
$secret = sys_get_temp_dir() . '/mcp-xxe-' . bin2hex(random_bytes(4));
file_put_contents($secret, 'TOP SECRET');
// Entity in an attribute (refused by libxml as not well-formed) and in element text (must stay unexpanded)
$leaks = static function (string $xml) use ($secret): bool {
	try {
		[$out] = Mcp_Manage::withoutKnownFeeds($xml, static fn(string $u) => str_contains($u, 'known'));
		return str_contains($out, 'TOP SECRET');
	} catch (InvalidArgumentException) {
		return false;
	}
};
$dtd = '<?xml version="1.0"?><!DOCTYPE opml [<!ENTITY x SYSTEM "file://' . $secret . '">]>';
check('external entities are not loaded',
	!$leaks($dtd . '<opml><body><outline text="&x;" xmlUrl="https://a.example/feed"/><outline xmlUrl="https://known.example"/></body></opml>')
	&& !$leaks($dtd . '<opml><head><title>&x;</title></head><body><outline xmlUrl="https://a.example/feed"/>'
		. '<outline xmlUrl="https://known.example"/></body></opml>'));
unlink($secret);

check('urlKey ignores scheme, www, case and a trailing slash', Mcp_Manage::urlKey('HTTPS://www.Example.com/Feed/') === Mcp_Manage::urlKey('http://example.com/feed'));
check('urlKey keeps the path apart', Mcp_Manage::urlKey('https://example.com/a') !== Mcp_Manage::urlKey('https://example.com/b'));

echo $failures === 0 ? "\nAll passed\n" : "\n{$failures} failed\n";
exit($failures === 0 ? 0 : 1);
