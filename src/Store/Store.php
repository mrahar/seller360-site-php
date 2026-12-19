<?php

declare(strict_types=1);

namespace Seller360Site\Store;

/**
 * State the site keeps for the integration: the last applied version of
 * each row's stock and price (`stock:<row>`, `price:<row>`), the recovery
 * cursor (`last_notice`, moved only by `Site::recover()`), finished order
 * commands (`command_done:<id>`) and the webhook event ids already handled.
 *
 * Write your own on the shop's database by implementing this interface;
 * `lock()` must exclude other processes (other PHP-FPM workers, cron) and
 * must allow a different key to be locked inside `$fn` (the webhook lock
 * `event:<id>` holds `stock:<row>`, `price:<row>` or `command:<id>`).
 */
interface Store
{
    /**
     * The integer stored under a key, or null when there is none.
     *
     * @param string $key Key.
     * @return int|null
     */
    public function get(string $key): ?int;

    /**
     * Stores an integer under a key.
     *
     * @param string $key   Key.
     * @param int    $value Value.
     * @return void
     */
    public function set(string $key, int $value): void;

    /**
     * Runs `$fn` while holding an exclusive lock on `$key`, across processes.
     *
     * @param string   $key Lock name.
     * @param callable $fn  Work to do under the lock.
     * @return mixed Whatever `$fn` returns.
     */
    public function lock(string $key, callable $fn);

    /**
     * Whether a webhook event id was already handled.
     *
     * @param string $eventId Event id (`evt_...`).
     * @return bool
     */
    public function seen(string $eventId): bool;

    /**
     * Records a webhook event id as handled (kept 7 days, or the last 1000).
     *
     * @param string $eventId Event id (`evt_...`).
     * @return void
     */
    public function markSeen(string $eventId): void;
}
