<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use Closure;

final class Response
{
    /**
     * @param array<string, string> $headers
     * @param string|Closure(resource): void $body a closure writes the body to the stream it is given
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers = [],
        public readonly string|Closure $body = '',
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function json(int $status, array $data, array $headers = []): self
    {
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return new self($status, ['Content-Type' => 'application/json', ...$headers], (string) $json);
    }

    public function bodyAsString(): string
    {
        if (is_string($this->body)) {
            return $this->body;
        }

        $buffer = fopen('php://temp', 'w+b');
        ($this->body)($buffer);
        rewind($buffer);
        $text = (string) stream_get_contents($buffer);
        fclose($buffer);

        return $text;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("$name: $value");
        }

        if (is_string($this->body)) {
            echo $this->body;

            return;
        }

        $stream = fopen('php://output', 'wb');
        ($this->body)($stream);
        fclose($stream);
    }
}
