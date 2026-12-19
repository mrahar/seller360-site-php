<?php

declare(strict_types=1);

namespace Seller360Site;

/**
 * The default sleeper: really waits, with `usleep`.
 */
final class SystemSleeper implements Sleeper
{
    /**
     * {@inheritdoc}
     */
    public function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            usleep((int) round($seconds * 1000000));
        }
    }
}
