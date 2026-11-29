<?php

declare(strict_types=1);

/**
 * The OAuth consent page: ?c=Mcp&a=authorize
 *   GET   the client's authorization request → "Connect <client> to your feeds?" (after logging in, if needed)
 *   POST  decision=allow|deny (+ manage=1 to also allow managing subscriptions) → back to the client with a code, or with access_denied
 */
final class FreshExtension_Mcp_Controller extends FreshRSS_ActionController {

	/**
	 * What views/Mcp/authorize.phtml shows
	 * @var array{error?:string,client?:string,client_uri?:string,host?:string,user?:string,params?:array<string,string>}
	 */
	public static array $page = [];

	public function authorizeAction(): void {
		$ext = Minz_ExtensionManager::findExtension('MCP');
		if (!($ext instanceof MCPExtension)) {
			Minz_Error::error(404);
			return;
		}
		$source = Minz_Request::isPost() ? $_POST : $_GET;
		$params = [];
		foreach (Mcp_OAuth::AUTHORIZE_PARAMS as $key) {
			if (is_string($source[$key] ?? null)) {
				$params[$key] = $source[$key];
			}
		}
		FreshRSS_View::prependTitle(_t('ext.mcp.consent_title') . ' · ');

		if (!FreshRSS_Auth::hasAccess()) {
			// Log in first; MCPExtension::resumeAfterLogin() brings the browser back here
			MCPExtension::rememberForLogin(http_build_query($params, '', '&', PHP_QUERY_RFC3986));
			Minz_Request::forward(['c' => 'auth', 'a' => 'login'], redirect: true);
			return;
		}

		$oauth = $ext->oauth();
		try {
			$req = $oauth->checkAuthorize($params);
		} catch (Mcp_OAuthError $e) {
			self::$page = ['error' => $e->getMessage()];
			return;
		}
		$back = ['state' => $req['state'], 'iss' => MCPExtension::issuer()];
		if (isset($req['error'])) {
			self::redirect(Mcp_OAuth::redirectWith($req['redirect_uri'],
				['error' => $req['error'], 'error_description' => $req['error_description'] ?? ''] + $back));
		}

		if (Minz_Request::isPost()) {   // FreshRSS has already checked the CSRF token
			if (Minz_Request::paramString('decision', plaintext: true) === 'allow') {
				$manage = Minz_Request::paramBoolean('manage');
				$code = $oauth->approve($req, Minz_User::name() ?? '', $manage);
				Minz_Log::notice('MCP: ' . (Minz_User::name() ?? '') . ' connected ' . ($req['client']['name'] ?? '?')
					. ' (' . Mcp_Text::host($req['redirect_uri']) . ')' . ($manage ? ', allowed to manage subscriptions' : ', read-only'));
				self::redirect(Mcp_OAuth::redirectWith($req['redirect_uri'], ['code' => $code] + $back));
			}
			self::redirect(Mcp_OAuth::redirectWith($req['redirect_uri'],
				['error' => 'access_denied', 'error_description' => 'The person declined'] + $back));
		}

		$client = $req['client'];
		self::$page = [
			'client' => is_string($client['name'] ?? null) && $client['name'] !== '' ? $client['name'] : _t('ext.mcp.unnamed_client'),
			'client_uri' => is_string($client['uri'] ?? null) ? $client['uri'] : '',
			'host' => Mcp_Text::host($req['redirect_uri']),
			'user' => Minz_User::name() ?? '',
			'params' => $params,
		];
	}

	private static function redirect(string $url): never {
		header('Location: ' . $url, true, 302);
		exit();
	}
}
