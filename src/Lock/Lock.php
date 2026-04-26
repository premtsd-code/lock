<?php

namespace Utopia\Lock;

use Closure;
use InvalidArgumentException;
use Throwable;
use Utopia\Lock\Exception\LockAcquireException;
use Utopia\Lock\Exception\LockReleaseException;

/**
 * Distributed lock with single-instance Redis (or compatible) backend.
 *
 * Lock instances are NOT safe to share across coroutines or threads. Each
 * critical section must construct its own Lock — sharing instances across
 * concurrent contexts can result in one caller's release() operating on
 * another caller's acquired token.
 *
 * For request-scoped frameworks, build Locks via a factory inside the
 * request scope. For Swoole/coroutine code, build per-coroutine.
 */
final class Lock
{
    private Adapter $adapter;

    private string $key;

    private float $ttl;

    private ?string $token = null;

    private ?float $acquiredAt = null;

    private ?Closure $logger = null;

    public function __construct(Adapter $adapter, string $key, float $ttl = 30.0)
    {
        if ($key === '') {
            throw new InvalidArgumentException('Lock key must not be empty');
        }
        if ($ttl <= 0) {
            throw new InvalidArgumentException('Lock TTL must be positive');
        }
        $this->adapter = $adapter;
        $this->key = $key;
        $this->ttl = $ttl;
    }

    /**
     * Acquire the lock.
     *
     * Non-blocking (default): one attempt, returns true/false immediately.
     * Blocking: retry for up to $waitTimeout seconds with $retryDelay between attempts.
     *
     * Returns false on conflict-within-timeout; throws LockAcquireException only on
     * hard backend failures.
     */
    public function acquire(bool $blocking = false, float $waitTimeout = 5.0, float $retryDelay = 0.1): bool
    {
        if ($this->token !== null) {
            throw new LockAcquireException("Lock {$this->key} is already acquired by this instance");
        }
        if ($retryDelay <= 0) {
            throw new InvalidArgumentException('Retry delay must be positive');
        }

        $deadline = microtime(true) + $waitTimeout;

        while (true) {
            try {
                $token = $this->adapter->save($this->key, $this->ttl);
            } catch (Throwable $e) {
                throw new LockAcquireException("Failed to acquire lock {$this->key}: {$e->getMessage()}", 0, $e);
            }

            if ($token !== null) {
                $this->token = $token;
                $this->acquiredAt = microtime(true);
                $this->log("Acquired {$this->key}");

                return true;
            }

            if (! $blocking) {
                return false;
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $this->log("Timed out acquiring {$this->key} after {$waitTimeout}s");

                return false;
            }

            // Clamp to remaining budget so the last iteration doesn't overshoot
            // waitTimeout by up to retryDelay.
            $sleep = min($retryDelay, $remaining);
            $this->log("Conflict on {$this->key}, retrying in {$sleep}s");
            usleep(max(1, (int) round($sleep * 1_000_000)));
        }
    }

    /**
     * Release the lock.
     *
     * Returns true iff we owned the lock and successfully removed it.
     * Returns false in two soft-failure cases:
     *  - the lock was never acquired (or already released) — idempotent no-op;
     *  - the backend reports the lock was already gone (TTL expired or taken
     *    over by another holder) before we could release it.
     *
     * Throws LockReleaseException only on hard backend failures (Redis
     * unreachable, etc.).
     */
    public function release(): bool
    {
        if ($this->token === null) {
            return false;
        }

        // Keep local state set until delete() returns: if the call throws on a
        // transient backend error, the destructor (or a caller-side retry) can
        // still re-attempt with the same token. The Lua compare-and-delete
        // makes a re-attempt safe — the second call is a no-op if the first
        // actually succeeded server-side.
        try {
            $released = $this->adapter->delete($this->key, $this->token);
        } catch (Throwable $e) {
            throw new LockReleaseException("Failed to release lock {$this->key}: {$e->getMessage()}", 0, $e);
        }

        $this->token = null;
        $this->acquiredAt = null;

        if (! $released) {
            $this->log("Lock {$this->key} was no longer held when releasing");
        }

        return $released;
    }

    /**
     * Extend the TTL of a held lock.
     *
     * Returns true iff we still owned the lock and the TTL was extended.
     * Returns false in two soft-failure cases:
     *  - the lock was never acquired;
     *  - the backend reports we no longer own it (TTL expired server-side).
     *    In this case local state is cleared so subsequent calls behave
     *    consistently with "not acquired".
     *
     * Throws LockReleaseException only on hard backend failures.
     */
    public function refresh(?float $ttl = null): bool
    {
        if ($this->token === null) {
            return false;
        }
        $effective = $ttl ?? $this->ttl;
        if ($effective <= 0) {
            throw new InvalidArgumentException('Lock TTL must be positive');
        }

        try {
            $ok = $this->adapter->extend($this->key, $this->token, $effective);
        } catch (Throwable $e) {
            throw new LockReleaseException("Failed to refresh lock {$this->key}: {$e->getMessage()}", 0, $e);
        }

        if (! $ok) {
            $this->token = null;
            $this->acquiredAt = null;
            $this->log("Lock {$this->key} is no longer held");

            return false;
        }

        $this->ttl = $effective;
        $this->acquiredAt = microtime(true);

        return true;
    }

    public function isAcquired(): bool
    {
        return $this->token !== null && ! $this->isExpired();
    }

    /**
     * Local TTL estimate based on acquisition time. Does not round-trip the
     * backend and may diverge from server-side reality if local and Redis
     * clocks drift, or if the lock was taken over server-side. For an
     * authoritative answer, use getRemainingLifetime().
     */
    public function isExpired(): bool
    {
        if ($this->token === null || $this->acquiredAt === null) {
            return false;
        }

        return (microtime(true) - $this->acquiredAt) >= $this->ttl;
    }

    /**
     * Authoritative remaining TTL from the backend in seconds. Null when not held.
     */
    public function getRemainingLifetime(): ?float
    {
        if ($this->token === null) {
            return null;
        }

        return $this->adapter->getRemainingTtl($this->key, $this->token);
    }

    /**
     * Execute $fn while holding the lock. Acquires, runs, releases (even on
     * exception). If acquire fails or times out, throws LockAcquireException.
     *
     * @template T
     *
     * @param  Closure(): T  $fn
     * @return T
     */
    public function synchronized(Closure $fn, bool $blocking = true, float $waitTimeout = 10.0, float $retryDelay = 0.1): mixed
    {
        if (! $this->acquire($blocking, $waitTimeout, $retryDelay)) {
            throw new LockAcquireException("Failed to acquire lock {$this->key} within {$waitTimeout}s");
        }

        try {
            return $fn();
        } finally {
            try {
                $this->release();
            } catch (LockReleaseException $e) {
                $this->log("Release after synchronized failed: {$e->getMessage()}");
            }
        }
    }

    /**
     * @param  Closure(string): void  $logger
     */
    public function setLogger(Closure $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getAdapter(): Adapter
    {
        return $this->adapter;
    }

    public function __destruct()
    {
        $token = $this->token;
        if ($token === null) {
            return;
        }
        // Surface unreleased locks: a non-null token at destruct time means
        // the holder didn't call release(). Some baseline rate is normal
        // (handler exceptions, worker recycle); a sustained rate from one
        // call site indicates a missing release().
        $this->log("Lock {$this->key} cleaned up by destructor (release() not called)");
        try {
            $this->adapter->delete($this->key, $token);
        } catch (Throwable) {
            // best-effort cleanup on shutdown
        }
    }

    private function log(string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($message);
        }
    }
}
