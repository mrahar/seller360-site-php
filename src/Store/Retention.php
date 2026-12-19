<?php

declare(strict_types=1);

namespace Seller360Site\Store;

/**
 * How long handled webhook event ids are kept: 7 days, at most 1000.
 *
 * @internal
 */
final class Retention
{
    /** Seconds an event id is kept. */
    public const SECONDS = 604800;

    /** Event ids kept at most. */
    public const LIMIT = 1000;

    /**
     * Drops ids older than 7 days, then keeps only the newest 1000.
     *
     * @param array<string, int> $seen Key => time seen, oldest first.
     * @param int                $now  Current unix time.
     * @return array<string, int>
     */
    public static function prune(array $seen, int $now): array
    {
        $cutoff = $now - self::SECONDS;
        $seen = array_filter($seen, static function (int $at) use ($cutoff): bool {
            return $at >= $cutoff;
        });
        if (count($seen) > self::LIMIT) {
            asort($seen);
            $seen = array_slice($seen, -self::LIMIT, null, true);
        }
        return $seen;
    }
}
