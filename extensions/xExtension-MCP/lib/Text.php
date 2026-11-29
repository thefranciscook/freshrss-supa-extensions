<?php

declare(strict_types=1);

/**
 * Article HTML as something a language model can read: light Markdown (headings, lists, quotes, links),
 * the outbound links with the sentence around each, and short snippets.
 * Pure PHP + DOM (no FreshRSS dependency) so it can be tested on its own.
 */
final class Mcp_Text {

	private const SKIP = ['script', 'style', 'noscript', 'template', 'svg', 'math', 'form', 'button', 'object', 'embed', 'head'];
	private const BLOCKS = ['p', 'div', 'section', 'article', 'header', 'footer', 'main', 'aside', 'nav', 'figure', 'figcaption',
		'li', 'ul', 'ol', 'dl', 'dd', 'dt', 'blockquote', 'pre', 'table', 'tr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'br',
		'details', 'summary', 'address', 'center'];
	/** Elements whose text is "the sentence around a link" */
	private const CONTEXT = ['p', 'li', 'dd', 'dt', 'blockquote', 'td', 'th', 'figcaption', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre', 'summary'];
	private const CONTEXT_CHARS = 320;

	/** @var list<string> */
	private array $out = [];
	private string $line = '';
	private bool $withLinks = true;
	private string $base = '';

	/**
	 * @param bool $withLinks false drops URLs and keeps only the link text (cheaper for bulk reading)
	 * @param string $base the article's own URL, to resolve relative links
	 */
	public static function toText(string $html, bool $withLinks = true, string $base = ''): string {
		$root = self::root($html);
		if ($root === null) {
			return '';
		}
		$t = new self();
		$t->withLinks = $withLinks;
		$t->base = $base;
		$t->walk($root, '');
		$t->endLine();
		$text = implode("\n", $t->out);
		$text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
		return trim($text);
	}

	/**
	 * Every outbound http(s) link in the article, once each, with its text and the sentence/paragraph it sits in.
	 * @return list<array{url:string,text:string,context:string}>
	 */
	public static function links(string $html, string $base = ''): array {
		$root = self::root($html);
		if ($root === null) {
			return [];
		}
		$links = [];
		$seen = [];
		foreach ($root->getElementsByTagName('a') as $a) {
			$url = self::resolve(trim($a->getAttribute('href')), $base);
			if ($url === null || isset($seen[$url])) {
				continue;
			}
			$seen[$url] = true;
			$text = self::squash($a->textContent);
			if ($text === '') {
				$img = $a->getElementsByTagName('img')->item(0);
				$text = $img instanceof DOMElement ? self::squash($img->getAttribute('alt')) : '';
			}
			$links[] = ['url' => $url, 'text' => $text, 'context' => self::contextOf($a, $text)];
		}
		return $links;
	}

	/** The first $chars characters of plain text, cut at a word, or the part around the first match of $query */
	public static function snippet(string $text, string $query = '', int $chars = 240): string {
		$text = self::squash($text);
		if (mb_strlen($text) <= $chars) {
			return $text;
		}
		$start = 0;
		foreach (self::queryWords($query) as $word) {
			$pos = mb_stripos($text, $word);
			if ($pos !== false) {
				$start = max(0, $pos - intdiv($chars, 3));
				break;
			}
		}
		$cut = mb_substr($text, $start, $chars);
		$more = $start + $chars < mb_strlen($text);
		if ($more) {
			$cut = preg_replace('/\s+\S*$/u', '', $cut) ?? $cut;
		}
		if ($start > 0) {
			$cut = '…' . (preg_replace('/^\S*\s/u', '', $cut, 1) ?? $cut);
		}
		return $cut . ($more ? '…' : '');
	}

	/** At most $chars characters, ending at a word boundary */
	public static function cutAtWord(string $text, int $chars): string {
		if (mb_strlen($text) <= $chars) {
			return $text;
		}
		$cut = mb_substr($text, 0, $chars);
		$space = mb_strrpos($cut, ' ');
		return rtrim($space !== false && $space > $chars * 0.6 ? mb_substr($cut, 0, $space) : $cut, " ,;:.-–—") ;
	}

	public static function host(string $url): string {
		$host = parse_url($url, PHP_URL_HOST);
		return is_string($host) ? strtolower(preg_replace('/^www\./i', '', $host) ?? $host) : '';
	}

	/** Whether $host is $domain or one of its subdomains */
	public static function hostMatches(string $host, string $domain): bool {
		$domain = strtolower(trim(preg_replace('/^www\./i', '', trim($domain)) ?? '', '.'));
		return $domain !== '' && ($host === $domain || str_ends_with($host, '.' . $domain));
	}

	/** @return list<string> plain words of a search query, without FreshRSS operators */
	private static function queryWords(string $query): array {
		$query = preg_replace('/\b[a-z_]+:("[^"]*"|\S+)/i', ' ', $query) ?? '';
		preg_match_all('/"([^"]+)"|([^\s"()!-][^\s"()]*)/u', $query, $m, PREG_SET_ORDER);
		$words = [];
		foreach ($m as $match) {
			$w = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
			if (mb_strlen($w) >= 2 && !in_array(strtoupper($w), ['OR', 'AND', 'NOT'], true)) {
				$words[] = $w;
			}
		}
		return $words;
	}

	private static function root(string $html): ?DOMElement {
		if (trim($html) === '') {
			return null;
		}
		$doc = new DOMDocument();
		$doc->loadHTML('<?xml encoding="UTF-8"><div id="mcp-root">' . $html . '</div>',
			LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET | LIBXML_COMPACT);
		return $doc->getElementById('mcp-root');
	}

	private static function squash(string $text): string {
		return trim(preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $text)) ?? '');
	}

	/** Absolute http(s) URL, or null for anchors, mailto:, javascript: and the like */
	public static function resolve(string $href, string $base): ?string {
		if ($href === '' || $href[0] === '#') {
			return null;
		}
		if (str_starts_with($href, '//')) {
			$href = 'https:' . $href;
		} elseif (!preg_match('/^[a-z][a-z0-9+.-]*:/i', $href)) {
			$b = parse_url($base);
			if (!is_array($b) || !isset($b['scheme'], $b['host'])) {
				return null;
			}
			$origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
			if ($href[0] === '/') {
				$href = $origin . $href;
			} else {
				$dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/') ?? '/';
				$href = $origin . ($dir === '' ? '/' : $dir) . $href;
			}
		}
		if (!preg_match('#^https?://[^/\s]+#i', $href)) {
			return null;
		}
		return $href;
	}

	private static function contextOf(DOMElement $a, string $linkText): string {
		$node = $a->parentNode;
		while ($node instanceof DOMElement && !in_array(strtolower($node->nodeName), self::CONTEXT, true) && $node->getAttribute('id') !== 'mcp-root') {
			$node = $node->parentNode;
		}
		$text = $node instanceof DOMElement ? self::squash($node->textContent) : $linkText;
		if (mb_strlen($text) <= self::CONTEXT_CHARS) {
			return $text;
		}
		// A long paragraph: keep the sentences around the link
		$pos = $linkText === '' ? false : mb_strpos($text, $linkText);
		if ($pos === false) {
			return self::cutAtWord($text, self::CONTEXT_CHARS) . '…';
		}
		$start = max(0, $pos - intdiv(self::CONTEXT_CHARS, 2));
		$before = mb_substr($text, 0, $start);
		$sentenceStart = max(mb_strrpos($before, '. ') ?: 0, mb_strrpos($before, "\n") ?: 0);
		if ($sentenceStart > 0 && $start - $sentenceStart < 120) {
			$start = $sentenceStart + 2;
		}
		$cut = self::cutAtWord(mb_substr($text, $start), self::CONTEXT_CHARS);
		return ($start > 0 ? '…' : '') . $cut . ($start + mb_strlen($cut) < mb_strlen($text) ? '…' : '');
	}

	private function walk(DOMNode $node, string $listPrefix): void {
		foreach ($node->childNodes as $child) {
			if ($child instanceof DOMText) {
				$this->line .= preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', $child->data)) ?? '';
				continue;
			}
			if (!($child instanceof DOMElement)) {
				continue;
			}
			$tag = strtolower($child->nodeName);
			if (in_array($tag, self::SKIP, true)) {
				continue;
			}
			switch ($tag) {
				case 'br':
					$this->endLine();
					continue 2;
				case 'hr':
					$this->endBlock();
					$this->out[] = '---';
					$this->out[] = '';
					continue 2;
				case 'img':
					$alt = self::squash($child->getAttribute('alt'));
					if ($alt !== '') {
						$this->line .= ' [image: ' . $alt . '] ';
					}
					continue 2;
				case 'iframe':
				case 'video':
				case 'audio':
					$src = self::resolve(trim($child->getAttribute('src')), $this->base);
					if ($this->withLinks && $src !== null) {
						$this->endBlock();
						$this->out[] = '[' . $tag . ': ' . $src . ']';
						$this->out[] = '';
					}
					continue 2;
				case 'a':
					$before = $this->line;
					$this->line = '';
					$this->walk($child, $listPrefix);
					$inner = $this->line;
					$text = trim($inner);
					$url = self::resolve(trim($child->getAttribute('href')), $this->base);
					if ($this->withLinks && $url !== null) {
						$text = $text === '' || $text === $url ? $url : '[' . $text . '](' . $url . ')';
					}
					$lead = str_starts_with($inner, ' ') ? ' ' : '';
					$trail = str_ends_with($inner, ' ') ? ' ' : '';
					$this->line = $before . $lead . $text . $trail;
					continue 2;
				case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
					$this->endBlock();
					$this->walk($child, $listPrefix);
					$text = trim($this->line);
					$this->line = '';
					if ($text !== '') {
						$this->out[] = str_repeat('#', min(6, (int)$tag[1] + 1)) . ' ' . $text;
						$this->out[] = '';
					}
					continue 2;
				case 'li':
					$this->endLine();
					$this->line = $listPrefix . '- ';
					$this->walk($child, $listPrefix . '  ');
					$this->endLine();
					continue 2;
				case 'ul':
				case 'ol':
					$this->endLine();
					$this->walk($child, $listPrefix);
					if ($listPrefix === '') {
						$this->endBlock();
					}
					continue 2;
				case 'blockquote':
					$this->endBlock();
					$start = count($this->out);
					$this->walk($child, $listPrefix);
					$this->endLine();
					for ($i = $start; $i < count($this->out); $i++) {
						$this->out[$i] = $this->out[$i] === '' ? '>' : '> ' . $this->out[$i];
					}
					while (count($this->out) > $start && end($this->out) === '>') {
						array_pop($this->out);
					}
					$this->out[] = '';
					continue 2;
				case 'pre':
					$this->endBlock();
					$code = rtrim($child->textContent);
					if ($code !== '') {
						$this->out[] = '```';
						foreach (explode("\n", $code) as $l) {
							$this->out[] = $l;
						}
						$this->out[] = '```';
						$this->out[] = '';
					}
					continue 2;
				case 'tr':
					$this->endLine();
					$this->walk($child, $listPrefix);
					$this->endLine();
					continue 2;
				case 'td':
				case 'th':
					$this->walk($child, $listPrefix);
					$this->line .= ' | ';
					continue 2;
			}
			$isBlock = in_array($tag, self::BLOCKS, true);
			if ($isBlock) {
				$this->endBlock();
			}
			$this->walk($child, $listPrefix);
			if ($isBlock) {
				$this->endBlock();
			}
		}
	}

	private function endLine(): void {
		// Keep a list item's indentation, squash every other run of spaces
		$indent = preg_match('/^( *- )/', $this->line, $m) ? $m[1] : '';
		$body = trim(preg_replace('/ {2,}/', ' ', substr($this->line, strlen($indent))) ?? '');
		$body = rtrim($body, ' |');
		if ($body !== '') {
			$this->out[] = $indent . $body;
		}
		$this->line = '';
	}

	private function endBlock(): void {
		$this->endLine();
		if ($this->out !== [] && end($this->out) !== '') {
			$this->out[] = '';
		}
	}
}
