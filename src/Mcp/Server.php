<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Import\CsvException;
use EnrolmentSync\Import\ImportException;
use PDOException;

final class Server
{
    private const VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    public function __construct(private readonly ImportTools $tools)
    {
    }

    /**
     * @param resource $in
     * @param resource $out
     */
    public function run($in, $out): void
    {
        while (($line = fgets($in)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $response = $this->handle($line);
            if ($response !== null) {
                fwrite($out, $response . "\n");
            }
        }
    }

    public function handle(string $line): ?string
    {
        $message = json_decode($line, true);

        if (!is_array($message)) {
            return $this->error(null, -32700, 'Parse error: the message is not valid JSON.');
        }

        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;

        if (array_is_list($message) || ($message['jsonrpc'] ?? null) !== '2.0' || !is_string($method)
            || ($id !== null && !is_int($id) && !is_string($id))) {
            return $this->error(is_int($id) || is_string($id) ? $id : null, -32600, 'Invalid request.');
        }

        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $isNotification = !array_key_exists('id', $message);

        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => $this->tools->definitions()],
                'tools/call' => $this->callTool($params),
                default => null,
            };
        } catch (\InvalidArgumentException $e) {
            return $isNotification ? null : $this->error($id, -32602, $e->getMessage());
        }

        if ($isNotification) {
            return null;
        }
        if ($result === null) {
            return $this->error($id, -32601, "Method not found: $method");
        }

        return json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($requested, self::VERSIONS, true) ? $requested : self::VERSIONS[0],
            'capabilities' => ['tools' => new \stdClass()],
            'serverInfo' => ['name' => 'enrolment-sync', 'version' => '1.0.0'],
        ];
    }

    /**
     * @param array<mixed> $params
     * @return array<string, mixed>
     */
    private function callTool(array $params): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];

        if (!is_string($name) || !is_array($arguments)) {
            throw new \InvalidArgumentException('tools/call needs a tool name and an arguments object.');
        }
        if (!in_array($name, array_column($this->tools->definitions(), 'name'), true)) {
            throw new \InvalidArgumentException("Unknown tool: $name");
        }

        try {
            $data = $this->tools->call($name, $arguments);

            return $this->content($data, false);
        } catch (ToolException | CsvException | ImportException $e) {
            return $this->content(['error' => $e->getMessage()], true);
        } catch (PDOException $e) {
            fwrite(STDERR, 'Database error: ' . $e->getMessage() . "\n");

            return $this->content(['error' => 'A database error occurred. Nothing was changed.'], true);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'Unexpected error: ' . $e->getMessage() . "\n");

            return $this->content(['error' => 'Something went wrong on the server.'], true);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function content(array $data, bool $isError): array
    {
        $text = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return ['content' => [['type' => 'text', 'text' => (string) $text]], 'isError' => $isError];
    }

    private function error(int|string|null $id, int $code, string $message): string
    {
        return (string) json_encode(
            ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }
}
