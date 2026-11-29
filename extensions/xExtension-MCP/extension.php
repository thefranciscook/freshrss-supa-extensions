<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/Text.php';
require_once __DIR__ . '/lib/Store.php';
require_once __DIR__ . '/lib/OAuth.php';
require_once __DIR__ . '/lib/Server.php';

/**
 * Your feeds as an MCP server, so claude.ai, ChatGPT and other MCP clients can search and read them.
 *
 * Everything public lives under /api/misc.php/MCP/ (FreshRSS's entry point for extension APIs, no session):
 *   mcp                                       the MCP endpoint (Streamable HTTP, JSON replies), needs a Bearer token
 *   register | token | revoke                 OAuth: dynamic client registration, token exchange/refresh, revocation
 *   .well-known/oauth-protected-resource      where to get a token (RFC 9728)
 *   .well-known/oauth-authorization-server    the OAuth server's endpoints (RFC 8414); also as openid-configuration
 * The consent page is a normal FreshRSS page (?c=Mcp&a=authorize) so it uses your FreshRSS login.
 *
 * The tools search and read articles. If the person also ticked "manage my subscriptions" when connecting (scope feeds:manage),
 * they can add, move and remove feeds and categories and import OPML too. Nothing else is ever changed (no read/starred state).
 */
final class MCPExtension extends Minz_Extension {

	public const VERSION = '0.2.0';
	public const DEFAULT_REDIRECT_HOSTS = ['claude.ai', 'claude.com', 'chatgpt.com', 'openai.com'];
	private const PENDING = 'mcp_pending_authorize';

	#[\Override]
	public function init(): void {
		parent::init();
		$this->registerTranslates();
		$this->registerController('Mcp');
		$this->registerViews();
		$this->registerHook(Minz_HookType::ApiMisc, [$this, 'api']);
		$this->registerHook(Minz_HookType::FreshrssInit, [$this, 'resumeAfterLogin']);
	}

	// ── URLs ───────────────────────────────────────────────────────────────────

	/** FreshRSS's public address, e.g. https://rss.example.com (from base_url, or guessed from the request) */
	public static function baseUrl(): string {
		$base = rtrim(Minz_Request::getBaseUrl(), '/');
		if (strlen($base) >= strlen('http://a.bc')) {
			return $base;
		}
		$host = is_string($_SERVER['HTTP_HOST'] ?? null) ? $_SERVER['HTTP_HOST'] : 'localhost';
		$script = is_string($_SERVER['SCRIPT_NAME'] ?? null) ? $_SERVER['SCRIPT_NAME'] : '';
		// Both /api/misc.php and /i/index.php sit one folder below FreshRSS's public root
		$prefix = preg_replace('#/(api|i)/[^/]*$#', '', $script) ?? '';
		return (Minz_Request::isHttps() ? 'https' : 'http') . '://' . $host . rtrim($prefix, '/');
	}

	public static function issuer(): string {
		return self::baseUrl() . '/api/misc.php/MCP';
	}

	public static function resource(): string {
		return self::issuer() . '/mcp';
	}

	/** The consent page itself, a normal FreshRSS page (the advertised authorization endpoint redirects here) */
	public static function consentUrl(): string {
		return self::baseUrl() . '/i/?c=Mcp&a=authorize';
	}

	// ── Settings ───────────────────────────────────────────────────────────────

	/** @return list<string> */
	public function redirectHosts(): array {
		$hosts = $this->getSystemConfigurationValue('redirect_hosts');
		if (!is_array($hosts)) {
			return self::DEFAULT_REDIRECT_HOSTS;
		}
		return array_values(array_filter($hosts, 'is_string'));
	}

	public function oauth(): Mcp_OAuth {
		$dir = (defined('EXTENSIONS_DATA') ? EXTENSIONS_DATA : DATA_PATH . '/extensions-data') . '/MCP';
		return new Mcp_OAuth(new Mcp_Store($dir . '/oauth.json'), self::resource(), $this->redirectHosts());
	}

	#[\Override]
	public function handleConfigureAction(): void {
		$this->registerTranslates();
		if (!Minz_Request::isPost()) {
			return;
		}
		$revoke = Minz_Request::paramString('revoke', plaintext: true);
		if ($revoke !== '') {
			$this->oauth()->revokeGrant($revoke);
			return;
		}
		$hosts = [];
		foreach (preg_split('/[\s,]+/', Minz_Request::paramString('redirect_hosts', plaintext: true)) ?: [] as $h) {
			$h = strtolower(trim($h));
			$h = preg_replace('#^https?://#', '', $h) ?? $h;
			$h = trim(explode('/', $h)[0], '. ');
			if ($h === '*' || preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $h)) {
				$hosts[] = $h;
			}
		}
		$this->setSystemConfigurationValue('redirect_hosts', array_values(array_unique($hosts)));
	}

	// ── Login detour ───────────────────────────────────────────────────────────

	/** The consent page sent someone to log in first: once they are in, take them back to it */
	public static function rememberForLogin(string $query): void {
		Minz_Session::_param(self::PENDING, time() . '|' . $query);
	}

	public function resumeAfterLogin(): void {
		if (!FreshRSS_Auth::hasAccess()) {
			return;
		}
		$pending = Minz_Session::paramString(self::PENDING);
		if ($pending === '' || Minz_Request::controllerName() === 'Mcp' || Minz_Request::isPost()) {
			return;
		}
		Minz_Session::_param(self::PENDING);
		[$time, $query] = explode('|', $pending, 2) + [1 => ''];
		if (time() - (int)$time > 900) {
			return;  // a login long after an abandoned connection attempt: just go to the feeds
		}
		header('Location: ' . self::consentUrl() . '&' . $query, true, 303);
		exit();
	}

	// ── Public API (/api/misc.php/MCP/…) ───────────────────────────────────────

	public function api(): void {
		header('Access-Control-Allow-Origin: *');
		header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
		header('Access-Control-Allow-Headers: Authorization, Content-Type, Mcp-Protocol-Version, Mcp-Session-Id, Last-Event-ID');
		header('Access-Control-Expose-Headers: WWW-Authenticate, Mcp-Session-Id');
		header('Cache-Control: no-store');
		header('X-Content-Type-Options: nosniff');
		$method = is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : 'GET';
		if ($method === 'OPTIONS') {
			http_response_code(204);
			exit();
		}
		$path = self::subPath();
		try {
			match (true) {
				$path === 'mcp' => $this->mcp($method),
				$path === '.well-known/oauth-protected-resource' || $path === 'mcp/.well-known/oauth-protected-resource'
					=> self::json($this->protectedResourceMetadata()),
				$path === '.well-known/oauth-authorization-server' || $path === '.well-known/openid-configuration'
					=> self::json($this->authorizationServerMetadata()),
				$path === 'authorize' => $this->authorize(),
				$path === 'register' => $this->register($method),
				$path === 'token' => $this->token($method),
				$path === 'revoke' => $this->revoke($method),
				$path === '' => self::json(['name' => 'FreshRSS MCP', 'mcp' => self::resource(), 'docs' => 'Add ' . self::resource()
					. ' (ending in /mcp) as a custom connector in claude.ai or ChatGPT.'], $method === 'GET' ? 200 : 404),
				default => self::json(['error' => 'not_found'], 404),
			};
		} catch (Mcp_OAuthError $e) {
			self::json(['error' => $e->error, 'error_description' => $e->getMessage()], $e->status);
		}
	}

	/** What comes after /api/misc.php/MCP/, without slashes at either end */
	private static function subPath(): string {
		$info = $_SERVER['PATH_INFO'] ?? $_SERVER['ORIG_PATH_INFO'] ?? '';
		$info = is_string($info) ? rawurldecode($info) : '';
		$info = preg_replace('%^(/api)?(/misc\.php)?%', '', $info) ?? '';
		$parts = explode('/', trim($info, '/'), 2);
		return trim($parts[1] ?? '', '/');
	}

	/** @return array<string,mixed> */
	private function protectedResourceMetadata(): array {
		return [
			'resource' => self::resource(),
			'authorization_servers' => [self::issuer()],
			'scopes_supported' => Mcp_OAuth::SCOPES,
			'bearer_methods_supported' => ['header'],
			'resource_name' => 'FreshRSS',
		];
	}

	/** @return array<string,mixed> */
	private function authorizationServerMetadata(): array {
		$issuer = self::issuer();
		return [
			'issuer' => $issuer,
			'authorization_endpoint' => $issuer . '/authorize',
			'token_endpoint' => $issuer . '/token',
			'registration_endpoint' => $issuer . '/register',
			'revocation_endpoint' => $issuer . '/revoke',
			'scopes_supported' => Mcp_OAuth::SCOPES,
			'response_types_supported' => ['code'],
			'response_modes_supported' => ['query'],
			'grant_types_supported' => ['authorization_code', 'refresh_token'],
			'token_endpoint_auth_methods_supported' => ['none'],
			'revocation_endpoint_auth_methods_supported' => ['none'],
			'code_challenge_methods_supported' => ['S256'],
			'authorization_response_iss_parameter_supported' => true,
			// For clients that read it as OpenID discovery: we issue no ID tokens, but the fields are required there
			'subject_types_supported' => ['public'],
			'id_token_signing_alg_values_supported' => ['none'],
		];
	}

	private function mcp(string $method): never {
		if ($method !== 'POST') {
			// No server-to-client stream and no sessions: the spec's answer to GET and DELETE is 405
			header('Allow: POST, OPTIONS');
			self::json(['error' => 'Use POST'], 405);
		}
		$who = $this->oauth()->verify(self::bearer());
		if ($who === null) {
			header('WWW-Authenticate: Bearer resource_metadata="' . self::issuer() . '/.well-known/oauth-protected-resource", scope="'
				. implode(' ', Mcp_OAuth::SCOPES) . '"' . (self::bearer() !== '' ? ', error="invalid_token"' : ''));
			self::json(['error' => 'invalid_token', 'error_description' => 'Connect this server with OAuth first'], 401);
		}
		FreshRSS_Context::initUser($who['user']);
		if (!FreshRSS_Context::hasUserConf() || !FreshRSS_Context::userConf()->enabled) {
			header('WWW-Authenticate: Bearer error="invalid_token"');
			self::json(['error' => 'invalid_token', 'error_description' => 'This FreshRSS user is gone or disabled'], 401);
		}
		require_once __DIR__ . '/lib/Tools.php';
		$manage = in_array(Mcp_OAuth::SCOPE_MANAGE, $who['scopes'], true);
		$tools = new Mcp_Tools($manage);
		$server = new Mcp_Server(Mcp_Tools::definitions($manage), [$tools, 'call'], Mcp_Tools::instructions($manage), self::VERSION);
		[$status, $body] = $server->handle((string)file_get_contents('php://input'));
		if ($body === null) {
			http_response_code($status);
			exit();
		}
		self::json($body, $status);
	}

	/** Hand the browser over to the consent page, which needs FreshRSS's normal session (this entry point has none) */
	private function authorize(): never {
		$params = [];
		foreach (Mcp_OAuth::AUTHORIZE_PARAMS as $key) {
			if (is_string($_GET[$key] ?? null)) {
				$params[$key] = $_GET[$key];
			}
		}
		header('Location: ' . self::consentUrl() . '&' . http_build_query($params, '', '&', PHP_QUERY_RFC3986), true, 302);
		exit();
	}

	private function register(string $method): never {
		if ($method !== 'POST') {
			self::json(['error' => 'Use POST'], 405);
		}
		$meta = json_decode((string)file_get_contents('php://input'), true);
		if (!is_array($meta)) {
			throw new Mcp_OAuthError('invalid_client_metadata', 'Send the client metadata as a JSON object');
		}
		self::json($this->oauth()->register($meta), 201);
	}

	private function token(string $method): never {
		if ($method !== 'POST') {
			self::json(['error' => 'Use POST'], 405);
		}
		header('Pragma: no-cache');
		self::json($this->oauth()->token(self::form()));
	}

	private function revoke(string $method): never {
		if ($method !== 'POST') {
			self::json(['error' => 'Use POST'], 405);
		}
		$token = self::form()['token'] ?? '';
		if (is_string($token) && $token !== '') {
			$this->oauth()->revokeToken($token);
		}
		http_response_code(200);
		exit();
	}

	/** @return array<string,mixed> the POSTed form (or JSON, which some clients send) */
	private static function form(): array {
		if ($_POST !== []) {
			return $_POST;
		}
		$raw = (string)file_get_contents('php://input');
		$json = json_decode($raw, true);
		if (is_array($json)) {
			return $json;
		}
		parse_str($raw, $form);
		return $form;
	}

	private static function bearer(): string {
		$header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
		if ((!is_string($header) || $header === '') && function_exists('getallheaders')) {
			foreach (getallheaders() as $name => $value) {
				if (strcasecmp((string)$name, 'Authorization') === 0) {
					$header = $value;
				}
			}
		}
		return is_string($header) && preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m) ? $m[1] : '';
	}

	/** @param array<mixed> $data */
	private static function json(array $data, int $status = 200): never {
		http_response_code($status);
		header('Content-Type: application/json; charset=UTF-8');
		exit(json_encode($data === [] ? new stdClass() : $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
	}
}
