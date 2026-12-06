<?php
/**
 * A small Model Context Protocol server: JSON-RPC 2.0 over one HTTP POST per
 * message, tools only. The caller is authenticated before a message reaches here.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class McpServer
{
    private const VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];
    private const WRITES_PER_DAY  = 2000;
    private const COURSES_PER_DAY = 20;

    /** @param string[] $scopes */
    public function __construct(private int $userId, private int $tokenId, private array $scopes)
    {
    }

    /**
     * Answer one decoded message. Null means "no reply" (a notification).
     *
     * @return array<string, mixed>|null
     */
    public function handle(mixed $msg): ?array
    {
        if (!is_array($msg) || ($msg['jsonrpc'] ?? '') !== '2.0' || !is_string($msg['method'] ?? null)) {
            return self::error(null, -32600, 'Invalid request.');
        }
        $id     = $msg['id'] ?? null;
        $method = $msg['method'];
        $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
        if (!array_key_exists('id', $msg)) {
            return null; // notifications/initialized and the like need no answer
        }
        if (!is_string($id) && !is_int($id)) {
            return self::error(null, -32600, 'Invalid request id.');
        }

        switch ($method) {
            case 'initialize':
                $asked = (string) ($params['protocolVersion'] ?? '');
                return self::result($id, [
                    'protocolVersion' => in_array($asked, self::VERSIONS, true) ? $asked : self::VERSIONS[0],
                    'capabilities'    => ['tools' => ['listChanged' => false]],
                    'serverInfo'      => ['name' => 'lms-authoring', 'version' => '1.0.0'],
                    'instructions'    => McpGuide::instructions(),
                ]);
            case 'ping':
                return self::result($id, new \stdClass());
            case 'tools/list':
                $tools = [];
                foreach (McpTools::all() as $name => $t) {
                    if (in_array($t['scope'], $this->scopes, true)) {
                        $tools[] = ['name' => $name, 'description' => $t['description'], 'inputSchema' => $t['schema']];
                    }
                }
                return self::result($id, ['tools' => $tools]);
            case 'tools/call':
                return self::result($id, $this->callTool((string) ($params['name'] ?? ''), $params['arguments'] ?? []));
            default:
                return self::error($id, -32601, 'Method not found.');
        }
    }

    /** Run one tool and wrap the outcome the way MCP expects. */
    private function callTool(string $name, mixed $args): array
    {
        $tools = McpTools::all();
        $args  = is_array($args) ? $args : [];
        try {
            // A tool outside the token's scopes is answered like one that does not exist.
            if (!isset($tools[$name]) || !in_array($tools[$name]['scope'], $this->scopes, true)) {
                throw new McpToolError('Unknown tool, or this token is not allowed to use it.');
            }
            // Daily ceilings per person, across all their tokens.
            if ($tools[$name]['scope'] === 'course.write' && !UserTokenService::spend($this->userId, 'writes', self::WRITES_PER_DAY)) {
                throw new McpToolError('The daily limit of changes for this account is used up. Try again tomorrow.');
            }
            if ($name === 'create_course' && !UserTokenService::spend($this->userId, 'courses', self::COURSES_PER_DAY)) {
                throw new McpToolError('The daily limit of new courses for this account is used up. Try again tomorrow.');
            }
            $out = ($tools[$name]['call'])($this->userId, $args);
            AuditLog::record('mcp_call', $this->userId, 'user_token', $this->tokenId, $name);
            return self::content($out, false);
        } catch (McpToolError $e) {
            AuditLog::record('mcp_call_refused', $this->userId, 'user_token', $this->tokenId, $name);
            return self::content(['error' => $e->getMessage()], true);
        } catch (\Throwable $e) {
            // Details stay on the server; the caller gets a reference to quote.
            $ref = bin2hex(random_bytes(6));
            error_log('MCP tool ' . $name . ' failed [' . $ref . ']: ' . $e->getMessage());
            return self::content(['error' => 'The server could not complete this. Reference ' . $ref . '.'], true);
        }
    }

    private static function content(mixed $data, bool $isError): array
    {
        return [
            'content' => [['type' => 'text', 'text' => (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]],
            'isError' => $isError,
        ];
    }

    private static function result(string|int $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    public static function error(string|int|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
