<?php

declare(strict_types=1);

namespace Seller360Site\Transport;

/**
 * An HTTP answer: status, headers (names in lower case) and raw body.
 */
final class Response
{
    /** @var int */
    private $status;

    /** @var array<string, string> */
    private $headers;

    /** @var string */
    private $body;

    /**
     * @param int                   $status  HTTP status.
     * @param array<string, string> $headers Header name => value (any case).
     * @param string                $body    Raw body.
     */
    public function __construct(int $status, array $headers, string $body)
    {
        $this->status = $status;
        $this->headers = [];
        foreach ($headers as $name => $value) {
            $this->headers[strtolower((string) $name)] = (string) $value;
        }
        $this->body = $body;
    }

    /**
     * HTTP status.
     *
     * @return int
     */
    public function getStatus(): int
    {
        return $this->status;
    }

    /**
     * All headers, names in lower case.
     *
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * One header by name (any case), or null when absent.
     *
     * @param string $name Header name.
     * @return string|null
     */
    public function getHeader(string $name): ?string
    {
        $key = strtolower($name);
        return isset($this->headers[$key]) ? $this->headers[$key] : null;
    }

    /**
     * Raw body.
     *
     * @return string
     */
    public function getBody(): string
    {
        return $this->body;
    }
}
