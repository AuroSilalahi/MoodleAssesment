<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Mcp;

use PHPUnit\Framework\TestCase;

final class McpBinTest extends TestCase
{
    public function testTheRealServerProcessTalksJsonRpcOverStdioAndNeedsNoDatabaseToStart(): void
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../../bin/mcp-server'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['MCP_IMPORT_ROOT' => sys_get_temp_dir()] + getenv(),
        );
        self::assertTrue(is_resource($process));

        fwrite($pipes[0], '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}' . "\n");
        fwrite($pipes[0], '{"jsonrpc":"2.0","method":"notifications/initialized"}' . "\n");
        fwrite($pipes[0], '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' . "\n");
        fclose($pipes[0]);

        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $lines = explode("\n", trim($out));
        self::assertCount(2, $lines);
        self::assertSame('enrolment-sync', json_decode($lines[0], true)['result']['serverInfo']['name']);
        self::assertCount(2, json_decode($lines[1], true)['result']['tools']);
        self::assertSame('', $err);
    }
}
