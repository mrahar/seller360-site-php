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
 * A nested `lock()` runs inside the same transaction; on MySQL, MariaDB and
 * PostgreSQL it also locks its own key's row (SQLite's lock is database-wide).
 * If `COMMIT` fails, the transaction is rolled back before the error is
 * thrown, so the connection is never left inside an open transaction.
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

    /** @var array<string, bool> keys locked in the open transaction */
    private $held = [];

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
            // Already inside this store's transaction: lock this key's row too
            // (a different key is not covered by the outer lock row).
            if (!isset($this->held[$key]) && $this->driver !== 'sqlite') {
                $this->lockRow($key);
            }
            $this->held[$key] = true;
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
            try {
                $this->lockRow($key);
            } catch (\Throwable $error) {
                $this->rollback();
                throw $error;
            }
        }

        $this->depth = 1;
        $this->held = [$key => true];
        try {
            $result = $fn();
            if ($this->driver === 'sqlite') {
                $this->pdo->exec('COMMIT');
            } else {
                $this->pdo->commit();
            }
        } catch (\Throwable $error) {
            $this->rollback();
            throw $error;
        } finally {
            $this->depth = 0;
            $this->held = [];
        }
        return $result;
    }

    /**
     * Locks the row `lock:<key>` until the transaction ends (MySQL,
     * MariaDB, PostgreSQL), creating it when missing.
     *
     * @param string $key Lock key.
     * @return void
     */
    private function lockRow(string $key): void
    {
        $lockKey = 'lock:' . $key;
        if ($this->driver === 'pgsql') {
            $insert = 'INSERT INTO ' . $this->table . ' (k, v) VALUES (?, 0) ON CONFLICT (k) DO NOTHING';
        } else {
            $insert = 'INSERT IGNORE INTO ' . $this->table . ' (k, v) VALUES (?, 0)';
        }
        $this->pdo->prepare($insert)->execute([$lockKey]);
        $this->pdo->prepare('SELECT v FROM ' . $this->table . ' WHERE k = ? FOR UPDATE')->execute([$lockKey]);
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
