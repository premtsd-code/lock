<?php

namespace Utopia\Lock\Adapter;

use Utopia\Lock\Adapter;

/**
 * No-op adapter. Every acquire succeeds, every release succeeds. Intended for:
 *  - tests that don't want a real backend,
 *  - environments where locking is disabled by configuration (fail-open).
 *
 * Provides no mutual exclusion.
 */
class None implements Adapter
{
    public function save(string $key, float $ttl): ?string
    {
        return 'none:'.uniqid('', true);
    }

    public function delete(string $key, string $token): bool
    {
        return true;
    }

    public function extend(string $key, string $token, float $ttl): bool
    {
        return true;
    }

    public function exists(string $key, string $token): bool
    {
        return true;
    }

    public function getRemainingTtl(string $key, string $token): ?float
    {
        return null;
    }

    public function getName(): string
    {
        return 'none';
    }
}
