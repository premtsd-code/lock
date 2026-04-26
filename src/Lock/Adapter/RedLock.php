<?php

namespace Utopia\Lock\Adapter;

use InvalidArgumentException;
use Redis as Client;
use Throwable;
use Utopia\Lock\Adapter;

/**
 * Distributed lock using antirez's RedLock algorithm across N **independent**
 * Redis instances.
 *
 * The instances passed in must be truly independent — different hosts,
 * networks, power supplies, ideally different availability zones. Replicas
 * of a single primary do not satisfy the algorithm's assumptions and provide
 * no quorum guarantee.
 *
 * Acquire: try `SET NX PX` on each of the N instances; succeed iff a quorum
 * (N/2 + 1) returned success within (ttl - drift). Drift compensates for
 * clock skew between instances and the SET command's own time cost.
 *
 * Release / extend: best-effort across all N using the same compare-and-delete
 * / compare-and-extend Lua scripts as Adapter\Redis. Quorum is required for
 * extend; release succeeds if quorum confirms ownership.
 *
 * # Sequential acquire and TTL floor
 *
 * Acquires are **sequential** across the configured clients. With N clients
 * and a per-client read timeout of T, worst-case elapsed time before the
 * validity check is N × T. This MUST remain well below the lock TTL or
 * `save()` will collect quorum but fail the validity-window check and return
 * null.
 *
 * Required configuration:
 *   - Per-instance read timeout ≤ 50ms (set via `Redis::OPT_READ_TIMEOUT`)
 *   - Lock TTL ≥ 1s (longer is safer)
 *
 * Sub-second TTLs are **unsafe** under sequential acquire. For sub-second
 * locks use `Adapter\Redis` against a single instance (or HA cluster).
 *
 * # Single failure domain assumption
 *
 * The 1% drift factor (`DRIFT_FACTOR`) follows antirez's spec and assumes
 * instances within a single failure domain — same region, same NTP source,
 * similar hardware. Cross-region RedLock deployments can have clock drift
 * substantially exceeding 1%; this adapter does NOT compensate for that
 * configuration.
 *
 * For cross-region coordination, prefer a dedicated coordination service
 * (etcd, Zookeeper, Consul) instead of stretching RedLock beyond its
 * designed assumptions.
 *
 * # `extend()` is stricter than `acquire()` under instance failure
 *
 * `acquire()` only needs quorum once at acquisition time. `extend()` needs
 * fresh quorum on every call. A long-running lock on a flaky network may
 * see false-negative `extend()` results when a single instance is flapping.
 *
 * Callers should either:
 *   - Treat ownership loss as recoverable (re-acquire and restart work), or
 *   - Use a TTL long enough to span expected network blips, so refresh
 *     runs less frequently.
 *
 * If neither is acceptable, RedLock is the wrong tool — consider a
 * single-instance HA setup (`Adapter\Redis` with Sentinel/Dragonfly).
 *
 * # When NOT to use RedLock
 *
 * A single Redis cluster with HA failover (Dragonfly with replicas, Redis
 * Sentinel, ElastiCache cluster mode) does not benefit from RedLock — use
 * `Adapter\Redis`. RedLock is for topologies with multiple truly-independent
 * Redis instances and use cases where quorum semantics are required.
 *
 * # Recommended N is odd
 *
 * Odd N (3, 5, 7) is recommended to avoid even-split contention scenarios
 * under partition. Even N is permitted; the quorum is computed as N/2+1
 * regardless. Operators with hard failure-domain counts of 4 may prefer
 * that to artificially adding a 5th instance.
 *
 * @see https://redis.io/docs/latest/develop/use/patterns/distributed-locks/
 */
class RedLock implements Adapter
{
    /** Drift factor used to bound clock skew between instances (1% of TTL). */
    private const DRIFT_FACTOR = 0.01;

    /** Baseline drift in milliseconds (covers the SET command's own time cost). */
    private const DRIFT_MS_BASE = 2;

    /** @var Client[] */
    private array $clients;

    private int $quorum;

    /**
     * @param  Client[]  $clients  Independent Redis clients in atomic mode.
     *                             Recommended N = 5; minimum N = 3.
     *
     * @throws InvalidArgumentException if fewer than 3 clients are given,
     *                                  or any client is in MULTI/PIPELINE mode.
     */
    public function __construct(array $clients)
    {
        if (count($clients) < 3) {
            throw new InvalidArgumentException(
                'RedLock requires at least 3 independent Redis instances'
            );
        }
        foreach ($clients as $client) {
            if (! $client instanceof Client) {
                throw new InvalidArgumentException(
                    'All clients must be \Redis instances'
                );
            }
            if ($client->getMode() !== Client::ATOMIC) {
                throw new InvalidArgumentException(
                    'Redis clients must be in atomic mode (not MULTI or PIPELINE)'
                );
            }
        }
        $this->clients = array_values($clients);
        $this->quorum = intdiv(count($clients), 2) + 1;
    }

    public function save(string $key, float $ttl): ?string
    {
        $token = $this->generateToken();
        $ttlMs = max(1, (int) round($ttl * 1000));
        $driftMs = (int) round($ttlMs * self::DRIFT_FACTOR) + self::DRIFT_MS_BASE;

        $startMs = (int) (microtime(true) * 1000);
        $successes = 0;

        foreach ($this->clients as $client) {
            try {
                $ok = $client->set($key, $token, ['NX', 'PX' => $ttlMs]);
                if ($ok === true) {
                    $successes++;
                }
            } catch (Throwable) {
                // Instance unreachable — counts as a failure, continue.
            }
        }

        $elapsedMs = (int) (microtime(true) * 1000) - $startMs;
        $validityMs = $ttlMs - $elapsedMs - $driftMs;

        if ($successes >= $this->quorum && $validityMs > 0) {
            return $token;
        }

        // Insufficient quorum or elapsed time exceeded the TTL budget —
        // best-effort cleanup of any instances that did acquire.
        $this->bestEffortDelete($key, $token);

        return null;
    }

    public function delete(string $key, string $token): bool
    {
        $script = $this->compareAndDeleteScript();

        $successes = 0;
        foreach ($this->clients as $client) {
            try {
                $result = $client->eval($script, [$key, $token], 1);
                if ((int) $result === 1) {
                    $successes++;
                }
            } catch (Throwable) {
                // Instance unreachable — best-effort.
            }
        }

        return $successes >= $this->quorum;
    }

    /**
     * Extend the TTL across the cluster. Stricter than `save()`: every call
     * requires fresh quorum. A flaky instance can cause an extend that
     * `save()` would have tolerated to return false.
     *
     * @see class-level docblock for guidance on long-running locks under
     *      instance flap.
     */
    public function extend(string $key, string $token, float $ttl): bool
    {
        $ttlMs = max(1, (int) round($ttl * 1000));
        $script = $this->compareAndExtendScript();

        $successes = 0;
        foreach ($this->clients as $client) {
            try {
                $result = $client->eval($script, [$key, $token, (string) $ttlMs], 1);
                if ((int) $result === 1) {
                    $successes++;
                }
            } catch (Throwable) {
                // Instance unreachable — counts as a failure for quorum.
            }
        }

        return $successes >= $this->quorum;
    }

    /**
     * Returns true iff a quorum of instances confirms ownership.
     *
     * Returns false in two distinct cases that this method does not
     * distinguish:
     *   1. Quorum confirmed the lock is no longer ours (expired, taken over).
     *   2. Insufficient instances responded to determine ownership.
     *
     * Most callers should treat false as "act as if not held" regardless of
     * cause — both are unsafe states to proceed under. Callers needing the
     * distinction must check instance reachability separately.
     */
    public function exists(string $key, string $token): bool
    {
        $matches = 0;
        foreach ($this->clients as $client) {
            try {
                /** @var string|false $current */
                $current = $client->get($key);
                if (is_string($current) && $current === $token) {
                    $matches++;
                }
            } catch (Throwable) {
                // Instance unreachable — counts as no-match for quorum.
            }
        }

        return $matches >= $this->quorum;
    }

    /**
     * Time at which the lock loses quorum and must be considered released.
     *
     * Returns the TTL of the (count - quorum + 1)th-shortest-lived instance
     * among those still holding the lock. The lock holds while at least
     * `quorum` instances confirm ownership; the value returned here is the
     * point in time at which that count drops below threshold.
     *
     * This is NOT the same as the minimum TTL across instances — that's
     * cluster-health information, not lock-survival information. Callers
     * planning around lock loss (when to refresh, when to bail) should use
     * this value.
     *
     * Returns null when fewer than quorum instances confirm ownership — see
     * `exists()` docblock for the conflation between "lock gone" and
     * "insufficient quorum reachable."
     */
    public function getRemainingTtl(string $key, string $token): ?float
    {
        // Lua check ownership AND TTL in one round-trip per instance, so a
        // concurrent change between get() and pttl() can't give a bogus answer.
        $script = $this->ownershipCheckPttlScript();

        $ttls = [];
        foreach ($this->clients as $client) {
            try {
                $result = (int) $client->eval($script, [$key, $token], 1);
                if ($result > 0) {
                    $ttls[] = $result;
                }
            } catch (Throwable) {
                // Instance unreachable — exclude from quorum calculation.
            }
        }

        if (count($ttls) < $this->quorum) {
            return null;
        }

        // Quorum-loss TTL: the lock survives while at least `quorum` instances
        // confirm ownership. Sorted ascending, the lock loses quorum at the
        // (count - quorum)th index — that's when the (count - quorum + 1)th
        // instance from the bottom expires, dropping the holding count below
        // threshold.
        sort($ttls);

        return $ttls[count($ttls) - $this->quorum] / 1000.0;
    }

    public function getName(): string
    {
        return 'redlock';
    }

    /**
     * Quorum threshold for this adapter (N/2 + 1). Exposed for observability —
     * operators may want to log or surface "quorum N/M reached" in metrics.
     */
    public function getQuorum(): int
    {
        return $this->quorum;
    }

    /**
     * Total configured instance count. Exposed for observability alongside
     * `getQuorum()` — useful when emitting a "quorum/total" gauge.
     */
    public function getInstanceCount(): int
    {
        return count($this->clients);
    }

    private function bestEffortDelete(string $key, string $token): void
    {
        // Safe even after a partially-successful save(): the compare-and-delete
        // Lua only deletes if the stored token still matches ours. If a
        // contender already overwrote our value (e.g., our instance's TTL
        // expired and a new acquirer landed), the script is a no-op on that
        // instance.
        $script = $this->compareAndDeleteScript();
        foreach ($this->clients as $client) {
            try {
                $client->eval($script, [$key, $token], 1);
            } catch (Throwable) {
                // Best-effort; ignore.
            }
        }
    }

    private function compareAndDeleteScript(): string
    {
        return <<<'LUA'
            if redis.call("get", KEYS[1]) == ARGV[1] then
                return redis.call("del", KEYS[1])
            else
                return 0
            end
        LUA;
    }

    private function compareAndExtendScript(): string
    {
        return <<<'LUA'
            if redis.call("get", KEYS[1]) == ARGV[1] then
                return redis.call("pexpire", KEYS[1], ARGV[2])
            else
                return 0
            end
        LUA;
    }

    private function ownershipCheckPttlScript(): string
    {
        return <<<'LUA'
            if redis.call("get", KEYS[1]) == ARGV[1] then
                return redis.call("pttl", KEYS[1])
            else
                return -2
            end
        LUA;
    }

    private function generateToken(): string
    {
        $host = gethostname();
        if ($host === false) {
            $host = 'unknown';
        }

        // Cryptographic randomness: same reasoning as Adapter\Redis. The
        // shared token MUST be unique across the whole cluster for the
        // compare-and-delete Lua to be safe.
        return $host.':'.getmypid().':'.bin2hex(random_bytes(8));
    }
}
