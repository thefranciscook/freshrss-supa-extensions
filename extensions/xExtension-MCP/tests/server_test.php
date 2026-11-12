<?php

declare(strict_types=1);

/**
 * Plain-PHP checks for Mcp_Server (the JSON-RPC / MCP protocol side). Run inside the container:
 *   docker compose exec freshrss php extensions/xExtension-MCP/tests/server_test.php
 */

require __DIR__ . '/../lib/Server.php';

$failures = 0;

function check(string $name, bool $ok, string $detail = ''): void {
	global $failures;
	echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok || $detail === '' ? '' : "\n     " . $detail) . "\n";
	if (!$ok) {
		$failures++;
	}
}

$tools = [['name' => 'echo', 'description' => 'Echo', 'inputSchema' => ['type' => 'object', 'properties' => new stdClass()]]];
$server = new Mcp_Server($tools, static function (string $name, array $args): array {
	if (($args['bad'] ?? false) === true) {
		throw new InvalidArgumentException('bad is not allowed');
	}
	if (($args['crash'] ?? false) === true) {
		throw new RuntimeException('database is down');
	}
	return ['you_said' => $args['text'] ?? ''];
}, 'Be nice', '9.9.9');

/** @return array{0:int,1:mixed} */
function rpc(Mcp_Server $s, array $msg): array {
	return $s->handle(json_encode($msg) ?: '');
}

[$status, $r] = rpc($server, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
	'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']]]);
check('initialize echoes a supported version', $status === 200 && $r['result']['protocolVersion'] === '2025-06-18');
check('initialize advertises tools and instructions', isset($r['result']['capabilities']['tools']) && $r['result']['instructions'] === 'Be nice'
	&& $r['result']['serverInfo']['version'] === '9.9.9');
[, $r] = rpc($server, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '1999-01-01']]);
check('initialize offers the newest version for an unknown one', $r['result']['protocolVersion'] === Mcp_Server::PROTOCOL_VERSIONS[0]);

[$status, $r] = rpc($server, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
check('notification gets 202 and no body', $status === 202 && $r === null);
[$status, $r] = rpc($server, ['jsonrpc' => '2.0', 'id' => 5, 'result' => new stdClass()]);
check('a response from the client gets 202', $status === 202 && $r === null);

[, $r] = rpc($server, ['jsonrpc' => '2.0', 'id' => 'p', 'method' => 'ping']);
check('ping answers an empty object with the same id', $r['id'] === 'p' && $r['result'] instanceof stdClass);
check('ping serializes as {}', str_contains(json_encode($r) ?: '', '"result":{}'));

[, $r] = rpc($server, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);
check('tools/list lists the tools', $r['result']['tools'][0]['name'] === 'echo');

[, $r] = rpc($server, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'echo', 'arguments' => ['text' => 'héllo']]]);
check('tools/call returns text and structured content', $r['result']['structuredContent'] === ['you_said' => 'héllo']
	&& json_decode($r['result']['content'][0]['text'], true) === ['you_said' => 'héllo'] && !isset($r['result']['isError']));

[, $r] = rpc($server, ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'echo', 'arguments' => ['bad' => true]]]);
check('bad arguments come back as a tool error the model can read',
	$r['result']['isError'] === true && $r['result']['content'][0]['text'] === 'bad is not allowed');
$log = ini_set('error_log', '/dev/null');
[, $r] = rpc($server, ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'echo', 'arguments' => ['crash' => true]]]);
ini_set('error_log', (string)$log);
check('a crashing tool is a tool error, not a dead request', $r['result']['isError'] === true);

[, $r] = rpc($server, ['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'nope']]);
check('unknown tool is an invalid-params error', $r['error']['code'] === -32602);
[, $r] = rpc($server, ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'sampling/whatever']);
check('unknown method is method-not-found', $r['error']['code'] === -32601);
[, $r] = rpc($server, ['jsonrpc' => '2.0', 'id' => 8, 'method' => 'prompts/list']);
check('prompts/list is empty, not an error', $r['result']['prompts'] === []);

[$status, $r] = $server->handle('{not json');
check('broken JSON is a parse error', $status === 400 && $r['error']['code'] === -32700);

[$status, $r] = $server->handle(json_encode([
	['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
	['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
	['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
]) ?: '');
check('a batch answers each request, skipping notifications', $status === 200 && count($r) === 2 && $r[1]['id'] === 2);

echo $failures === 0 ? "\nAll passed\n" : "\n{$failures} failed\n";
exit($failures === 0 ? 0 : 1);
