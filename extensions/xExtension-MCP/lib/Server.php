<?php

declare(strict_types=1);

/**
 * The MCP side of the endpoint: JSON-RPC 2.0 over Streamable HTTP, stateless, plain JSON replies (no SSE, no sessions).
 * It knows the protocol, not FreshRSS: tools are handed in as definitions plus a callable.
 * Pure PHP so it can be tested on its own.
 */
final class Mcp_Server {

	public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

	/**
	 * @param list<array{name:string,title?:string,description:string,inputSchema:array<string,mixed>,annotations?:array<string,mixed>}> $tools
	 * @param callable(string,array<string,mixed>):array<string,mixed> $call runs a tool; throws InvalidArgumentException for bad arguments
	 */
	public function __construct(
		private readonly array $tools,
		private $call,
		private readonly string $instructions = '',
		private readonly string $version = '0.1.0',
	) {
	}

	/**
	 * One HTTP request body in, [status, body|null] out. Notifications and responses get 202 with no body.
	 * @return array{0:int,1:array<mixed>|null}
	 */
	public function handle(string $body): array {
		$msg = json_decode($body, true);
		if (!is_array($msg)) {
			return [400, self::error(null, -32700, 'Parse error')];
		}
		if (array_is_list($msg)) {  // JSON-RPC batch (older protocol versions)
			$out = [];
			foreach ($msg as $one) {
				$r = is_array($one) ? $this->message($one) : self::error(null, -32600, 'Invalid Request');
				if ($r !== null) {
					$out[] = $r;
				}
			}
			return $out === [] ? [202, null] : [200, $out];
		}
		$r = $this->message($msg);
		return $r === null ? [202, null] : [200, $r];
	}

	/**
	 * @param array<mixed> $msg
	 * @return array<string,mixed>|null
	 */
	private function message(array $msg): ?array {
		$id = $msg['id'] ?? null;
		$method = $msg['method'] ?? null;
		if (!is_string($method)) {
			// A response or something unknown from the client: nothing to answer
			return array_key_exists('result', $msg) || array_key_exists('error', $msg) ? null : self::error($id, -32600, 'Invalid Request');
		}
		$isNotification = !array_key_exists('id', $msg);
		$params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
		try {
			$result = match ($method) {
				'initialize' => $this->initialize($params),
				'ping' => new stdClass(),
				'tools/list' => ['tools' => $this->tools],
				'tools/call' => $this->callTool($params),
				'resources/list' => ['resources' => []],
				'resources/templates/list' => ['resourceTemplates' => []],
				'prompts/list' => ['prompts' => []],
				default => $isNotification ? null : throw new BadMethodCallException($method),
			};
		} catch (BadMethodCallException $e) {
			return self::error($id, -32601, 'Method not found: ' . $e->getMessage());
		} catch (InvalidArgumentException $e) {
			return self::error($id, -32602, $e->getMessage());
		}
		if ($isNotification) {
			return null;
		}
		return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
	}

	/**
	 * @param array<mixed> $params
	 * @return array<string,mixed>
	 */
	private function initialize(array $params): array {
		$asked = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : '';
		$result = [
			'protocolVersion' => in_array($asked, self::PROTOCOL_VERSIONS, true) ? $asked : self::PROTOCOL_VERSIONS[0],
			'capabilities' => ['tools' => ['listChanged' => false]],
			'serverInfo' => ['name' => 'freshrss', 'title' => 'FreshRSS', 'version' => $this->version],
		];
		if ($this->instructions !== '') {
			$result['instructions'] = $this->instructions;
		}
		return $result;
	}

	/**
	 * @param array<mixed> $params
	 * @return array<string,mixed>
	 */
	private function callTool(array $params): array {
		$name = $params['name'] ?? null;
		if (!is_string($name) || !in_array($name, array_column($this->tools, 'name'), true)) {
			throw new InvalidArgumentException('Unknown tool: ' . (is_string($name) ? $name : '?'));
		}
		$args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
		try {
			$data = ($this->call)($name, $args);
		} catch (InvalidArgumentException $e) {
			// Bad arguments are the model's to fix, so they come back as a tool result it can read
			return ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
		} catch (Throwable $e) {
			error_log('MCP tool ' . $name . ' failed: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
			return ['content' => [['type' => 'text', 'text' => 'The tool failed on the server: ' . $e->getMessage()]], 'isError' => true];
		}
		return [
			'content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}']],
			'structuredContent' => $data === [] ? new stdClass() : $data,
		];
	}

	/** @return array<string,mixed> */
	private static function error(mixed $id, int $code, string $message): array {
		return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
	}
}
