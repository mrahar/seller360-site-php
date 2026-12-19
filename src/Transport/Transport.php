<?php

declare(strict_types=1);

namespace Seller360Site\Transport;

use Seller360Site\TransportError;

/**
 * Sends one HTTP request. Every network call of the library goes through
 * one transport, so tests (and unusual hosts) can replace it.
 */
interface Transport
{
    /**
     * Sends a request and returns the answer, whatever its status.
     *
     * @param string                $method  HTTP method, upper case.
     * @param string                $url     Full URL, query included.
     * @param array<string, string> $headers Header name => value.
     * @param string|null           $body    Raw request body, or null for none.
     * @param float                 $timeout Seconds before giving up.
     * @return Response
     * @throws TransportError On a network failure or timeout (no answer at all).
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response;
}
