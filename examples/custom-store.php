<?php

/**
 * Writing your own Store on the shop's database, here with WordPress's
 * `$wpdb` (MySQL `GET_LOCK` as the cross-process lock).
 */

declare(strict_types=1);

use Seller360Site\Store\Store;

/**
 * Seller 360 state in a WordPress table.
 */
final class WpdbStore implements Store
{
    /** @var wpdb */
    private $db;

    /** @var string */
    private $table;

    /**
     * @param wpdb $db WordPress database.
     */
    public function __construct($db)
    {
        $this->db = $db;
        $this->table = $db->prefix . 's360_state';
        $db->query("CREATE TABLE IF NOT EXISTS {$this->table} (k VARCHAR(191) NOT NULL PRIMARY KEY, v BIGINT NOT NULL)");
    }

    /**
     * {@inheritdoc}
     */
    public function get(string $key): ?int
    {
        $value = $this->db->get_var($this->db->prepare("SELECT v FROM {$this->table} WHERE k = %s", $key));
        return $value === null ? null : (int) $value;
    }

    /**
     * {@inheritdoc}
     */
    public function set(string $key, int $value): void
    {
        $this->db->query($this->db->prepare("REPLACE INTO {$this->table} (k, v) VALUES (%s, %d)", $key, $value));
    }

    /**
     * {@inheritdoc}
     */
    public function lock(string $key, callable $fn)
    {
        $name = 's360_' . sha1($key);
        $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 30)', $name));
        try {
            return $fn();
        } finally {
            $this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    /**
     * {@inheritdoc}
     */
    public function seen(string $eventId): bool
    {
        return $this->get('event:' . $eventId) !== null;
    }

    /**
     * {@inheritdoc}
     */
    public function markSeen(string $eventId): void
    {
        $this->set('event:' . $eventId, time());
        $this->db->query($this->db->prepare(
            "DELETE FROM {$this->table} WHERE k LIKE 'event:%%' AND v < %d",
            time() - 7 * 86400
        ));
    }
}
