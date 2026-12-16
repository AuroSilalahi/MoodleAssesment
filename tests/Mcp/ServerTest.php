<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Mcp;

use EnrolmentSync\Import\ImportLog;
use EnrolmentSync\Mcp\ImportTools;
use EnrolmentSync\Mcp\Server;
use EnrolmentSync\Tests\DatabaseTestCase;
use EnrolmentSync\Tests\TempDirectory;

final class ServerTest extends DatabaseTestCase
{
    private const SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    private string $root = '';
    private string $sample = '';
    private Server $server;
    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/sync_mcp_' . bin2hex(random_bytes(4));
        mkdir($this->root);
        $this->sample = $this->root . '/sample.csv';
        copy(self::SAMPLE, $this->sample);

        $this->server = new Server(new ImportTools(
            fn (): \PDO => $this->pdo,
            $this->root,
            new ImportLog($this->root . '/imports.jsonl'),
        ));
    }

    protected function tearDown(): void
    {
        TempDirectory::remove($this->root);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function rpc(string $method, array $params = []): array
    {
        $line = json_encode(['jsonrpc' => '2.0', 'id' => $this->nextId++, 'method' => $method, 'params' => $params]);
        $response = $this->server->handle((string) $line);
        self::assertNotNull($response);

        return json_decode($response, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{bool, array<string, mixed>} isError and the decoded tool answer
     */
    private function tool(string $name, array $arguments): array
    {
        $response = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments]);
        self::assertSame('text', $response['result']['content'][0]['type']);

        return [$response['result']['isError'], json_decode($response['result']['content'][0]['text'], true)];
    }

    private function preview(?string $file = null): string
    {
        [$isError, $data] = $this->tool('preview_import', ['file' => $file ?? $this->sample]);
        self::assertFalse($isError);

        return $data['token'];
    }

    public function testInitializeAnswersWithToolsCapabilityAndTheRequestedVersion(): void
    {
        $response = $this->rpc('initialize', ['protocolVersion' => '2025-03-26', 'capabilities' => new \stdClass()]);

        self::assertSame('2.0', $response['jsonrpc']);
        self::assertSame(1, $response['id']);
        self::assertSame('2025-03-26', $response['result']['protocolVersion']);
        self::assertSame('enrolment-sync', $response['result']['serverInfo']['name']);
        self::assertTrue(isset($response['result']['capabilities']['tools']));

        self::assertSame('2025-06-18', $this->rpc('initialize', ['protocolVersion' => '1999-01-01'])['result']['protocolVersion']);
    }

    public function testNotificationsGetNoAnswerAndPingIsAnswered(): void
    {
        self::assertNull($this->server->handle('{"jsonrpc":"2.0","method":"notifications/initialized"}'));
        self::assertSame([], $this->rpc('ping')['result']);
    }

    public function testToolsListNamesBothToolsAndTheirRequiredArguments(): void
    {
        $tools = $this->rpc('tools/list')['result']['tools'];

        self::assertSame(['preview_import', 'apply_import'], array_column($tools, 'name'));
        self::assertSame(['file'], $tools[0]['inputSchema']['required']);
        self::assertSame(['file', 'token'], $tools[1]['inputSchema']['required']);
    }

    public function testBadMessagesGetJsonRpcErrors(): void
    {
        self::assertSame(-32700, json_decode((string) $this->server->handle('{nope'), true)['error']['code']);
        self::assertSame(-32600, json_decode((string) $this->server->handle('[1,2]'), true)['error']['code']);
        self::assertSame(-32600, json_decode((string) $this->server->handle('{"id":1,"method":"ping"}'), true)['error']['code']);
        self::assertSame(-32601, $this->rpc('nothing/here')['error']['code']);
        self::assertSame(-32602, $this->rpc('tools/call', ['name' => 'delete_everything', 'arguments' => []])['error']['code']);
        self::assertSame(-32602, $this->rpc('tools/call', ['arguments' => []])['error']['code']);
    }

    public function testPreviewShowsTheSummaryAndTheRowsNeedingAttentionAndChangesNothing(): void
    {
        [$isError, $data] = $this->tool('preview_import', ['file' => $this->sample]);

        self::assertFalse($isError);
        self::assertSame(1, preg_match('/^[a-f0-9]{32}$/', $data['token']));
        self::assertSame(36, $data['summary']['rows']);
        self::assertSame(32, $data['summary']['actions']['create']);
        self::assertSame(4, $data['rows_needing_attention']);
        self::assertSame([5, 10, 15, 16], array_column($data['rows'], 'line'));
        self::assertSame(
            0,
            (int) $this->pdo->query("SELECT count(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = 'enrolments'")->fetchColumn()
        );
    }

    public function testApplyRefusesWithoutAValidToken(): void
    {
        $this->createTable();

        foreach ([['file' => $this->sample], ['file' => $this->sample, 'token' => ''], ['file' => $this->sample, 'token' => str_repeat('a', 32)]] as $arguments) {
            [$isError, $data] = $this->tool('apply_import', $arguments);

            self::assertTrue($isError);
            self::assertSame(0, $this->countRows());
            self::assertTrue(isset($data['error']));
        }

        [, $data] = $this->tool('apply_import', ['file' => $this->sample, 'token' => str_repeat('a', 32)]);
        self::assertStringContainsString('preview_import', $data['error']);
    }

    public function testATokenOnlyWorksForTheFileItWasIssuedFor(): void
    {
        $this->createTable();
        $other = $this->root . '/other.csv';
        copy(self::SAMPLE, $other);
        $token = $this->preview();

        [$isError, $data] = $this->tool('apply_import', ['file' => $other, 'token' => $token]);

        self::assertTrue($isError);
        self::assertStringContainsString('different file', $data['error']);
        self::assertSame(0, $this->countRows());
    }

    public function testAFileChangedAfterThePreviewIsRefused(): void
    {
        $this->createTable();
        $token = $this->preview();
        file_put_contents($this->sample, "extra,row\n", FILE_APPEND);

        [$isError, $data] = $this->tool('apply_import', ['file' => $this->sample, 'token' => $token]);

        self::assertTrue($isError);
        self::assertStringContainsString('changed after the preview', $data['error']);
        self::assertSame(0, $this->countRows());
    }

    public function testPreviewThenApplyImportsAndTheTokenWorksOnlyOnce(): void
    {
        $this->createTable();
        $token = $this->preview();

        [$isError, $data] = $this->tool('apply_import', ['file' => $this->sample, 'token' => $token]);

        self::assertFalse($isError);
        self::assertSame(36, $data['result']['rows']);
        self::assertSame(32, $data['result']['created']);
        self::assertSame(32, $this->countRows());

        [$isError, $again] = $this->tool('apply_import', ['file' => $this->sample, 'token' => $token]);
        self::assertTrue($isError);
        self::assertStringContainsString('already used', $again['error']);
    }

    public function testApplyBeforeTheTableExistsExplainsWhatToDoAndKeepsTheToken(): void
    {
        $token = $this->preview();

        [$isError, $data] = $this->tool('apply_import', ['file' => $this->sample, 'token' => $token]);
        self::assertTrue($isError);
        self::assertStringContainsString('create-schema', $data['error']);

        $this->createTable();
        [$isError] = $this->tool('apply_import', ['file' => $this->sample, 'token' => $token]);
        self::assertFalse($isError);
    }

    public function testFilesOutsideTheAllowedFolderAndMissingFilesAreRefused(): void
    {
        [$isError, $data] = $this->tool('preview_import', ['file' => self::SAMPLE]);
        self::assertTrue($isError);
        self::assertStringContainsString('outside the folder', $data['error']);

        [$isError, $data] = $this->tool('preview_import', ['file' => $this->root . '/../' . basename($this->root) . '/missing.csv']);
        self::assertTrue($isError);
        self::assertStringContainsString('not found', $data['error']);

        [$isError, $data] = $this->tool('preview_import', ['file' => '/etc/passwd']);
        self::assertTrue($isError);
        self::assertStringContainsString('outside the folder', $data['error']);

        [$isError] = $this->tool('preview_import', []);
        self::assertTrue($isError);
    }

    public function testABrokenCsvIsReportedAsAToolError(): void
    {
        $bad = $this->root . '/bad.csv';
        file_put_contents($bad, "email,first_name\na@b.c,Ann\n");

        [$isError, $data] = $this->tool('preview_import', ['file' => $bad]);

        self::assertTrue($isError);
        self::assertStringContainsString('Missing required column(s)', $data['error']);
    }

    public function testRunReadsLinesAndWritesOneAnswerLineEach(): void
    {
        $in = fopen('php://memory', 'w+b');
        fwrite($in, '{"jsonrpc":"2.0","id":1,"method":"ping"}' . "\n\n");
        fwrite($in, '{"jsonrpc":"2.0","method":"notifications/initialized"}' . "\n");
        fwrite($in, '{"jsonrpc":"2.0","id":"x","method":"tools/list"}' . "\n");
        rewind($in);
        $out = fopen('php://memory', 'w+b');

        $this->server->run($in, $out);

        rewind($out);
        $lines = explode("\n", trim((string) stream_get_contents($out)));
        self::assertCount(2, $lines);
        self::assertSame(1, json_decode($lines[0], true)['id']);
        self::assertSame('x', json_decode($lines[1], true)['id']);
    }
}
