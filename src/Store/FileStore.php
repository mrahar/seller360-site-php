<?php

declare(strict_types=1);

namespace Seller360Site\Store;

/**
 * A store in one JSON file, for hosts without a database at hand.
 *
 * Values and handled event ids live in `<dir>/seller360-state.json`. A
 * change is made under an exclusive `flock` on `<dir>/seller360-state.lock`:
 * the new state is written to a temporary file in the same directory,
 * flushed and synced, then renamed over the state file (atomic on POSIX),
 * so a crash never leaves a truncated or half-written state. Locks taken
 * with `flock` are released by the operating system when a process dies, so
 * they are never stale. `lock($key)` holds an exclusive `flock` on a lock
 * file per key (`<dir>/locks/<sha1>.lock`), so PHP-FPM workers and cron jobs
 * on the same machine exclude each other. Not for several web servers
 * sharing nothing: use `PdoStore` there.
 */
final class FileStore implements Store
{
    /** @var string */
    private $dir;

    /** @var string */
    private $file;

    /** @var string */
    private $stateLock;

    /** @var array<string, bool> keys this process holds now */
    private $held = [];

    /**
     * @param string $dir A writable directory outside the web root.
     */
    public function __construct(string $dir)
    {
        $dir = rtrim($dir, '/\\');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create the state directory: ' . $dir);
        }
        $this->dir = $dir;
        $this->file = $dir . DIRECTORY_SEPARATOR . 'seller360-state.json';
        $this->stateLock = $dir . DIRECTORY_SEPARATOR . 'seller360-state.lock';
    }

    /**
     * {@inheritdoc}
     */
    public function get(string $key): ?int
    {
        $state = $this->read();
        return isset($state['values'][$key]) ? (int) $state['values'][$key] : null;
    }

    /**
     * {@inheritdoc}
     */
    public function set(string $key, int $value): void
    {
        $this->update(static function (array $state) use ($key, $value): array {
            $state['values'][$key] = $value;
            return $state;
        });
    }

    /**
     * {@inheritdoc}
     */
    public function lock(string $key, callable $fn)
    {
        if (isset($this->held[$key])) {
            // Re-entered in the same process: already exclusive.
            return $fn();
        }
        $locks = $this->dir . DIRECTORY_SEPARATOR . 'locks';
        if (!is_dir($locks) && !@mkdir($locks, 0700, true) && !is_dir($locks)) {
            throw new \RuntimeException('Cannot create the lock directory: ' . $locks);
        }
        $handle = fopen($locks . DIRECTORY_SEPARATOR . sha1($key) . '.lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock ' . $key);
        }
        $this->held[$key] = true;
        try {
            return $fn();
        } finally {
            unset($this->held[$key]);
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function seen(string $eventId): bool
    {
        $state = $this->read();
        return isset($state['seen']['event:' . $eventId]);
    }

    /**
     * {@inheritdoc}
     */
    public function markSeen(string $eventId): void
    {
        $this->update(static function (array $state) use ($eventId): array {
            $key = 'event:' . $eventId;
            unset($state['seen'][$key]);
            $state['seen'][$key] = time();
            $state['seen'] = Retention::prune($state['seen'], time());
            return $state;
        });
    }

    /**
     * Reads the state. The file is only ever replaced whole by `rename()`,
     * so a reader sees either the old or the new state, never a partial one.
     *
     * @return array{values: array<string, int>, seen: array<string, int>}
     */
    private function read(): array
    {
        if (!is_file($this->file)) {
            return ['values' => [], 'seen' => []];
        }
        $raw = @file_get_contents($this->file);
        if ($raw === false) {
            throw new \RuntimeException('Cannot read ' . $this->file);
        }
        return self::decode($raw);
    }

    /**
     * Read-modify-write of the state under an exclusive lock on the separate
     * lock file: temporary file, flush and sync, then `rename()` over the
     * state file. On any failure the state file is left as it was.
     *
     * @param callable $change Takes and returns the state array.
     * @return void
     */
    private function update(callable $change): void
    {
        $lock = fopen($this->stateLock, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock ' . $this->stateLock);
        }
        $temp = null;
        try {
            $state = $change($this->read());
            $json = json_encode([
                'values' => (object) $state['values'],
                'seen' => (object) $state['seen'],
            ]);
            if ($json === false) {
                throw new \RuntimeException('Cannot encode the state: ' . json_last_error_msg());
            }
            $temp = $this->writeTemp($json);
            if (!@rename($temp, $this->file)) {
                throw new \RuntimeException('Cannot replace ' . $this->file);
            }
            $temp = null;
        } finally {
            if ($temp !== null && is_file($temp)) {
                @unlink($temp);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Writes `$contents` to a new temporary file next to the state file,
     * flushed and synced to disk.
     *
     * @param string $contents The encoded state.
     * @return string The temporary file's path.
     */
    private function writeTemp(string $contents): string
    {
        $temp = $this->dir . DIRECTORY_SEPARATOR . '.seller360-state.' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = @fopen($temp, 'x');
        if ($handle === false) {
            throw new \RuntimeException('Cannot write ' . $temp);
        }
        try {
            $written = fwrite($handle, $contents);
            if ($written !== strlen($contents) || !fflush($handle)) {
                throw new \RuntimeException('Cannot write ' . $temp);
            }
            if (function_exists('fsync')) {
                fsync($handle); // PHP 8.1+; earlier versions rely on fflush and rename
            }
        } catch (\Throwable $error) {
            fclose($handle);
            @unlink($temp);
            throw $error;
        }
        fclose($handle);
        return $temp;
    }

    /**
     * Decodes the file contents, tolerating an empty or damaged file.
     *
     * @param string $raw File contents.
     * @return array{values: array<string, int>, seen: array<string, int>}
     */
    private static function decode(string $raw): array
    {
        $data = $raw === '' ? null : json_decode($raw, true);
        $values = is_array($data) && isset($data['values']) && is_array($data['values']) ? $data['values'] : [];
        $seen = is_array($data) && isset($data['seen']) && is_array($data['seen']) ? $data['seen'] : [];
        $out = ['values' => [], 'seen' => []];
        foreach ($values as $key => $value) {
            $out['values'][(string) $key] = (int) $value;
        }
        foreach ($seen as $key => $value) {
            $out['seen'][(string) $key] = (int) $value;
        }
        return $out;
    }
}
