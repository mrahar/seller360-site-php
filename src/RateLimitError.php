<?php

declare(strict_types=1);

namespace Seller360Site;

/**
 * HTTP 429 that still failed after every retry.
 */
class RateLimitError extends ApiError
{
    /** @var float|null */
    private $retryAfter;

    /**
     * @param string               $code       Error code (usually `rate_limited`).
     * @param string               $message    Persian message as sent.
     * @param int                  $status     HTTP status (429).
     * @param string               $requestId  Server request id.
     * @param array<string, mixed> $context    Error context.
     * @param string|null          $detail     Extra detail.
     * @param string               $docUrl     Documentation link.
     * @param float|null           $retryAfter Seconds the server asked to wait.
     */
    public function __construct(
        string $code,
        string $message,
        int $status,
        string $requestId = '',
        array $context = [],
        ?string $detail = null,
        string $docUrl = '',
        ?float $retryAfter = null
    ) {
        parent::__construct($code, $message, $status, $requestId, $context, $detail, $docUrl);
        $this->retryAfter = $retryAfter;
    }

    /**
     * Seconds the server asked to wait (`Retry-After`), or null when absent.
     *
     * @return float|null
     */
    public function getRetryAfter(): ?float
    {
        return $this->retryAfter;
    }
}
