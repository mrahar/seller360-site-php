<?php

declare(strict_types=1);

namespace Seller360Site;

/**
 * Waits between retries. Tests inject a fake one that only records.
 */
interface Sleeper
{
    /**
     * Waits for the given number of seconds.
     *
     * @param float $seconds Seconds (fractions allowed).
     * @return void
     */
    public function sleep(float $seconds): void;
}
