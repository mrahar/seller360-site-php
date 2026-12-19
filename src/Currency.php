<?php

declare(strict_types=1);

namespace Seller360Site;

/**
 * Converts rials (the API's unit) to the shop's own currency.
 */
final class Currency
{
    /** Divisor of each currency the API knows. */
    public const DIVISORS = [
        'IRR' => 1,
        'IRT' => 10,
        'IRHR' => 1000,
        'IRHT' => 10000,
    ];

    /**
     * Rials to the shop currency: IRR ×1, IRT ÷10, IRHR ÷1000, IRHT ÷10000.
     *
     * Integer division, rounding down: 12,345 rials is 1,234 toman (the
     * remaining 5 rials are dropped). Null stays null (a cleared price).
     *
     * @param int|null $rials    Amount in rials.
     * @param string   $currency IRR, IRT, IRHR or IRHT.
     * @return int|null
     * @throws \InvalidArgumentException For an unknown currency.
     */
    public static function toSite(?int $rials, string $currency): ?int
    {
        $code = strtoupper(trim($currency));
        if (!isset(self::DIVISORS[$code])) {
            throw new \InvalidArgumentException('Unknown currency: ' . $currency);
        }
        if ($rials === null) {
            return null;
        }
        return intdiv($rials, self::DIVISORS[$code]);
    }
}
