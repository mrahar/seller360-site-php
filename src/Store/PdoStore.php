<?php

declare(strict_types=1);

namespace Seller360Site\Store;

/**
 * A store in a database table through PDO (MySQL/MariaDB, SQLite or
 * PostgreSQL): `k VARCHAR(191) PRIMARY KEY, v BIGINT`, created when missing.
 *
 * `lock()` is a transaction: `SELECT ... FOR UPDATE` on a lock row on MySQL,
 * MariaDB and PostgreSQL, and `BEGIN IMMEDIATE` on SQLite. Writes made by
 * `$fn` through this store commit with the lock, or roll back if it throws.
 * Handled webhook event ids are rows `event:<id>` holding the time seen, and
 * rows older than 7 days are deleted.
 */
final class PdoStore implements Store
{
    /** @var \PDO */
    private $pdo;

    /** @var string */
    private $table;

    /** @var string */
    private $driver;

    /** @var int nesting depth of lock() in this process */
    private $depth = 0;

    /**
     * @param \PDO   $pdo   An open connection.
     * @param string $table Table name (letters, digits and `_` only).
     */
    public function __construct(\PDO $pdo, string $table = 's360_state')
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $table)) {
            throw new \InvalidArgumentException('Invalid table name: ' . $table);
        }
        $this->pdo = $pdo;
        $this->table = $table;
        $this->driver = (string) $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS ' . $this->table . ' (k VARCHAR(191) NOT NULL PRIMARY KEY, v BIGINT NOT NULL)'
        );
    }

    /**
     * {@inheritdoc}
     */
    public function get(string $key): ?int
    {
        $query = $this->pdo->prepare('SELECT v FROM ' . $this->table . ' WHERE k = ?');
        $query->execute([$key]);
        $value = $query->fetchColumn();
        return $value === false || $value === null ? null : (int) $value;
    }

    /**
     * {@inheritdoc}
     */
    public function set(string $key, int $value): void
    {
        if ($this->driver === 'pgsql') {
            $sql = 'INSERT INTO ' . $this->table . ' (k, v) VALUES (?, ?) ON CONFLICT (k) DO UPDATE SET v = EXCLUDED.v';
        } else {
            // REPLACE works on MySQL, MariaDB and SQLite alike.
            $sql = 'REPLACE INTO ' . $this->table . ' (k, v) VALUES (?, ?)';
        }
        $this->pdo->prepare($sql)->execute([$key, $value]);
    }

    /**
     * {@inheritdoc}
     */
    public function lock(string $key, callable $fn)
    {
        if ($this->depth > 0) {
            // Already inside this store's transaction.
            $this->depth++;
            try {
                return $fn();
            } finally {
                $this->depth--;
            }
        }

        if ($this->driver === 'sqlite') {
            $this->pdo->exec('BEGIN IMMEDIATE');
        } else {
            $this->pdo->beginTransaction();
            $lockKey = 'lock:' . $key;
            if ($this->driver === 'pgsql') {
                $insert = 'INSERT INTO ' . $this->table . ' (k, v) VALUES (?, 0) ON CONFLICT (k) DO NOTHING';
            } else {
                $insert = 'INSERT IGNORE INTO ' . $this->table . ' (k, v) VALUES (?, 0)';
            }
            $this->pdo->prepare($insert)->execute([$lockKey]);
            $this->pdo->prepare('SELECT v FROM ' . $this->table . ' WHERE k = ? FOR UPDATE')->execute([$lockKey]);
        }

        $this->depth = 1;
        try {
            $result = $fn();
        } catch (\Throwable $error) {
            $this->depth = 0;
            $this->rollback();
            throw $error;
        }
        $this->depth = 0;
        if ($this->driver === 'sqlite') {
            $this->pdo->exec('COMMIT');
        } else {
            $this->pdo->commit();
        }
        return $result;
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
        $now = time();
        $this->set('event:' . $eventId, $now);
        $this->pdo->prepare('DELETE FROM ' . $this->table . ' WHERE k LIKE ? AND v < ?')
            ->execute(['event:%', $now - Retention::SECONDS]);
    }

    /**
     * Rolls back the lock's transaction, ignoring a second failure.
     *
     * @return void
     */
    private function rollback(): void
    {
        try {
            if ($this->driver === 'sqlite') {
                $this->pdo->exec('ROLLBACK');
            } else {
                $this->pdo->rollBack();
            }
        } catch (\Throwable $ignored) {
            // The original error matters more.
        }
    }
}
