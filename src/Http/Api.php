<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use Closure;
use EnrolmentSync\Import\Action;
use EnrolmentSync\Import\CsvException;
use EnrolmentSync\Import\CsvReader;
use EnrolmentSync\Import\ImportApplier;
use EnrolmentSync\Import\ImportBusyException;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\ImportLog;
use EnrolmentSync\Import\ImportPlanner;
use EnrolmentSync\Import\PreviewSummary;
use EnrolmentSync\Import\Reason;
use EnrolmentSync\Import\RejectsExporter;
use PDO;
use PDOException;

final class Api
{
    private const TOKEN = '[a-f0-9]{32}';
    private const MAX_PER_PAGE = 500;

    /** @param Closure(): PDO $connect */
    public function __construct(
        private readonly Closure $connect,
        private readonly string $uploadDirectory,
        private readonly ?ImportLog $log = null,
    ) {
    }

    public function handle(Request $request): Response
    {
        try {
            return $this->route($request);
        } catch (ApiException $e) {
            return $this->error($e->status, $e->errorCode, $e->getMessage(), $e->headers);
        } catch (ImportBusyException $e) {
            return $this->error(409, 'import_busy', $e->getMessage());
        } catch (CsvException $e) {
            return $this->error(422, 'invalid_csv', $e->getMessage());
        } catch (ImportException $e) {
            return $this->error(503, 'not_ready', $e->getMessage());
        } catch (PDOException $e) {
            error_log('Database error: ' . $e->getMessage());

            return $this->error(500, 'database_error', 'A database error occurred. Nothing was changed.');
        } catch (\Throwable $e) {
            error_log('Unexpected error: ' . $e->getMessage());

            return $this->error(500, 'internal_error', 'Something went wrong on the server.');
        }
    }

    private function route(Request $request): Response
    {
        $path = rtrim($request->path, '/');

        if ($path === '/api/health') {
            return $this->allow($request, 'GET') ?? Response::json(200, ['status' => 'ok']);
        }
        if ($path === '/api/imports') {
            return $this->allow($request, 'POST') ?? $this->upload($request);
        }
        if (preg_match('#^/api/imports/(' . self::TOKEN . ')/(rows|apply|rejects\.csv)$#', $path, $m) === 1) {
            return match ($m[2]) {
                'rows' => $this->allow($request, 'GET') ?? $this->rows($request, $m[1]),
                'apply' => $this->allow($request, 'POST') ?? $this->apply($m[1]),
                default => $this->allow($request, 'GET') ?? $this->rejects($m[1]),
            };
        }

        throw new ApiException(404, 'not_found', 'No such endpoint.');
    }

    private function allow(Request $request, string $method): ?Response
    {
        if ($request->method === $method) {
            return null;
        }

        throw new ApiException(405, 'method_not_allowed', "Use $method for this endpoint.", ['Allow' => $method]);
    }

    private function upload(Request $request): Response
    {
        $file = $request->file;

        if ($file === null) {
            throw new ApiException(400, 'file_missing', 'Send the CSV file as a multipart form field named "file".');
        }
        if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new ApiException(413, 'file_too_large', 'The file is larger than the server accepts.');
        }
        if ($file['error'] === UPLOAD_ERR_NO_FILE) {
            throw new ApiException(400, 'file_missing', 'No file was uploaded.');
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new ApiException(400, 'upload_failed', 'The upload did not complete. Please try again.');
        }
        if ($file['size'] === 0) {
            throw new ApiException(422, 'empty_file', 'The file is empty.');
        }

        $token = bin2hex(random_bytes(16));
        $stored = $this->store($file['tmp_name'], $token);

        try {
            $unknown = array_values(array_diff((new CsvReader($stored))->unknownColumns(), ['notes']));
            $summary = PreviewSummary::fromPlan(ImportPlanner::forConnection(($this->connect)())->plan($stored));
        } catch (\Throwable $e) {
            unlink($stored);

            throw $e;
        }

        return Response::json(201, [
            'token' => $token,
            'file_name' => preg_replace('/[\x00-\x1f\x7f]/', '', basename($file['name'])),
            'unknown_columns' => $unknown,
            'summary' => $summary->toArray(),
        ]);
    }

    private function rows(Request $request, string $token): Response
    {
        $path = $this->storedFile($token);
        $action = $this->filter($request, 'action', array_map(static fn (Action $a): string => $a->value, Action::cases()));
        $reason = $this->filter($request, 'reason', array_map(static fn (Reason $r): string => $r->value, Reason::cases()));
        $page = $this->number($request, 'page', 1, 1, PHP_INT_MAX);
        $perPage = $this->number($request, 'per_page', 100, 1, self::MAX_PER_PAGE);

        $first = ($page - 1) * $perPage;
        $total = 0;
        $rows = [];

        foreach (ImportPlanner::forConnection(($this->connect)())->plan($path) as $planned) {
            $outcome = $planned->outcome;
            if (($action !== null && $outcome->action->value !== $action)
                || ($reason !== null && $outcome->reason->value !== $reason)) {
                continue;
            }
            if ($total >= $first && count($rows) < $perPage) {
                $rows[] = [
                    'line' => $outcome->line,
                    'action' => $outcome->action->value,
                    'reason' => $outcome->reason->value,
                    'message' => $outcome->message,
                ];
            }
            $total++;
        }

        return Response::json(200, ['rows' => $rows, 'page' => $page, 'per_page' => $perPage, 'total' => $total]);
    }

    private function apply(string $token): Response
    {
        $path = $this->storedFile($token);
        $result = (new ImportApplier(($this->connect)(), $this->log ?? ImportLog::fromEnvironment()))->apply($path);

        return Response::json(200, ['result' => $result->toArray()]);
    }

    private function rejects(string $token): Response
    {
        $path = $this->storedFile($token);
        $exporter = new RejectsExporter(ImportPlanner::forConnection(($this->connect)()));

        return new Response(200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="rejects.csv"',
        ], static function ($stream) use ($exporter, $path): void {
            $exporter->write($path, $stream);
        });
    }

    private function store(string $temporary, string $token): string
    {
        if (!is_dir($this->uploadDirectory) && !@mkdir($this->uploadDirectory, 0775, true) && !is_dir($this->uploadDirectory)) {
            throw new \RuntimeException('Cannot create the upload directory.');
        }

        $target = $this->uploadDirectory . "/$token.csv";
        if (!@rename($temporary, $target) && !copy($temporary, $target)) {
            throw new \RuntimeException('Cannot store the uploaded file.');
        }

        return $target;
    }

    private function storedFile(string $token): string
    {
        $path = $this->uploadDirectory . "/$token.csv";
        if (!is_file($path)) {
            throw new ApiException(404, 'unknown_import', 'No uploaded file for this token. Upload the file again.');
        }

        return $path;
    }

    /** @param list<string> $allowed */
    private function filter(Request $request, string $name, array $allowed): ?string
    {
        $value = $request->query[$name] ?? '';
        if ($value === '') {
            return null;
        }
        if (!in_array($value, $allowed, true)) {
            throw new ApiException(400, 'bad_parameter', "Invalid $name \"$value\". Use one of: " . implode(', ', $allowed));
        }

        return $value;
    }

    private function number(Request $request, string $name, int $default, int $min, int $max): int
    {
        $value = $request->query[$name] ?? '';
        if ($value === '') {
            return $default;
        }
        if (!ctype_digit($value) || (int) $value < $min || (int) $value > $max) {
            throw new ApiException(400, 'bad_parameter', "Parameter $name must be a whole number from $min" . ($max < PHP_INT_MAX ? " to $max" : ' up') . '.');
        }

        return (int) $value;
    }

    /** @param array<string, string> $headers */
    private function error(int $status, string $code, string $message, array $headers = []): Response
    {
        return Response::json($status, ['error' => ['code' => $code, 'message' => $message]], $headers);
    }
}
