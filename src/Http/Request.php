<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final class Request
{
    /**
     * @param array<string, string> $query
     * @param array{name: string, tmp_name: string, error: int, size: int}|null $file
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly ?array $file = null,
    ) {
    }

    public static function fromGlobals(): self
    {
        $upload = $_FILES['file'] ?? null;
        $file = null;

        if (is_array($upload) && is_string($upload['tmp_name'] ?? null)
            && ($upload['error'] !== UPLOAD_ERR_OK || is_uploaded_file($upload['tmp_name']))) {
            $file = [
                'name' => (string) $upload['name'],
                'tmp_name' => $upload['tmp_name'],
                'error' => (int) $upload['error'],
                'size' => (int) $upload['size'],
            ];
        }

        $query = array_filter($_GET, 'is_string');

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/'),
            $query,
            $file,
        );
    }
}
