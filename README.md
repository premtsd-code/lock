# Lock

A distributed lock library for PHP, part of the Utopia framework. Published as `premtsd-code/lock` until the package moves to its final `utopia-php/lock` home.

## Install

```sh
composer require premtsd-code/lock
```

Requires PHP 8.1+. The Redis adapter additionally requires `ext-redis`.

## Usage

The library exposes two patterns — pick the one that fits your control flow.

### Callback form (auto-release)

Best for worker-style code where the whole critical section is in one function.

```php
use Redis;
use Utopia\Lock\Lock;
use Utopia\Lock\Adapter\Redis as RedisAdapter;

$redis = new Redis();
$redis->connect('localhost', 6379);

$lock = new Lock(new RedisAdapter($redis), 'resource:42', ttl: 10.0);

$result = $lock->synchronized(function () {
    // critical section; exceptions still release the lock
    return doWork();
});
```

### Explicit acquire/release (split lifecycle)

Needed when acquire and release live in different scopes — e.g. an HTTP
framework's `init → action → shutdown` chain.

```php
$lock = new Lock(new RedisAdapter($redis), 'user:'.$userId, ttl: 2.0);

// Non-blocking: one attempt, skip the write on contention.
if ($lock->acquire()) {
    try {
        updateUserAccessedAt($userId);
    } finally {
        $lock->release();
    }
}

// Blocking: wait up to 1s with 50ms retries.
if ($lock->acquire(blocking: true, waitTimeout: 1.0, retryDelay: 0.05)) {
    try {
        updateInvoice($invoiceId);
    } finally {
        $lock->release();
    }
}
```

### Refresh

For long-running critical sections whose duration may exceed the initial TTL:

```php
$lock->acquire();
while (hasMoreWork()) {
    doChunk();
    $lock->refresh(); // extend by the original TTL
}
$lock->release();
```

`refresh()` returns `false` if ownership was lost (e.g. TTL expired
server-side before refresh was called) — local state is cleared in that case
so subsequent calls behave as not-acquired.

### Fail-open with `None`

For tests or environments without Redis, use `Adapter\None` — every acquire
succeeds. Provides **no** mutual exclusion; it's a pass-through.

```php
use Utopia\Lock\Adapter\None as NoneAdapter;

$lock = new Lock(new NoneAdapter(), 'anything', 10.0);
$lock->synchronized(fn () => doWork());
```

## API

### `Lock`

| Method | Purpose |
|---|---|
| `__construct(Adapter $adapter, string $key, float $ttl = 600.0)` | |
| `acquire(bool $blocking = false, float $waitTimeout = 5.0, float $retryDelay = 0.1): bool` | Returns `false` on contention; throws `LockAcquireException` on hard failure. |
| `release(): bool` | Returns `true` on success, `false` if not held (idempotent) or already gone server-side. Throws `LockReleaseException` only on hard backend failure. |
| `refresh(?float $ttl = null): bool` | Returns `true` if extended, `false` if not held or ownership was lost (clears local state). Throws `LockReleaseException` only on hard backend failure. |
| `isAcquired(): bool` | Local state. |
| `isExpired(): bool` | Local estimate (no round-trip). |
| `getRemainingLifetime(): ?float` | Authoritative, round-trips the backend. |
| `synchronized(Closure $fn, bool $blocking = true, float $waitTimeout = 300.0, float $retryDelay = 1.0): mixed` | Acquire + run + release. |
| `setLogger(Closure $logger): self` | Callable that receives event messages. |

### `Adapter` (interface)

Minimal contract for backends:

```php
save(string $key, float $ttl): ?string          // returns ownership token
delete(string $key, string $token): bool        // compare-and-delete
extend(string $key, string $token, float $ttl): bool
exists(string $key, string $token): bool
getRemainingTtl(string $key, string $token): ?float
getName(): string
```

### Adapters

- `Utopia\Lock\Adapter\Redis` — `SET NX PX` + Lua compare-and-delete release. Sub-second TTLs supported. Single-instance.
- `Utopia\Lock\Adapter\RedLock` — antirez's RedLock algorithm across N **independent** Redis instances. Quorum-based acquire/release with clock-drift compensation. See [RedLock topology requirements](#redlock-topology-requirements) below.
- `Utopia\Lock\Adapter\None` — no-op, always grants.

### Exceptions

- `LockAcquireException` — hard acquire failure or `synchronized` wait-timeout. (Contention on a non-blocking `acquire` returns `false`, does not throw.)
- `LockReleaseException` — hard release/refresh failure, or refresh after ownership loss.

## Production guidance

### Minimum recommended TTL

The Redis adapter uses `PX` internally so sub-second TTLs are technically supported, but under a saturated cache cluster — especially during failover or maintenance — command execution can drift 50-200ms. **Set TTLs to at least 1 second in production** to absorb that jitter. Sub-second TTLs are intended for tests and tightly-controlled benchmarks, not contended production paths.

### Connection pool behavior

The library does not impose timeouts on the underlying Redis client. If the client's connection pool is exhausted, `acquire()` will block for as long as the pool takes to provide a slot — *in addition to* any configured `waitTimeout`. Consumers running under coroutine-based runtimes (Swoole, ReactPHP) should configure pool-level timeouts on the Redis client passed to the adapter.

### Coroutine and thread safety

`Lock` instances hold ownership state (`$token`) in a single field. They are **not safe to share across coroutines or threads**. Each critical section must construct its own `Lock`. For request-scoped frameworks, build via a factory inside the request scope; for Swoole/coroutine code, build per-coroutine.

### Backend failover

Operators should expect `LockAcquireException` during cache-backend failover (e.g. Dragonfly leader transition, Redis sentinel takeover). The adapter does not auto-retry on these — consumers decide whether to retry, fail-open, or surface the error. The `dbLock` factory pattern documented above is the recommended shape.

### RedLock topology requirements

`Adapter\RedLock` implements antirez's RedLock algorithm. It is **only correct** when the configured Redis instances are **truly independent** — different hosts, different networks, different power supplies, ideally different availability zones. Replicas of a single primary, sentinel-managed clusters with a single logical endpoint, or Dragonfly clusters with HA failover all share failure modes and offer no quorum guarantee.

Use `Adapter\RedLock` only if **all** of these are true:

1. You can provision N (recommended 5; minimum 3) independent Redis instances.
2. Your use case can't tolerate the brief overlap window during single-instance HA failover (typical: financial state transitions, leader election that must not split-brain).
3. You're paying the cost: every acquire/release sends N round-trips, and acquire latency is bounded by the slowest quorum response.

Configuration:

```php
use Utopia\Lock\Adapter\RedLock as RedLockAdapter;

$clients = [];
foreach (['redis-a:6379', 'redis-b:6379', 'redis-c:6379', 'redis-d:6379', 'redis-e:6379'] as $host) {
    [$h, $p] = explode(':', $host);
    $client = new \Redis();
    $client->connect($h, (int) $p);
    // Short read timeout per instance: a slow node must not drag elapsed time
    // over the TTL budget. 50-100ms is typical for same-region instances.
    $client->setOption(\Redis::OPT_READ_TIMEOUT, 0.05);
    $clients[] = $client;
}

$lock = new Lock(new RedLockAdapter($clients), 'resource:42', 5.0);
```

When NOT to use RedLock: a single Redis cluster with built-in HA (Sentinel, Dragonfly with replicas, ElastiCache cluster mode) is **not** a RedLock-compatible topology. Use `Adapter\Redis` against the cluster's endpoint and rely on the cluster's own failover. RedLock there adds complexity and cost without correctness benefit.

#### Latency budget for RedLock

Acquires are **sequential** across the configured clients. Plan worst-case elapsed time as `N × per_instance_timeout`. The validity window after acquire is:

```
validity_ms = ttl_ms - elapsed_ms - drift_ms
drift_ms    = ttl_ms × 0.01 + 2
```

Worked example, **N=5, per-instance timeout 50ms, TTL 1000ms**:

```
worst-case elapsed = 5 × 50  = 250 ms
drift              = 1000 × 0.01 + 2 = 12 ms
validity           = 1000 - 250 - 12 = 738 ms   ✓ usable
```

Worked example, **same N and timeout, TTL 200ms**:

```
worst-case elapsed = 250 ms
drift              = 200 × 0.01 + 2 = 4 ms
validity           = 200 - 250 - 4 = -54 ms     ✗ acquire always fails
```

Sub-second TTLs are unsafe under sequential acquire. **Use TTLs ≥ 1 second with RedLock.** For sub-second locks, use `Adapter\Redis` against a single instance instead.

## Development

```sh
docker compose up -d
docker compose exec tests vendor/bin/phpunit
```

Lint & static analysis:

```sh
composer lint
composer check
```

## Credits / design influences

- [`symfony/lock`](https://github.com/symfony/lock) — interface shape, rich exception hierarchy, auto-release via destructor.
- [`malkusch/lock`](https://github.com/php-lock/lock) — `synchronized()` callback API.
- [antirez's Redlock algorithm spec](https://redis.io/docs/latest/develop/use/patterns/distributed-locks/) — single-instance lock semantics (`SET NX PX` + Lua compare-and-delete).

## License

MIT
