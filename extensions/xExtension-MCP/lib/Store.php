<?php

declare(strict_types=1);

/**
 * OAuth state in one small JSON file, read and written under a file lock.
 * Tokens and codes are kept only as SHA-256 hashes, so a leaked file grants nothing.
 * Pure PHP (no FreshRSS dependency) so it can be tested on its own.
 *
 * @phpstan-type Data array{clients:array<string,array<string,mixed>>,codes:array<string,array<string,mixed>>,
 *   access:array<string,array<string,mixed>>,refresh:array<string,array<string,mixed>>,grants:array<string,array<string,mixed>>}
 */
final class Mcp_Store {

	private const EMPTY = ['clients' => [], 'codes' => [], 'access' => [], 'refresh' => [], 'grants' => []];

	public function __construct(private readonly string $file) {
	}

	/** @return Data */
	public function read(): array {
		if (!is_file($this->file)) {
			return self::EMPTY;
		}
		$fp = fopen($this->file, 'rb');
		if ($fp === false) {
			return self::EMPTY;
		}
		flock($fp, LOCK_SH);
		$raw = stream_get_contents($fp);
		flock($fp, LOCK_UN);
		fclose($fp);
		return self::decode($raw === false ? '' : $raw);
	}

	/**
	 * Read, change and write back the whole state while holding an exclusive lock.
	 * @template T
	 * @param callable(Data&):T $change
	 * @return T
	 */
	public function update(callable $change): mixed {
		$dir = dirname($this->file);
		if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
			throw new RuntimeException('Cannot create ' . $dir);
		}
		$fp = fopen($this->file, 'c+b');
		if ($fp === false) {
			throw new RuntimeException('Cannot open ' . $this->file);
		}
		try {
			flock($fp, LOCK_EX);
			$raw = stream_get_contents($fp);
			$data = self::decode($raw === false ? '' : $raw);
			// Changes made before a throw are still saved (a code is spent even when the exchange fails)
			$thrown = null;
			$result = null;
			try {
				$result = $change($data);
			} catch (Throwable $e) {
				$thrown = $e;
			}
			$json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
			if ($json === false) {
				throw new RuntimeException('Cannot encode OAuth state');
			}
			ftruncate($fp, 0);
			rewind($fp);
			fwrite($fp, $json);
			fflush($fp);
			if ($thrown !== null) {
				throw $thrown;
			}
			return $result;
		} finally {
			flock($fp, LOCK_UN);
			fclose($fp);
			@chmod($this->file, 0660);
		}
	}

	/** @return Data */
	private static function decode(string $raw): array {
		$data = json_decode($raw, true);
		if (!is_array($data)) {
			return self::EMPTY;
		}
		$out = self::EMPTY;
		foreach (array_keys(self::EMPTY) as $key) {
			if (isset($data[$key]) && is_array($data[$key])) {
				$out[$key] = $data[$key];
			}
		}
		/** @var Data $out */
		return $out;
	}
}
