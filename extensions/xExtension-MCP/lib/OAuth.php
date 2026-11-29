<?php

declare(strict_types=1);

require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Text.php';

final class Mcp_OAuthError extends Exception {
	public function __construct(public readonly string $error, string $description, public readonly int $status = 400) {
		parent::__construct($description);
	}
}

/**
 * A small OAuth 2.1 authorization server for MCP clients (claude.ai, ChatGPT, MCP Inspector…):
 * dynamic client registration (RFC 7591), authorization code + PKCE S256, rotating refresh tokens,
 * revocation (RFC 7009) and resource indicators (RFC 8707).
 *
 * One "grant" is one person's consent to one client. Its access and refresh tokens are all tied to it,
 * so revoking the grant (from the settings page, or by revoking any of its tokens) disconnects that client.
 * Pure PHP (no FreshRSS dependency) so it can be tested on its own.
 */
final class Mcp_OAuth {

	/** Search and read articles: every connection has it */
	public const SCOPE = 'feeds:read';
	/** Add, move and remove feeds and categories: only when the person ticks the box on the consent page */
	public const SCOPE_MANAGE = 'feeds:manage';
	public const SCOPES = [self::SCOPE, self::SCOPE_MANAGE];
	/** The parameters of an authorization request, carried from the client to the consent form and back */
	public const AUTHORIZE_PARAMS = ['response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'resource', 'scope'];
	public const ACCESS_TTL = 3600;
	public const REFRESH_TTL = 30 * 86400;
	private const CODE_TTL = 600;
	/** Registered clients nobody ever authorized are dropped after this long */
	private const UNUSED_CLIENT_TTL = 86400;
	private const MAX_CLIENTS = 500;
	/** last_used is written at most this often, so busy connectors don't rewrite the file on every call */
	private const TOUCH_EVERY = 600;

	/** @var Closure():int */
	private Closure $now;

	/**
	 * @param string $resource this server's MCP URL; tokens are only good for it
	 * @param list<string> $redirectHosts hosts redirect URIs may point to (subdomains included); ['*'] = any https host.
	 *   http://localhost, 127.0.0.1 and [::1] are always allowed (desktop apps, MCP Inspector).
	 * @param (callable():int)|null $now clock, for tests
	 */
	public function __construct(
		private readonly Mcp_Store $store,
		private readonly string $resource,
		private readonly array $redirectHosts,
		?callable $now = null,
	) {
		$this->now = $now === null ? static fn(): int => time() : Closure::fromCallable($now);
	}

	public static function hash(string $token): string {
		return hash('sha256', $token);
	}

	public static function random(string $prefix = ''): string {
		return $prefix . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
	}

	public static function pkceChallenge(string $verifier): string {
		return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
	}

	// ── Registration ───────────────────────────────────────────────────────────

	/**
	 * RFC 7591 dynamic client registration. Only public clients (PKCE, no secret).
	 * @param array<string,mixed> $meta the client's registration request
	 * @return array<string,mixed> the registration response
	 */
	public function register(array $meta): array {
		$uris = $meta['redirect_uris'] ?? null;
		if (!is_array($uris) || $uris === [] || count($uris) > 10) {
			throw new Mcp_OAuthError('invalid_redirect_uri', 'redirect_uris must list 1 to 10 URIs');
		}
		$clean = [];
		foreach ($uris as $uri) {
			if (!is_string($uri) || !$this->redirectAllowed($uri)) {
				throw new Mcp_OAuthError('invalid_redirect_uri',
					'Redirect URI not allowed: ' . (is_string($uri) ? $uri : '?') . '. Allowed: https on ' . implode(', ', $this->redirectHosts)
					. ', or http://localhost. The FreshRSS admin can change this list in the MCP extension settings.');
			}
			$clean[] = $uri;
		}
		$name = is_string($meta['client_name'] ?? null) ? mb_substr(trim(strip_tags($meta['client_name'])), 0, 100) : '';
		$uri = is_string($meta['client_uri'] ?? null) && preg_match('#^https://#i', $meta['client_uri']) ? $meta['client_uri'] : '';
		$id = self::random('mcp_');
		$now = ($this->now)();
		$this->store->update(function (array &$data) use ($id, $clean, $name, $uri, $now): void {
			$this->prune($data, $now);
			$data['clients'][$id] = ['name' => $name, 'uri' => $uri, 'redirect_uris' => $clean, 'created' => $now];
		});
		return [
			'client_id' => $id,
			'client_id_issued_at' => $now,
			'client_name' => $name,
			'redirect_uris' => $clean,
			'grant_types' => ['authorization_code', 'refresh_token'],
			'response_types' => ['code'],
			'token_endpoint_auth_method' => 'none',
			'scope' => implode(' ', self::SCOPES),
		];
	}

	public function redirectAllowed(string $uri): bool {
		$parts = parse_url($uri);
		if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['fragment'])) {
			return false;
		}
		$scheme = strtolower($parts['scheme']);
		$host = strtolower(trim($parts['host'], '[]'));
		if ($scheme === 'http' || $scheme === 'https') {
			if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
				return true;
			}
		}
		if ($scheme !== 'https') {
			return false;
		}
		foreach ($this->redirectHosts as $allowed) {
			if ($allowed === '*' || Mcp_Text::hostMatches($host, $allowed)) {
				return true;
			}
		}
		return false;
	}

	/** @return array<string,mixed>|null */
	public function client(string $clientId): ?array {
		$client = $this->store->read()['clients'][$clientId] ?? null;
		return is_array($client) ? $client : null;
	}

	// ── Authorization ──────────────────────────────────────────────────────────

	/**
	 * Check an authorization request before showing the consent page.
	 * Errors that must not be sent back to the redirect URI (unknown client, bad redirect) throw with status 400;
	 * the others come back as ['error' => …] so the caller can redirect them.
	 * @param array<string,mixed> $q the query parameters
	 * @return array{client_id:string,client:array<string,mixed>,redirect_uri:string,state:string,code_challenge:string,
	 *   resource:string,scope:string,error?:string,error_description?:string}
	 */
	public function checkAuthorize(array $q): array {
		$clientId = self::str($q, 'client_id');
		$client = $clientId === '' ? null : $this->client($clientId);
		if ($client === null) {
			throw new Mcp_OAuthError('invalid_client', 'Unknown client. Remove the connector and add it again.');
		}
		/** @var list<string> $registered */
		$registered = is_array($client['redirect_uris'] ?? null) ? $client['redirect_uris'] : [];
		$redirect = self::str($q, 'redirect_uri');
		if ($redirect === '' && count($registered) === 1) {
			$redirect = $registered[0];
		}
		if (!in_array($redirect, $registered, true)) {
			throw new Mcp_OAuthError('invalid_request', 'redirect_uri does not match the registered one');
		}
		$req = [
			'client_id' => $clientId,
			'client' => $client,
			'redirect_uri' => $redirect,
			'state' => self::str($q, 'state'),
			'code_challenge' => self::str($q, 'code_challenge'),
			'resource' => self::str($q, 'resource'),
			'scope' => self::SCOPE,
		];
		$error = null;
		if (self::str($q, 'response_type') !== 'code') {
			$error = ['unsupported_response_type', 'Only response_type=code is supported'];
		} elseif ($req['code_challenge'] === '' || self::str($q, 'code_challenge_method') !== 'S256') {
			$error = ['invalid_request', 'PKCE with code_challenge_method=S256 is required'];
		} elseif (!preg_match('/^[A-Za-z0-9_-]{43,128}$/', $req['code_challenge'])) {
			$error = ['invalid_request', 'Malformed code_challenge'];
		} elseif ($req['resource'] !== '' && !$this->isOurResource($req['resource'])) {
			$error = ['invalid_target', 'This server only issues tokens for ' . $this->resource];
		}
		if ($error !== null) {
			$req['error'] = $error[0];
			$req['error_description'] = $error[1];
		}
		return $req;
	}

	/**
	 * The person said yes: a one-time code for the client to exchange.
	 * The scope is what the person agreed to on the consent page, whatever the client asked for.
	 * @param array{client_id:string,redirect_uri:string,code_challenge:string,resource:string,scope:string} $req from checkAuthorize()
	 * @param bool $manage the person also let it manage their subscriptions
	 */
	public function approve(array $req, string $user, bool $manage = false): string {
		$req['scope'] = $manage ? implode(' ', self::SCOPES) : self::SCOPE;
		$code = self::random('mcc_');
		$now = ($this->now)();
		$this->store->update(function (array &$data) use ($req, $user, $code, $now): void {
			$this->prune($data, $now);
			$data['codes'][self::hash($code)] = [
				'client_id' => $req['client_id'],
				'user' => $user,
				'redirect_uri' => $req['redirect_uri'],
				'challenge' => $req['code_challenge'],
				'resource' => $req['resource'] !== '' ? $req['resource'] : $this->resource,
				'scope' => $req['scope'],
				'expires' => $now + self::CODE_TTL,
			];
		});
		return $code;
	}

	/** Where to send the browser back to, with these parameters added */
	public static function redirectWith(string $redirectUri, array $params): string {
		$params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
		return $redirectUri . (str_contains($redirectUri, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
	}

	// ── Token endpoint ─────────────────────────────────────────────────────────

	/**
	 * @param array<string,mixed> $p the POSTed form
	 * @return array<string,mixed> the token response
	 */
	public function token(array $p): array {
		return match (self::str($p, 'grant_type')) {
			'authorization_code' => $this->exchangeCode($p),
			'refresh_token' => $this->refresh($p),
			default => throw new Mcp_OAuthError('unsupported_grant_type', 'Use authorization_code or refresh_token'),
		};
	}

	/** @param array<string,mixed> $p */
	private function exchangeCode(array $p): array {
		$code = self::str($p, 'code');
		$verifier = self::str($p, 'code_verifier');
		$clientId = self::str($p, 'client_id');
		$redirect = self::str($p, 'redirect_uri');
		$resource = self::str($p, 'resource');
		$now = ($this->now)();
		return $this->store->update(function (array &$data) use ($code, $verifier, $clientId, $redirect, $resource, $now): array {
			$this->prune($data, $now);
			$key = self::hash($code);
			$c = $data['codes'][$key] ?? null;
			unset($data['codes'][$key]);  // one try per code, right or wrong
			if (!is_array($c) || $c['expires'] < $now) {
				throw new Mcp_OAuthError('invalid_grant', 'Unknown or expired authorization code');
			}
			if ($clientId !== '' && $clientId !== $c['client_id']) {
				throw new Mcp_OAuthError('invalid_grant', 'The code was issued to another client');
			}
			if ($redirect !== '' && $redirect !== $c['redirect_uri']) {
				throw new Mcp_OAuthError('invalid_grant', 'redirect_uri does not match');
			}
			if ($verifier === '' || !hash_equals((string)$c['challenge'], self::pkceChallenge($verifier))) {
				throw new Mcp_OAuthError('invalid_grant', 'PKCE verification failed');
			}
			if ($resource !== '' && !$this->isOurResource($resource)) {
				throw new Mcp_OAuthError('invalid_target', 'This server only issues tokens for ' . $this->resource);
			}
			$grant = self::random('g_');
			$data['grants'][$grant] = [
				'client_id' => $c['client_id'],
				'user' => $c['user'],
				'resource' => $c['resource'],
				'scope' => $c['scope'],
				'created' => $now,
				'last_used' => $now,
			];
			return $this->issue($data, $grant, $now);
		});
	}

	/** @param array<string,mixed> $p */
	private function refresh(array $p): array {
		$token = self::str($p, 'refresh_token');
		$clientId = self::str($p, 'client_id');
		$now = ($this->now)();
		return $this->store->update(function (array &$data) use ($token, $clientId, $now): array {
			$this->prune($data, $now);
			$key = self::hash($token);
			$r = $data['refresh'][$key] ?? null;
			if (!is_array($r) || $r['expires'] < $now || !isset($data['grants'][$r['grant']])) {
				throw new Mcp_OAuthError('invalid_grant', 'Unknown or expired refresh token. Reconnect the connector.');
			}
			$grant = (string)$r['grant'];
			if ($clientId !== '' && $clientId !== $data['grants'][$grant]['client_id']) {
				throw new Mcp_OAuthError('invalid_grant', 'The refresh token was issued to another client');
			}
			// Rotate: the old refresh token is spent
			unset($data['refresh'][$key]);
			$data['grants'][$grant]['last_used'] = $now;
			return $this->issue($data, $grant, $now);
		});
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private function issue(array &$data, string $grant, int $now): array {
		$access = self::random('mca_');
		$refresh = self::random('mcr_');
		$data['access'][self::hash($access)] = ['grant' => $grant, 'expires' => $now + self::ACCESS_TTL];
		$data['refresh'][self::hash($refresh)] = ['grant' => $grant, 'expires' => $now + self::REFRESH_TTL];
		return [
			'access_token' => $access,
			'token_type' => 'Bearer',
			'expires_in' => self::ACCESS_TTL,
			'refresh_token' => $refresh,
			'scope' => (string)($data['grants'][$grant]['scope'] ?? self::SCOPE),
		];
	}

	// ── Resource server ────────────────────────────────────────────────────────

	/**
	 * Who this access token belongs to, or null if it isn't valid (here).
	 * @return array{user:string,client_id:string,grant:string,scopes:list<string>}|null
	 */
	public function verify(string $token): ?array {
		if ($token === '') {
			return null;
		}
		$now = ($this->now)();
		$data = $this->store->read();
		$a = $data['access'][self::hash($token)] ?? null;
		if (!is_array($a) || $a['expires'] < $now) {
			return null;
		}
		$grantId = (string)$a['grant'];
		$g = $data['grants'][$grantId] ?? null;
		if (!is_array($g) || !$this->isOurResource((string)($g['resource'] ?? $this->resource))) {
			return null;
		}
		if ($now - (int)($g['last_used'] ?? 0) >= self::TOUCH_EVERY) {
			$this->store->update(function (array &$data) use ($grantId, $now): void {
				if (isset($data['grants'][$grantId])) {
					$data['grants'][$grantId]['last_used'] = $now;
				}
			});
		}
		return ['user' => (string)$g['user'], 'client_id' => (string)$g['client_id'], 'grant' => $grantId,
			'scopes' => self::scopes($g)];
	}

	// ── Revocation & listing ───────────────────────────────────────────────────

	/** RFC 7009: revoking either token disconnects the whole grant. Unknown tokens are not an error. */
	public function revokeToken(string $token): void {
		$key = self::hash($token);
		$this->store->update(function (array &$data) use ($key): void {
			$grant = $data['access'][$key]['grant'] ?? $data['refresh'][$key]['grant'] ?? null;
			if (is_string($grant)) {
				self::dropGrant($data, $grant);
			}
		});
	}

	/** @param string|null $user only if the grant belongs to this user (null = anyone's, for admins) */
	public function revokeGrant(string $grant, ?string $user = null): bool {
		return $this->store->update(function (array &$data) use ($grant, $user): bool {
			$g = $data['grants'][$grant] ?? null;
			if (!is_array($g) || ($user !== null && $g['user'] !== $user)) {
				return false;
			}
			self::dropGrant($data, $grant);
			return true;
		});
	}

	/**
	 * The connected clients, newest use first.
	 * @return list<array{id:string,user:string,client:string,client_uri:string,redirect_host:string,created:int,last_used:int,scopes:list<string>}>
	 */
	public function grants(?string $user = null): array {
		$data = $this->store->read();
		$now = ($this->now)();
		$list = [];
		foreach ($data['grants'] as $id => $g) {
			if ($user !== null && $g['user'] !== $user) {
				continue;
			}
			$alive = false;
			foreach ($data['refresh'] as $r) {
				if ($r['grant'] === $id && $r['expires'] >= $now) {
					$alive = true;
					break;
				}
			}
			if (!$alive) {
				continue;
			}
			$client = $data['clients'][$g['client_id']] ?? [];
			$uris = is_array($client['redirect_uris'] ?? null) ? $client['redirect_uris'] : [];
			$list[] = [
				'id' => (string)$id,
				'user' => (string)$g['user'],
				'client' => (string)($client['name'] ?? '') ?: '(unnamed client)',
				'client_uri' => (string)($client['uri'] ?? ''),
				'redirect_host' => is_string($uris[0] ?? null) ? Mcp_Text::host($uris[0]) : '',
				'created' => (int)$g['created'],
				'last_used' => (int)$g['last_used'],
				'scopes' => self::scopes($g),
			];
		}
		usort($list, static fn(array $a, array $b) => $b['last_used'] <=> $a['last_used']);
		return $list;
	}

	// ── Internals ──────────────────────────────────────────────────────────────

	/**
	 * The scopes of a grant (grants from before feeds:manage existed have just feeds:read)
	 * @param array<string,mixed> $grant
	 * @return list<string>
	 */
	private static function scopes(array $grant): array {
		$scopes = preg_split('/\s+/', trim(is_string($grant['scope'] ?? null) ? $grant['scope'] : self::SCOPE)) ?: [];
		return array_values(array_intersect(self::SCOPES, $scopes));
	}

	private function isOurResource(string $resource): bool {
		return rtrim($resource, '/') === rtrim($this->resource, '/');
	}

	/** @param array<string,mixed> $data */
	private static function dropGrant(array &$data, string $grant): void {
		unset($data['grants'][$grant]);
		foreach (['access', 'refresh'] as $kind) {
			foreach ($data[$kind] as $k => $t) {
				if ($t['grant'] === $grant) {
					unset($data[$kind][$k]);
				}
			}
		}
	}

	/** Forget expired codes and tokens, grants with nothing left, and clients nobody authorized */
	private function prune(array &$data, int $now): void {
		foreach (['codes', 'access', 'refresh'] as $kind) {
			foreach ($data[$kind] as $k => $t) {
				if (!is_array($t) || ($t['expires'] ?? 0) < $now) {
					unset($data[$kind][$k]);
				}
			}
		}
		$live = [];
		foreach (['access', 'refresh'] as $kind) {
			foreach ($data[$kind] as $t) {
				$live[$t['grant']] = true;
			}
		}
		$usedClients = [];
		foreach ($data['grants'] as $id => $g) {
			if (!isset($live[$id])) {
				unset($data['grants'][$id]);
			} else {
				$usedClients[$g['client_id']] = true;
			}
		}
		foreach ($data['codes'] as $c) {
			$usedClients[$c['client_id']] = true;
		}
		$unused = [];
		foreach ($data['clients'] as $id => $c) {
			if (!isset($usedClients[$id])) {
				if ($now - (int)($c['created'] ?? 0) > self::UNUSED_CLIENT_TTL) {
					unset($data['clients'][$id]);
				} else {
					$unused[$id] = (int)($c['created'] ?? 0);
				}
			}
		}
		// Cap open registration: drop the oldest never-authorized clients first
		$excess = count($data['clients']) - self::MAX_CLIENTS + 1;
		if ($excess > 0) {
			asort($unused);
			foreach (array_slice(array_keys($unused), 0, $excess) as $id) {
				unset($data['clients'][$id]);
			}
		}
	}

	/** @param array<string,mixed> $a */
	private static function str(array $a, string $key): string {
		return is_string($a[$key] ?? null) ? trim($a[$key]) : '';
	}
}
