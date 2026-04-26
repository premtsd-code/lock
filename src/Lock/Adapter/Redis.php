<?php

namespace Utopia\Lock\Adapter;

use InvalidArgumentException;
use Redis as Client;
use Utopia\Lock\Adapter;

class Redis implements Adapter
{
    private Client $redis;

    /**
     * @throws InvalidArgumentException if the client is in MULTI or PIPELINE mode.
     *   In those modes, write commands return the client (for chaining) instead of
     *   `true`/`false`, which would silently inject SETs into a deferred batch and
     *   make the strict success check return null (false-contention).
     */
    public function __construct(Client $redis)
    {
        if ($redis->getMode() !== Client::ATOMIC) {
            throw new InvalidArgumentException(
                'Redis client must be in atomic mode (not MULTI or PIPELINE)'
            );
        }
        $this->redis = $redis;
    }

    public function save(string $key, float $ttl): ?string
    {
        $token = $this->generateToken();
        $ttlMs = max(1, (int) round($ttl * 1000));

        /** @var bool|\Redis $ok */
        $ok = $this->redis->set($key, $token, ['NX', 'PX' => $ttlMs]);

        return $ok === true ? $token : null;
    }

    public function delete(string $key, string $token): bool
    {
        // Lua compare-and-delete: only release if we still own the key.
        $script = <<<'LUA'
            if redis.call("get", KEYS[1]) == ARGV[1] then
                return redis.call("del", KEYS[1])
            else
                return 0
            end
        LUA;

        $result = $this->redis->eval($script, [$key, $token], 1);

        return (int) $result === 1;
    }

    public function extend(string $key, string $token, float $ttl): bool
    {
        $ttlMs = max(1, (int) round($ttl * 1000));

        // Lua guarded PEXPIRE: only extend if we still own the key.
        $script = <<<'LUA'
            if redis.call("get", KEYS[1]) == ARGV[1] then
                return redis.call("pexpire", KEYS[1], ARGV[2])
            else
                return 0
            end
        LUA;

        $result = $this->redis->eval($script, [$key, $token, (string) $ttlMs], 1);

        return (int) $result === 1;
    }

    public function exists(string $key, string $token): bool
    {
        /** @var string|false $current */
        $current = $this->redis->get($key);

        return is_string($current) && $current === $token;
    }

    public function getRemainingTtl(string $key, string $token): ?float
    {
        // Check ownership AND TTL in one round-trip so a concurrent change
        // between get() and pttl() can't give us a bogus positive.
        $script = <<<'LUA'
            if redis.call("get", KEYS[1]) == ARGV[1] then
                return redis.call("pttl", KEYS[1])
            else
                return -2
            end
        LUA;

        $result = (int) $this->redis->eval($script, [$key, $token], 1);
        if ($result < 0) {
            return null;
        }

        return $result / 1000.0;
    }

    public function getName(): string
    {
        return 'redis';
    }

    private function generateToken(): string
    {
        $host = gethostname();
        if ($host === false) {
            $host = 'unknown';
        }

        // Cryptographic randomness, not uniqid(): coroutines on the same pod
        // can otherwise collide on a microtime-based suffix and end up with
        // identical tokens — which silently lets one holder release another's lock.
        return $host.':'.getmypid().':'.bin2hex(random_bytes(8));
    }
}
