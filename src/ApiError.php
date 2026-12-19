<?php

declare(strict_types=1);

namespace Seller360Site;

/**
 * An error answer of the Seller 360 API (`{"status":"error","error":{...}}`).
 *
 * `getMessage()` is the formal Persian message exactly as the server sent it,
 * and `getCode()` is the error code string (for example `short`, `key_reused`),
 * the same way `PDOException::getCode()` returns a string.
 */
class ApiError extends Seller360Error
{
    /** @var int */
    private $status;

    /** @var string */
    private $requestId;

    /** @var string */
    private $docUrl;

    /** @var array<string, mixed> */
    private $context;

    /** @var string|null */
    private $detail;

    /**
     * Builds the error from the decoded `error` object of an answer.
     *
     * @param string               $code      Error code, such as `short`.
     * @param string               $message   Persian message as sent by the server.
     * @param int                  $status    HTTP status of the answer.
     * @param string               $requestId The server's request id, for support.
     * @param array<string, mixed> $context   Details of the refusal (may be empty).
     * @param string|null          $detail    Extra detail, when the server gave one.
     * @param string               $docUrl    Documentation link of the code.
     */
    public function __construct(
        string $code,
        string $message,
        int $status,
        string $requestId = '',
        array $context = [],
        ?string $detail = null,
        string $docUrl = ''
    ) {
        parent::__construct($message);
        // Exception::$code is untyped; a string code mirrors PDOException.
        $this->code = $code;
        $this->status = $status;
        $this->requestId = $requestId;
        $this->context = $context;
        $this->detail = $detail;
        $this->docUrl = $docUrl;
    }

    /**
     * Builds the right subclass for an error answer.
     *
     * @param int                  $status  HTTP status.
     * @param array<string, mixed> $error   The decoded `error` object.
     * @param float|null           $retryAfter Seconds from `Retry-After`, if any.
     * @return ApiError
     */
    public static function fromAnswer(int $status, array $error, ?float $retryAfter = null): ApiError
    {
        $code = isset($error['code']) ? (string) $error['code'] : 'unknown_error';
        $message = isset($error['message']) ? (string) $error['message'] : '';
        $requestId = isset($error['request_id']) ? (string) $error['request_id'] : '';
        $context = isset($error['context']) && is_array($error['context']) ? $error['context'] : [];
        $detail = isset($error['detail']) ? (string) $error['detail'] : null;
        $docUrl = isset($error['doc_url']) ? (string) $error['doc_url'] : '';

        if ($code === 'short') {
            return new ShortError($code, $message, $status, $requestId, $context, $detail, $docUrl);
        }
        if ($status === 429) {
            return new RateLimitError($code, $message, $status, $requestId, $context, $detail, $docUrl, $retryAfter);
        }
        if ($status === 401 || $status === 403) {
            return new AuthenticationError($code, $message, $status, $requestId, $context, $detail, $docUrl);
        }
        return new ApiError($code, $message, $status, $requestId, $context, $detail, $docUrl);
    }

    /**
     * The error code (for example `short`); same value as `getCode()`.
     *
     * @return string
     */
    public function getErrorCode(): string
    {
        return (string) $this->code;
    }

    /**
     * The HTTP status of the answer.
     *
     * @return int
     */
    public function getStatus(): int
    {
        return $this->status;
    }

    /**
     * The server's request id; quote it when contacting support.
     *
     * @return string
     */
    public function getRequestId(): string
    {
        return $this->requestId;
    }

    /**
     * The documentation link of this error code.
     *
     * @return string
     */
    public function getDocUrl(): string
    {
        return $this->docUrl;
    }

    /**
     * Details of the refusal (for example `lines` in a `short` error).
     *
     * @return array<string, mixed>
     */
    public function getContext(): array
    {
        return $this->context;
    }

    /**
     * Extra detail text, when the server gave one.
     *
     * @return string|null
     */
    public function getDetail(): ?string
    {
        return $this->detail;
    }
}
