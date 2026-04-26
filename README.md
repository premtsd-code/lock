# Lock

A distributed lock library for PHP — development preview of the upcoming `utopia-php/lock` package. Published as `premtsd-code/lock` until the final name is available.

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

- `Utopia\Lock\Adapter\Redis` — `SET NX PX` + Lua compare-and-delete release. Sub-second TTLs supported.
- `Utopia\Lock\Adapter\None` — no-op, always grants.

### Exceptions

- `LockAcquireException` — hard acquire failure or `synchronized` wait-timeout. (Contention on a non-blocking `acquire` returns `false`, does not throw.)
- `LockReleaseException` — hard release/refresh failure, or refresh after ownership loss.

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
