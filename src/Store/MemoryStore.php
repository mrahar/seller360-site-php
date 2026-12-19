<?php

declare(strict_types=1);

namespace Seller360Site\Store;

/**
 * A store in memory, for tests and single-process scripts. Nothing survives
 * the end of the process.
 */
final class MemoryStore implements Store
{
    /** @var array<string, int> */
    private $values = [];

    /** @var array<string, int> event id => time seen */
    private $seen = [];

    /**
     * {@inheritdoc}
     */
    public function get(string $key): ?int
    {
        return array_key_exists($key, $this->values) ? $this->values[$key] : null;
    }

    /**
     * {@inheritdoc}
     */
    public function set(string $key, int $value): void
    {
        $this->values[$key] = $value;
    }

    /**
     * {@inheritdoc}
     */
    public function lock(string $key, callable $fn)
    {
        return $fn();
    }

    /**
     * {@inheritdoc}
     */
    public function seen(string $eventId): bool
    {
        return isset($this->seen['event:' . $eventId]);
    }

    /**
     * {@inheritdoc}
     */
    public function markSeen(string $eventId): void
    {
        $key = 'event:' . $eventId;
        unset($this->seen[$key]);
        $this->seen[$key] = time();
        $this->seen = Retention::prune($this->seen, time());
    }

    /**
     * Everything stored, for inspection in tests.
     *
     * @return array<string, int>
     */
    public function all(): array
    {
        return $this->values;
    }
}
