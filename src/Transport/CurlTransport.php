<?php

declare(strict_types=1);

namespace Seller360Site\Transport;

use Seller360Site\TransportError;

/**
 * The default transport, built on ext-curl.
 */
final class CurlTransport implements Transport
{
    /**
     * {@inheritdoc}
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): Response
    {
        if (!function_exists('curl_init')) {
            throw new TransportError('The curl extension is required (ext-curl).');
        }
        $handle = curl_init();
        if ($handle === false) {
            throw new TransportError('Could not start a curl handle.');
        }

        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $received = [];
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => (int) min($timeout * 1000, 10000),
            CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$received): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($handle, $options);

        $answer = curl_exec($handle);
        if ($answer === false) {
            $error = curl_error($handle);
            $errno = curl_errno($handle);
            if (PHP_VERSION_ID < 80000) {
                curl_close($handle);
            }
            throw new TransportError('Network error (' . $errno . '): ' . $error);
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if (PHP_VERSION_ID < 80000) {
            curl_close($handle);
        }
        return new Response($status, $received, (string) $answer);
    }
}
