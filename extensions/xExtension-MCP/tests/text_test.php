<?php

declare(strict_types=1);

/**
 * Plain-PHP checks for Mcp_Text. Run inside the container:
 *   docker compose exec freshrss php extensions/xExtension-MCP/tests/text_test.php
 */

require __DIR__ . '/../lib/Text.php';

$failures = 0;

function check(string $name, bool $ok, string $detail = ''): void {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "\n     " . $detail) . "\n";
	if (!$ok) {
		$failures++;
	}
}

$base = 'https://warrenellis.ltd/2026/orbital-operations-17/';
$html = <<<'HTML'
<p>This week I've been listening to <a href="https://bandcamp.com/album/x">the new Boards of Canada</a> and <em>Grouper</em>.
Also a <a href="/about">local page</a> and <a href="notes.html">a relative one</a>.</p>
<h2>Books</h2>
<ul><li>Read <a href="https://example.org/book">Book One</a> by somebody</li><li>Nested<ul><li>inner item</li></ul></li></ul>
<blockquote><p>Quote one.</p><p>Quote two.</p></blockquote>
<img src="x.jpg" alt="A cover"><br>After&nbsp;the   break.
<pre>code
  indented</pre>
<table><tr><th>A</th><th>B</th></tr><tr><td>1</td><td>2</td></tr></table>
<a href="mailto:x@y.z">mail me</a> <a href="#top">top</a> <a href="javascript:alert(1)">js</a>
<script>alert('no')</script><style>p{}</style>
<p><a href="https://bandcamp.com/album/x">same album again</a></p>
<iframe src="https://www.youtube.com/embed/abc"></iframe>
HTML;

$md = Mcp_Text::toText($html, true, $base);
check('links become Markdown links', str_contains($md, '[the new Boards of Canada](https://bandcamp.com/album/x)'));
check('root-relative links resolve against the article', str_contains($md, '[local page](https://warrenellis.ltd/about)'));
check('relative links resolve against the article folder', str_contains($md, '(https://warrenellis.ltd/2026/orbital-operations-17/notes.html)'));
check('headings become Markdown headings', str_contains($md, "### Books"));
check('lists keep their nesting', str_contains($md, "- Nested\n  - inner item"), $md);
check('blockquotes are quoted', str_contains($md, "> Quote one.\n>\n> Quote two."), $md);
check('image alt text is kept', str_contains($md, '[image: A cover]'));
check('nbsp and runs of spaces are squashed', str_contains($md, 'After the break.'));
check('pre keeps its indentation', str_contains($md, "```\ncode\n  indented\n```"));
check('table rows stay on one line each', str_contains($md, "A | B\n1 | 2"), $md);
check('scripts and styles are dropped', !str_contains($md, 'alert') && !str_contains($md, 'p{}'));
check('mailto, anchors and javascript are plain text', str_contains($md, 'mail me top js') && !str_contains($md, 'mailto'));
check('embeds are kept as their URL', str_contains($md, '[iframe: https://www.youtube.com/embed/abc]'));
check('no runs of blank lines', !str_contains($md, "\n\n\n"));

$plain = Mcp_Text::toText($html, false, $base);
check('without links, only the link text remains', str_contains($plain, 'listening to the new Boards of Canada and Grouper')
	&& !str_contains($plain, 'https://bandcamp.com') && !str_contains($plain, '[iframe'));

$links = Mcp_Text::links($html, $base);
$urls = array_column($links, 'url');
check('links are listed once each', count($urls) === count(array_unique($urls)) && count(array_keys($urls, 'https://bandcamp.com/album/x')) === 1);
check('links skip mailto, anchors and javascript', !array_filter($urls, fn($u) => !str_starts_with($u, 'https://')));
check('links resolve relative URLs', in_array('https://warrenellis.ltd/about', $urls, true));
$album = $links[array_search('https://bandcamp.com/album/x', $urls, true)];
check('a link keeps its text', $album['text'] === 'the new Boards of Canada');
check('a link keeps its sentence', str_starts_with($album['context'], "This week I've been listening to the new Boards of Canada and Grouper."));
$book = $links[array_search('https://example.org/book', $urls, true)];
check('a link in a list item gets that item as context', $book['context'] === 'Read Book One by somebody');

$long = '<p>' . str_repeat('Filler sentence about nothing much at all. ', 30) . 'You should watch <a href="https://film.example/x">This Film</a> tonight. '
	. str_repeat('More filler that goes on and on. ', 30) . '</p>';
$ctx = Mcp_Text::links($long)[0]['context'];
check('long paragraphs are cut around the link', mb_strlen($ctx) < 400 && str_contains($ctx, 'You should watch This Film tonight.'), $ctx);

$imgLink = Mcp_Text::links('<a href="https://shop.example/p"><img src="a.jpg" alt="Poster for Alien"></a>');
check('an image link uses the alt text', $imgLink[0]['text'] === 'Poster for Alien');

$text = str_repeat('lorem ipsum ', 50) . 'Grouper is great ' . str_repeat('dolor sit ', 50);
$snip = Mcp_Text::snippet($text, 'intitle:music Grouper', 80);
check('snippet centres on the query word', str_contains($snip, 'Grouper is great') && str_starts_with($snip, '…') && str_ends_with($snip, '…'), $snip);
check('snippet ignores operators like intitle:', !str_contains($snip, 'music'));
check('snippet cuts at a word', (bool)preg_match('/(ipsum|dolor|sit|Grouper|is|great)…$/', $snip), $snip);
check('short text is returned whole', Mcp_Text::snippet('Short  text.') === 'Short text.');
check('snippet without a match starts at the beginning', str_starts_with(Mcp_Text::snippet($text, 'zzz', 50), 'lorem'));

check('host drops www', Mcp_Text::host('https://www.Example.com/x') === 'example.com');
check('hostMatches subdomains only on a dot', Mcp_Text::hostMatches('music.bandcamp.com', 'bandcamp.com')
	&& !Mcp_Text::hostMatches('notbandcamp.com', 'bandcamp.com'));
check('empty html is empty', Mcp_Text::toText('') === '' && Mcp_Text::links('  ') === []);
check('broken html does not throw', is_string(Mcp_Text::toText('<p>open <b>bold <i>both</p></div></span>')));
check('unicode survives', Mcp_Text::toText('<p>Bővebben: Sigur Rós – Ágætis byrjun</p>') === 'Bővebben: Sigur Rós – Ágætis byrjun');

echo $failures === 0 ? "\nAll passed\n" : "\n{$failures} failed\n";
exit($failures === 0 ? 0 : 1);
