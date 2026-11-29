<?php

declare(strict_types=1);

/**
 * Plain-PHP checks for Mcp_OAuth + Mcp_Store. Run inside the container:
 *   docker compose exec freshrss php extensions/xExtension-MCP/tests/oauth_test.php
 */

require __DIR__ . '/../lib/OAuth.php';

$failures = 0;

function check(string $name, bool $ok, string $detail = ''): void {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "\n     " . $detail) . "\n";
	if (!$ok) {
		$failures++;
	}
}

/** @return string|null the OAuth error code thrown by $fn, or null */
function oauthError(callable $fn): ?string {
	try {
		$fn();
	} catch (Mcp_OAuthError $e) {
		return $e->error;
	}
	return null;
}

$file = sys_get_temp_dir() . '/mcp-oauth-test-' . bin2hex(random_bytes(4)) . '/oauth.json';
$now = 1_800_000_000;
$clock = function () use (&$now): int {
	return $now;
};
$resource = 'https://rss.example.com/api/misc.php/MCP/mcp';
$oauth = new Mcp_OAuth(new Mcp_Store($file), $resource, ['claude.ai', 'chatgpt.com'], $clock);

// ── Registration ──
$claudeCallback = 'https://claude.ai/api/mcp/auth_callback';
$reg = $oauth->register(['client_name' => 'Claude <b>', 'redirect_uris' => [$claudeCallback]]);
check('register returns a client id', str_starts_with($reg['client_id'], 'mcp_'));
check('register strips markup from the name', $reg['client_name'] === 'Claude');
check('register is public (no secret)', !isset($reg['client_secret']) && $reg['token_endpoint_auth_method'] === 'none');
check('register rejects a foreign host',
	oauthError(fn() => $oauth->register(['redirect_uris' => ['https://evil.example/cb']])) === 'invalid_redirect_uri');
check('register rejects plain http on a real host',
	oauthError(fn() => $oauth->register(['redirect_uris' => ['http://claude.ai/cb']])) === 'invalid_redirect_uri');
check('register accepts localhost (MCP Inspector)', isset($oauth->register(['redirect_uris' => ['http://localhost:6274/oauth/callback']])['client_id']));
check('register accepts a subdomain of an allowed host', $oauth->redirectAllowed('https://www.chatgpt.com/connector_platform_oauth_redirect'));
check('register rejects a lookalike host', !$oauth->redirectAllowed('https://notclaude.ai/cb') && !$oauth->redirectAllowed('https://claude.ai.evil.com/cb'));
check('register requires redirect_uris', oauthError(fn() => $oauth->register([])) === 'invalid_redirect_uri');
$any = new Mcp_OAuth(new Mcp_Store($file), $resource, ['*'], $clock);
check('* allows any https host', $any->redirectAllowed('https://anything.example/cb') && !$any->redirectAllowed('http://anything.example/cb'));

// ── Authorization request ──
$verifier = str_repeat('v', 30) . bin2hex(random_bytes(10));
$challenge = Mcp_OAuth::pkceChallenge($verifier);
$q = ['response_type' => 'code', 'client_id' => $reg['client_id'], 'redirect_uri' => $claudeCallback, 'state' => 'xyz',
	'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'resource' => $resource];
$req = $oauth->checkAuthorize($q);
check('valid authorize request passes', !isset($req['error']) && $req['state'] === 'xyz');
check('unknown client throws (no redirect)', oauthError(fn() => $oauth->checkAuthorize(['client_id' => 'nope'] + $q)) === 'invalid_client');
check('unregistered redirect throws (no redirect)',
	oauthError(fn() => $oauth->checkAuthorize(['redirect_uri' => 'https://claude.ai/other'] + $q)) === 'invalid_request');
check('missing redirect_uri falls back to the only registered one',
	$oauth->checkAuthorize(array_diff_key($q, ['redirect_uri' => 1]))['redirect_uri'] === $claudeCallback);
check('plain PKCE is refused', ($oauth->checkAuthorize(['code_challenge_method' => 'plain'] + $q)['error'] ?? '') === 'invalid_request');
check('missing PKCE is refused', ($oauth->checkAuthorize(array_diff_key($q, ['code_challenge' => 1]))['error'] ?? '') === 'invalid_request');
check('another resource is refused', ($oauth->checkAuthorize(['resource' => 'https://other.example/mcp'] + $q)['error'] ?? '') === 'invalid_target');
check('resource with a trailing slash is fine', !isset($oauth->checkAuthorize(['resource' => $resource . '/'] + $q)['error']));
check('response_type token is refused', ($oauth->checkAuthorize(['response_type' => 'token'] + $q)['error'] ?? '') === 'unsupported_response_type');

// ── Code exchange ──
$code = $oauth->approve($req, 'alice');
$exchange = ['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier,
	'client_id' => $reg['client_id'], 'redirect_uri' => $claudeCallback, 'resource' => $resource];
check('wrong verifier fails', oauthError(fn() => $oauth->token(['code_verifier' => 'x' . $verifier] + $exchange)) === 'invalid_grant');
check('a code is spent even by a failed try', oauthError(fn() => $oauth->token($exchange)) === 'invalid_grant');

$code = $oauth->approve($req, 'alice');
$exchange['code'] = $code;
check('wrong client fails', oauthError(fn() => $oauth->token(['client_id' => 'mcp_other'] + $exchange)) === 'invalid_grant');
$code = $oauth->approve($req, 'alice');
$exchange['code'] = $code;
$tokens = $oauth->token($exchange);
check('exchange returns bearer tokens', $tokens['token_type'] === 'Bearer' && $tokens['expires_in'] === Mcp_OAuth::ACCESS_TTL
	&& str_starts_with($tokens['access_token'], 'mca_') && str_starts_with($tokens['refresh_token'], 'mcr_'));
check('code cannot be used twice', oauthError(fn() => $oauth->token($exchange)) === 'invalid_grant');

$expired = $oauth->approve($req, 'alice');
$now += 601;
check('code expires after 10 minutes', oauthError(fn() => $oauth->token(['code' => $expired] + $exchange)) === 'invalid_grant');

// ── Using the access token ──
$who = $oauth->verify($tokens['access_token']);
check('access token identifies the user', $who !== null && $who['user'] === 'alice' && $who['client_id'] === $reg['client_id']);
check('garbage token is refused', $oauth->verify('mca_nope') === null && $oauth->verify('') === null);
check('refresh token is not an access token', $oauth->verify($tokens['refresh_token']) === null);
$elsewhere = new Mcp_OAuth(new Mcp_Store($file), 'https://other.example/api/misc.php/MCP/mcp', ['claude.ai'], $clock);
check('token is only good for its own resource', $elsewhere->verify($tokens['access_token']) === null);
check('raw tokens are never stored', !str_contains((string)file_get_contents($file), $tokens['access_token'])
	&& !str_contains((string)file_get_contents($file), $tokens['refresh_token']));

// ── Refresh ──
$now += Mcp_OAuth::ACCESS_TTL + 1;
check('access token expires', $oauth->verify($tokens['access_token']) === null);
$refreshed = $oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $reg['client_id']]);
check('refresh gives a new access token', $oauth->verify($refreshed['access_token'])['user'] === 'alice');
check('refresh token rotates', $refreshed['refresh_token'] !== $tokens['refresh_token']);
check('old refresh token is spent',
	oauthError(fn() => $oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']])) === 'invalid_grant');
check('refresh by another client fails', oauthError(fn() => $oauth->token(['grant_type' => 'refresh_token',
	'refresh_token' => $refreshed['refresh_token'], 'client_id' => 'mcp_other'])) === 'invalid_grant');
check('unknown grant type fails', oauthError(fn() => $oauth->token(['grant_type' => 'password'])) === 'unsupported_grant_type');

// ── Listing and revoking ──
$grants = $oauth->grants();
check('one connected assistant is listed', count($grants) === 1 && $grants[0]['user'] === 'alice'
	&& $grants[0]['client'] === 'Claude' && $grants[0]['redirect_host'] === 'claude.ai', json_encode($grants) ?: '');
check('listing for another user is empty', $oauth->grants('bob') === []);
check('another user cannot revoke it', $oauth->revokeGrant($grants[0]['id'], 'bob') === false);
$oauth->revokeToken($refreshed['refresh_token']);
check('revoking the refresh token disconnects the access token too', $oauth->verify($refreshed['access_token']) === null);
check('revoked grant is gone from the list', $oauth->grants() === []);

$code = $oauth->approve($req, 'alice');
$t2 = $oauth->token(['code' => $code] + $exchange);
$id = $oauth->grants()[0]['id'];
check('admin revoke by grant id works', $oauth->revokeGrant($id) && $oauth->verify($t2['access_token']) === null);

// ── Scopes: read-only unless the person ticked "manage my subscriptions" ──
check('a plain approval is read-only', $oauth->verify($t2['access_token']) === null
	&& $who['scopes'] === [Mcp_OAuth::SCOPE] && $tokens['scope'] === Mcp_OAuth::SCOPE);
$code = $oauth->approve(['scope' => 'feeds:read feeds:manage'] + $req, 'alice');
$ro = $oauth->token(['code' => $code] + $exchange);
check('the client asking for feeds:manage does not get it on its own', $oauth->verify($ro['access_token'])['scopes'] === [Mcp_OAuth::SCOPE]);
$code = $oauth->approve($req, 'alice', manage: true);
$rw = $oauth->token(['code' => $code] + $exchange);
check('approval with manage grants feeds:manage', $rw['scope'] === 'feeds:read feeds:manage'
	&& $oauth->verify($rw['access_token'])['scopes'] === [Mcp_OAuth::SCOPE, Mcp_OAuth::SCOPE_MANAGE]);
$rw2 = $oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $rw['refresh_token']]);
check('refreshing keeps feeds:manage', $oauth->verify($rw2['access_token'])['scopes'] === [Mcp_OAuth::SCOPE, Mcp_OAuth::SCOPE_MANAGE]);
$listed = array_column($oauth->grants(), 'scopes');
check('the settings list shows each connection\'s scopes', in_array([Mcp_OAuth::SCOPE], $listed, true)
	&& in_array([Mcp_OAuth::SCOPE, Mcp_OAuth::SCOPE_MANAGE], $listed, true), json_encode($listed) ?: '');
// A grant stored before scopes were checked (or with junk in it) is read-only
(new Mcp_Store($file))->update(function (array &$data): void {
	foreach ($data['grants'] as &$g) {
		$g['scope'] = 'feeds:read admin:everything';
	}
});
check('unknown scopes in a stored grant are ignored', $oauth->verify($rw2['access_token'])['scopes'] === [Mcp_OAuth::SCOPE]);
foreach ($oauth->grants() as $g) {
	$oauth->revokeGrant($g['id']);
}

// ── Expiry and housekeeping ──
$code = $oauth->approve($req, 'alice');
$t3 = $oauth->token(['code' => $code] + $exchange);
$now += Mcp_OAuth::REFRESH_TTL + 1;
check('refresh token expires after 30 days unused',
	oauthError(fn() => $oauth->token(['grant_type' => 'refresh_token', 'refresh_token' => $t3['refresh_token']])) === 'invalid_grant');
$oauth->register(['redirect_uris' => [$claudeCallback]]);  // any write prunes
$data = json_decode((string)file_get_contents($file), true);
check('expired grants, tokens and unused clients are pruned',
	$data['grants'] === [] && $data['access'] === [] && $data['refresh'] === [] && count($data['clients']) === 1, json_encode($data) ?: '');

check('redirectWith keeps existing query', Mcp_OAuth::redirectWith('https://a.example/cb?x=1', ['code' => 'c d', 'state' => ''])
	=== 'https://a.example/cb?x=1&code=c%20d');

@unlink($file);
@rmdir(dirname($file));
echo $failures === 0 ? "\nAll passed\n" : "\n{$failures} failed\n";
exit($failures === 0 ? 0 : 1);
