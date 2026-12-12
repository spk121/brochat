<?php

declare(strict_types=1);

namespace BroChat\Http;

final class Response
{
    /** @var (\Closure(): void)|null writes the body itself, for large files */
    private ?\Closure $stream = null;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $body = '',
        public int $status = 200,
        public array $headers = ['Content-Type' => 'text/html; charset=utf-8'],
    ) {}

    public static function redirect(string $location, int $status = 303): self
    {
        return new self('', $status, ['Location' => $location]);
    }

    /**
     * A response whose body is written by $stream when sent, instead of held in memory.
     *
     * @param \Closure(): void $stream
     */
    public function withStream(\Closure $stream): self
    {
        $clone = clone $this;
        $clone->stream = $stream;

        return $clone;
    }

    /** For tests: run the stream and return what it wrote. */
    public function streamedBody(): string
    {
        if ($this->stream === null) {
            return $this->body;
        }
        ob_start();
        ($this->stream)();

        return (string) ob_get_clean();
    }

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[$name] = $value;

        return $clone;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        if ($this->stream === null) {
            echo $this->body;

            return;
        }
        // A long download mustn't hold the session lock, or every other page waits for it.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        ($this->stream)();
    }
}
