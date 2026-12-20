<?php

declare(strict_types=1);

namespace MyPHP\Plugins\MCP;

use Closure;

/** Reusable loopback-only (127.0.0.1) JSON-RPC 2.0 MCP HTTP server with 0600 bearer-token auth for any MyPHP app. */
final class McpServer
{
    public const PROTOCOL_VERSION = '2025-03-26';

    private string $token = '';
    /** @var resource|null */
    private mixed $socket = null;
    private bool $running = false;
    private int $port;
    /** @var array<string, array{name:string,description:string,inputSchema:array<string,mixed>,handler:Closure}> */
    private array $tools = [];

    public function __construct(
        private readonly string $serverName,
        private readonly string $serverVersion = '1.0.0',
        private readonly ?string $tokenFile = null,
        int $port = 47823,
    ) {
        $this->port = max(1024, min(65535, $port));
    }

    /** @param array<string,mixed> $inputSchema */
    public function registerTool(string $name, string $description, array $inputSchema, Closure $handler): self
    {
        $this->tools[$name] = [
            'name' => $name,
            'description' => $description,
            'inputSchema' => $inputSchema,
            'handler' => $handler,
        ];
        return $this;
    }

    public function isRunning(): bool
    {
        return $this->running;
    }

    public function port(): int
    {
        return $this->port;
    }

    public function token(): string
    {
        return $this->token;
    }

    public function loadOrCreateToken(): string
    {
        if ($this->token !== '') {
            return $this->token;
        }
        if ($this->tokenFile !== null && is_file($this->tokenFile)) {
            $existing = trim((string) @file_get_contents($this->tokenFile));
            if (strlen($existing) >= 32) {
                return $this->token = $existing;
            }
        }
        $fresh = bin2hex(random_bytes(32));
        if ($this->tokenFile !== null) {
            $dir = dirname($this->tokenFile);
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            @file_put_contents($this->tokenFile, $fresh . "\n");
            @chmod($this->tokenFile, 0600);
        }
        return $this->token = $fresh;
    }

    public function start(): bool
    {
        if ($this->running) {
            return true;
        }
        $this->loadOrCreateToken();
        $sock = @stream_socket_server("tcp://127.0.0.1:{$this->port}", $errno, $errstr);
        if ($sock === false) {
            return false;
        }
        stream_set_blocking($sock, false);
        $this->socket = $sock;
        $this->running = true;
        return true;
    }

    public function stop(): void
    {
        if ($this->socket !== null) {
            @fclose($this->socket);
            $this->socket = null;
        }
        $this->running = false;
    }

    public function poll(): void
    {
        if (!$this->running || $this->socket === null) {
            return;
        }
        $conn = @stream_socket_accept($this->socket, 0);
        if ($conn === false) {
            return;
        }
        stream_set_timeout($conn, 2);
        $raw = (string) @fread($conn, 65536);
        [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $head);
        $reqLine = explode(' ', $lines[0] ?? '');
        $method = strtoupper($reqLine[0] ?? 'GET');
        $path = $reqLine[1] ?? '/';
        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }
        $resp = $this->handleHttpRequest($method, $path, $headers, $body);
        $json = json_encode($resp['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $statusText = match ($resp['status']) {
            200 => 'OK',
            401 => 'Unauthorized',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            default => 'Bad Request',
        };
        @fwrite(
            $conn,
            "HTTP/1.1 {$resp['status']} {$statusText}\r\nContent-Type: application/json\r\nContent-Length: "
            . strlen($json)
            . "\r\nConnection: close\r\n\r\n{$json}",
        );
        @fclose($conn);
    }

    /** @param array<string,string> $headers @return array{status:int,body:array<string,mixed>} */
    public function handleHttpRequest(string $method, string $path, array $headers, string $body): array
    {
        $tok = $this->loadOrCreateToken();
        $norm = [];
        foreach ($headers as $k => $v) {
            $norm[strtolower($k)] = trim($v);
        }
        $auth = $norm['authorization'] ?? '';
        if (!str_starts_with($auth, 'Bearer ') || !hash_equals($tok, substr($auth, 7))) {
            return ['status' => 401, 'body' => ['error' => 'Unauthorized']];
        }
        if ((parse_url($path, PHP_URL_PATH) ?: '/') !== '/mcp') {
            return ['status' => 404, 'body' => ['error' => 'Not found']];
        }
        if (strtoupper($method) !== 'POST') {
            return ['status' => 405, 'body' => ['error' => 'Method not allowed']];
        }
        $rpc = json_decode($body, true);
        if (!is_array($rpc) || !is_string($rpc['method'] ?? null)) {
            return [
                'status' => 400,
                'body' => [
                    'jsonrpc' => '2.0',
                    'id' => null,
                    'error' => ['code' => -32600, 'message' => 'Invalid JSON-RPC request'],
                ],
            ];
        }
        $id = $rpc['id'] ?? null;
        $params = is_array($rpc['params'] ?? null) ? $rpc['params'] : [];
        return ['status' => 200, 'body' => $this->dispatch($id, $rpc['method'], $params)];
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    private function dispatch(mixed $id, string $method, array $params): array
    {
        if ($method === 'initialize') {
            return [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'protocolVersion' => self::PROTOCOL_VERSION,
                    'serverInfo' => ['name' => $this->serverName, 'version' => $this->serverVersion],
                    'capabilities' => ['tools' => new \stdClass()],
                ],
            ];
        }
        if ($method === 'tools/list') {
            $list = [];
            foreach ($this->tools as $t) {
                $list[] = [
                    'name' => $t['name'],
                    'description' => $t['description'],
                    'inputSchema' => $t['inputSchema'],
                ];
            }
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => $list]];
        }
        if ($method === 'tools/call') {
            $name = is_string($params['name'] ?? null) ? $params['name'] : '';
            $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
            $tool = $this->tools[$name] ?? null;
            if ($tool === null) {
                return [
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'error' => ['code' => -32601, 'message' => 'Unknown tool: ' . $name],
                ];
            }
            try {
                $res = $tool['handler']($args);
                $text = is_string($res)
                    ? $res
                    : (json_encode($res, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');
                return [
                    'jsonrpc' => '2.0',
                    'id' => $id,
                    'result' => ['content' => [['type' => 'text', 'text' => $text]]],
                ];
            } catch (\InvalidArgumentException $e) {
                return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32602, 'message' => $e->getMessage()]];
            } catch (\Throwable $e) {
                return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32000, 'message' => $e->getMessage()]];
            }
        }
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => -32601, 'message' => 'Unknown method: ' . $method],
        ];
    }
}
