<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Http;

use EnrolmentSync\Database\ImportLock;
use EnrolmentSync\Http\Api;
use EnrolmentSync\Http\Request;
use EnrolmentSync\Http\Response;
use EnrolmentSync\Import\ImportLog;
use EnrolmentSync\Tests\DatabaseTestCase;
use EnrolmentSync\Tests\TempDirectory;

final class ApiTest extends DatabaseTestCase
{
    private const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';
    private const SAMPLE = __DIR__ . '/../../sample/enrolments_sample.csv';

    private string $directory = '';
    private ?Api $api = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/sync_api_' . bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        TempDirectory::remove($this->directory);
        parent::tearDown();
    }

    private function api(): Api
    {
        return $this->api ??= new Api(
            fn (): \PDO => $this->pdo,
            $this->directory . '/uploads',
            new ImportLog($this->directory . '/imports.jsonl'),
        );
    }

    /** @param array<string, string> $query */
    private function call(string $method, string $path, array $query = [], ?array $file = null): Response
    {
        return $this->api()->handle(new Request($method, $path, $query, $file));
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        return json_decode($response->bodyAsString(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $rows */
    private function csv(array $rows, string $header = self::HEADER): string
    {
        $path = $this->directory . '/' . bin2hex(random_bytes(4)) . '.csv';
        file_put_contents($path, $header . "\n" . implode("\n", $rows) . "\n");

        return $path;
    }

    /** The API moves the file it is given, so every upload gets its own copy. */
    private function upload(string $source, string $name = 'my file.csv'): Response
    {
        $copy = $this->directory . '/upload_' . bin2hex(random_bytes(4));
        copy($source, $copy);

        return $this->call('POST', '/api/imports', [], [
            'name' => $name,
            'tmp_name' => $copy,
            'error' => UPLOAD_ERR_OK,
            'size' => (int) filesize($copy),
        ]);
    }

    private function token(string $source = self::SAMPLE): string
    {
        $response = $this->upload($source);
        self::assertSame(201, $response->status);

        return self::data($response)['token'];
    }

    private static function row(string $email, string $updated = '2026-02-10T08:00:00', string $role = 'student'): string
    {
        return "$email,Ann,Lee,CS101,$role,2026-03-11T09:00:00,2026-11-11T17:00:00,active,$updated";
    }

    public function testUploadingGivesATokenAndASummaryAndWritesNothing(): void
    {
        $response = $this->upload(self::SAMPLE, "dir/../my\nfile.csv");
        $data = self::data($response);

        self::assertSame(201, $response->status);
        self::assertSame(1, preg_match('/^[a-f0-9]{32}$/', $data['token']));
        self::assertSame('myfile.csv', $data['file_name']);
        self::assertSame([], $data['unknown_columns']);
        self::assertSame(36, $data['summary']['rows']);
        self::assertSame(32, $data['summary']['actions']['create']);
        self::assertSame(2, $data['summary']['actions']['skip']);
        self::assertSame(2, $data['summary']['actions']['conflict']);
        self::assertSame(1, $data['summary']['reasons']['invalid_email']);
        self::assertSame(2, $data['summary']['reasons']['role_conflict_in_file']);
        self::assertTrue(is_file($this->directory . '/uploads/' . $data['token'] . '.csv'));
        self::assertSame(
            0,
            (int) $this->pdo->query("SELECT count(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = 'enrolments'")->fetchColumn()
        );
    }

    public function testUnknownColumnsAreReportedButNotNotes(): void
    {
        $file = $this->csv([self::row('a@example.com') . ',hi,x'], self::HEADER . ',notes,Dept Code');

        self::assertSame(['dept_code'], self::data($this->upload($file))['unknown_columns']);
    }

    public function testRowsArePagedAndKeepFileOrder(): void
    {
        $token = $this->token();

        $all = self::data($this->call('GET', "/api/imports/$token/rows"));
        self::assertSame(36, $all['total']);
        self::assertCount(36, $all['rows']);
        self::assertSame(['line', 'action', 'reason', 'message'], array_keys($all['rows'][0]));

        $page = self::data($this->call('GET', "/api/imports/$token/rows", ['page' => '2', 'per_page' => '10']));
        self::assertSame(36, $page['total']);
        self::assertSame(range(11, 20), array_column($page['rows'], 'line'));

        $last = self::data($this->call('GET', "/api/imports/$token/rows", ['page' => '4', 'per_page' => '10']));
        self::assertSame(range(31, 36), array_column($last['rows'], 'line'));
    }

    public function testRowsCanBeFilteredByActionAndReason(): void
    {
        $token = $this->token();

        $skipped = self::data($this->call('GET', "/api/imports/$token/rows", ['action' => 'skip']));
        self::assertSame(2, $skipped['total']);
        self::assertSame([5, 10], array_column($skipped['rows'], 'line'));

        $byReason = self::data($this->call('GET', "/api/imports/$token/rows", ['reason' => 'missing_field']));
        self::assertSame([10], array_column($byReason['rows'], 'line'));

        $both = self::data($this->call('GET', "/api/imports/$token/rows", ['action' => 'conflict', 'reason' => 'invalid_email']));
        self::assertSame(0, $both['total']);
        self::assertSame([], $both['rows']);
    }

    public function testBadFilterAndPagingValuesAreRejected(): void
    {
        $token = $this->token();

        foreach ([['action' => 'delete'], ['reason' => 'nope'], ['page' => '0'], ['page' => 'x'], ['per_page' => '0'], ['per_page' => '501']] as $query) {
            $response = $this->call('GET', "/api/imports/$token/rows", $query);
            self::assertSame(400, $response->status, json_encode($query));
            self::assertSame('bad_parameter', self::data($response)['error']['code']);
        }
    }

    public function testApplyWritesTheRowsAndASecondApplyChangesNothing(): void
    {
        $token = $this->token();
        $this->createTable();

        $first = self::data($this->call('POST', "/api/imports/$token/apply"));
        self::assertSame(36, $first['result']['rows']);
        self::assertSame(32, $first['result']['created']);
        self::assertSame(32, $this->countRows());

        $second = self::data($this->call('POST', "/api/imports/$token/apply"));
        self::assertSame(0, $second['result']['created']);
        self::assertSame(32, $second['result']['unchanged']);
        self::assertSame(32, $this->countRows());
    }

    public function testApplyBeforeTheTableExistsExplainsWhatToDo(): void
    {
        $token = $this->token();

        $response = $this->call('POST', "/api/imports/$token/apply");

        self::assertSame(503, $response->status);
        self::assertStringContainsString('create-schema', self::data($response)['error']['message']);
    }

    public function testApplyWhileAnotherImportRunsIsAConflict(): void
    {
        $token = $this->token();
        $this->createTable();
        $other = $this->newConnection();
        $other->beginTransaction();
        $other->query('SELECT pg_advisory_xact_lock(' . ImportLock::KEY . ')');

        $response = $this->call('POST', "/api/imports/$token/apply");

        self::assertSame(409, $response->status);
        self::assertSame('import_busy', self::data($response)['error']['code']);
        self::assertSame(0, $this->countRows());

        $other->rollBack();
    }

    public function testRejectsCsvHoldsOnlyRowsThatNeedFixing(): void
    {
        $file = $this->csv([
            self::row('good@example.com'),
            self::row('twice@example.com', '2026-02-10T08:00:00'),
            self::row('twice@example.com', '2026-02-05T08:00:00'),
            self::row('same@example.com', '2026-02-10T08:00:00'),
            self::row('same@example.com', '2026-02-10T08:00:00'),
            self::row('broken@@example.com'),
            self::row('mixed@example.com', role: 'student'),
            self::row('mixed@example.com', role: 'teacher'),
        ]);
        $token = $this->token($file);

        $response = $this->call('GET', "/api/imports/$token/rejects.csv");
        $lines = array_map(static fn (string $l): array => str_getcsv($l, ',', '"', ''), explode("\n", trim($response->bodyAsString())));

        self::assertSame(200, $response->status);
        self::assertSame('text/csv; charset=utf-8', $response->headers['Content-Type']);
        self::assertSame('attachment; filename="rejects.csv"', $response->headers['Content-Disposition']);
        self::assertSame(['line', 'email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at', 'reject_reason', 'reject_message'], $lines[0]);
        self::assertSame(['5', '6', '7', '8'], array_column(array_slice($lines, 1), 0));
        self::assertSame(['duplicate_in_file', 'invalid_email', 'role_conflict_in_file', 'role_conflict_in_file'], array_column(array_slice($lines, 1), 10));
        self::assertSame('broken@@example.com', $lines[2][1]);
    }

    public function testRejectsCsvOfACleanFileHasOnlyTheHeader(): void
    {
        $token = $this->token($this->csv([self::row('a@example.com')]));

        $lines = explode("\n", trim($this->call('GET', "/api/imports/$token/rejects.csv")->bodyAsString()));

        self::assertCount(1, $lines);
        self::assertStringContainsString('reject_reason', $lines[0]);
    }

    public function testBadUploadsAreRefusedAndLeaveNothingBehind(): void
    {
        $noColumns = $this->csv(['a@example.com,Ann'], 'email,first_name');
        $copy = $this->directory . '/copy.csv';
        copy($noColumns, $copy);

        $response = $this->call('POST', '/api/imports', [], ['name' => 'x.csv', 'tmp_name' => $copy, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($copy)]);
        self::assertSame(422, $response->status);
        self::assertSame('invalid_csv', self::data($response)['error']['code']);
        self::assertStringContainsString('Missing required column(s)', self::data($response)['error']['message']);

        $empty = $this->directory . '/empty.csv';
        touch($empty);
        $response = $this->call('POST', '/api/imports', [], ['name' => 'x.csv', 'tmp_name' => $empty, 'error' => UPLOAD_ERR_OK, 'size' => 0]);
        self::assertSame(422, $response->status);
        self::assertSame('empty_file', self::data($response)['error']['code']);

        $response = $this->call('POST', '/api/imports', [], ['name' => 'x.csv', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0]);
        self::assertSame(413, $response->status);

        $response = $this->call('POST', '/api/imports');
        self::assertSame(400, $response->status);
        self::assertSame('file_missing', self::data($response)['error']['code']);

        self::assertSame([], glob($this->directory . '/uploads/*') ?: []);
    }

    public function testADatabaseFailureDuringUploadIsReportedAndTheFileIsRemoved(): void
    {
        $this->api = new Api(
            static function (): \PDO {
                throw new \PDOException('SQLSTATE[08006] secret host details');
            },
            $this->directory . '/uploads',
        );

        $previous = ini_set('error_log', '/dev/null');
        $response = $this->upload(self::SAMPLE);
        ini_set('error_log', (string) $previous);

        self::assertSame(500, $response->status);
        self::assertSame('database_error', self::data($response)['error']['code']);
        self::assertFalse(str_contains($response->bodyAsString(), 'secret'));
        self::assertSame([], glob($this->directory . '/uploads/*') ?: []);
    }

    public function testUnknownTokensAndBadTokensAreNotFound(): void
    {
        foreach (['0123456789abcdef0123456789abcdef', '..%2f..%2fetc', 'XYZ'] as $token) {
            $response = $this->call('GET', "/api/imports/$token/rows");
            self::assertSame(404, $response->status, $token);
        }

        $response = $this->call('POST', '/api/imports/0123456789abcdef0123456789abcdef/apply');
        self::assertSame('unknown_import', self::data($response)['error']['code']);
    }

    public function testUnknownRoutesAndWrongMethodsAreExplained(): void
    {
        self::assertSame(404, $this->call('GET', '/nope')->status);

        $response = $this->call('GET', '/api/imports');
        self::assertSame(405, $response->status);
        self::assertSame('POST', $response->headers['Allow']);

        $token = $this->token();
        self::assertSame(405, $this->call('GET', "/api/imports/$token/apply")->status);
        self::assertSame(405, $this->call('POST', "/api/imports/$token/rows")->status);
    }

    public function testHealth(): void
    {
        self::assertSame(['status' => 'ok'], self::data($this->call('GET', '/api/health')));
    }
}
