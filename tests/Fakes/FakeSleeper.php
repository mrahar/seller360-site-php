<?php

declare(strict_types=1);

/**
 * Records sleeps instead of waiting.
 */
final class FakeSleeper implements Seller360\Sleeper
{
    /** @var float[] */
    public $sleeps = [];

    /**
     * {@inheritdoc}
     */
    public function sleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
    }
}
