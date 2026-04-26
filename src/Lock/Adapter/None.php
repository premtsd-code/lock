<?php

namespace Utopia\Lock\Adapter;

use Utopia\Lock\Adapter;

/**
 * No-op adapter. Every acquire succeeds, every release succeeds, every check
 * reports "still held forever". Intended for:
 *  - tests that don't want a real backend;
 *  - environments where locking is disabled by configuration (fail-open).
 *
 * Provides no mutual exclusion. The semantics are deliberately fail-open:
 * exists() and getRemainingTtl() answer as if the lock is held indefinitely,
 * matching the behaviour callers should observe when locking is disabled.
 */
class None implements Adapter
{
    public function save(string $key, float $ttl): ?string
    {
        // Cryptographic randomness, not uniqid(): tests that share a None
        // adapter across coroutines can otherwise observe identical tokens.
        return 'none:'.bin2hex(random_bytes(8));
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
        // Sentinel positive value: matches exists() returning true (fail-open).
        // Returning null would contradict exists() and surprise callers that
        // probe both methods.
        return \PHP_FLOAT_MAX;
    }

    public function getName(): string
    {
        return 'none';
    }
}
