<?php

declare(strict_types=1);

namespace Seller360Site;

/**
 * Webhook signature checking.
 *
 * Header `S360-Signature: t=<unix>,v1=<hex>[,v1=<hex>]`; each `v1` is
 * HMAC-SHA256 of `t + "." + rawBody` with the webhook signing secret. Two
 * `v1` values arrive while the secret is being rotated; one match is enough.
 */
final class Webhook
{
    /** Header name. */
    public const HEADER = 'S360-Signature';

    /** Default tolerance between `t` and now, in seconds. */
    public const TOLERANCE = 300;

    /**
     * The expected `v1` value for a body.
     *
     * @param string $secret    Webhook signing secret.
     * @param int    $timestamp The header's `t`.
     * @param string $rawBody   Raw request body, byte for byte.
     * @return string Lower-case hex.
     */
    public static function sign(string $secret, int $timestamp, string $rawBody): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
    }

    /**
     * Splits the header into its timestamp and all of its `v1` values.
     *
     * @param string $header Raw header value.
     * @return array{t: int|null, v1: string[]}
     */
    public static function parseHeader(string $header): array
    {
        $out = ['t' => null, 'v1' => []];
        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) !== 2) {
                continue;
            }
            $name = trim($pair[0]);
            $value = trim($pair[1]);
            if ($name === 't' && $value !== '' && ctype_digit($value)) {
                $out['t'] = (int) $value;
            } elseif ($name === 'v1' && $value !== '') {
                $out['v1'][] = strtolower($value);
            }
        }
        return $out;
    }

    /**
     * Verifies a delivery, or throws.
     *
     * @param string   $rawBody   Raw request body (read `php://input`, never re-encode).
     * @param string   $header    The `S360-Signature` header.
     * @param string   $secret    Webhook signing secret.
     * @param int      $tolerance Allowed distance between `t` and now, in seconds.
     * @param int|null $now       Current unix time (tests); null for `time()`.
     * @return void
     * @throws SignatureError When the signature does not verify.
     */
    public static function verify(string $rawBody, string $header, string $secret, int $tolerance = self::TOLERANCE, ?int $now = null): void
    {
        if ($secret === '') {
            throw new SignatureError('The webhook secret is empty.');
        }
        if (trim($header) === '') {
            throw new SignatureError('The S360-Signature header is missing.');
        }
        $parsed = self::parseHeader($header);
        if ($parsed['t'] === null || !$parsed['v1']) {
            throw new SignatureError('The S360-Signature header is malformed.');
        }
        $now = $now === null ? time() : $now;
        if (abs($now - $parsed['t']) > $tolerance) {
            throw new SignatureError('The webhook timestamp is outside the tolerance.');
        }
        $expected = self::sign($secret, $parsed['t'], $rawBody);
        $match = false;
        foreach ($parsed['v1'] as $candidate) {
            // Compare every value (no early exit) in constant time.
            if (hash_equals($expected, $candidate)) {
                $match = true;
            }
        }
        if (!$match) {
            throw new SignatureError('The webhook signature does not match.');
        }
    }

    /**
     * Whether a delivery verifies (no exception).
     *
     * @param string   $rawBody   Raw request body.
     * @param string   $header    The `S360-Signature` header.
     * @param string   $secret    Webhook signing secret.
     * @param int      $tolerance Allowed distance in seconds.
     * @param int|null $now       Current unix time (tests).
     * @return bool
     */
    public static function isValid(string $rawBody, string $header, string $secret, int $tolerance = self::TOLERANCE, ?int $now = null): bool
    {
        try {
            self::verify($rawBody, $header, $secret, $tolerance, $now);
            return true;
        } catch (SignatureError $error) {
            return false;
        }
    }
}
