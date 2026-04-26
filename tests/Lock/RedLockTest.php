<?php

namespace Utopia\Tests;

use InvalidArgumentException;
use Redis;
use Utopia\Lock\Adapter;
use Utopia\Lock\Adapter\RedLock as RedLockAdapter;
use Utopia\Lock\Lock;

class RedLockTest extends Base
{
    /** @var Redis[]|null */
    private static ?array $clients = null;

    /**
     * @return Redis[]
     */
    private static function clients(): array
    {
        if (self::$clients !== null) {
            return self::$clients;
        }

        $hosts = explode(
            ',',
            getenv('REDLOCK_HOSTS') ?: 'lock-redlock-1,lock-redlock-2,lock-redlock-3'
        );

        $clients = [];
        foreach ($hosts as $host) {
            $client = new Redis();
            $client->connect(trim($host), 6379);
            // Short read timeout: RedLock requires per-instance bounding so a
            // single slow instance doesn't drag elapsed time over TTL.
            $client->setOption(Redis::OPT_READ_TIMEOUT, 1.0);
            $clients[] = $client;
        }
        self::$clients = $clients;

        return $clients;
    }

    protected function adapter(): Adapter
    {
        return new RedLockAdapter(self::clients());
    }

    public function testGetName(): void
    {
        $this->assertSame('redlock', $this->adapter()->getName());
    }

    public function testQuorumIsMajority(): void
    {
        $adapter = new RedLockAdapter(self::clients());
        $this->assertSame(3, $adapter->getInstanceCount());
        $this->assertSame(2, $adapter->getQuorum());
    }

    public function testConstructorRejectsLessThanThreeClients(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RedLockAdapter([self::clients()[0], self::clients()[1]]);
    }

    public function testConstructorRejectsNonRedisClients(): void
    {
        $this->expectException(InvalidArgumentException::class);
        // @phpstan-ignore-next-line — intentional bad input
        new RedLockAdapter([new \stdClass(), new \stdClass(), new \stdClass()]);
    }

    public function testFullQuorumAcquire(): void
    {
        // Sanity: with all 3 instances healthy, save() succeeds and returns a
        // token visible in all 3 instances individually.
        $key = $this->key();
        $adapter = $this->adapter();

        $token = $adapter->save($key, 5.0);
        $this->assertNotNull($token);

        foreach (self::clients() as $client) {
            $this->assertSame($token, $client->get($key), 'Token should be set on every instance');
        }

        $this->assertTrue($adapter->delete($key, $token));

        foreach (self::clients() as $client) {
            $this->assertFalse($client->get($key), 'Key should be deleted on every instance');
        }
    }

    public function testConcurrentAcquireOneWinner(): void
    {
        // 10 contenders against the same key; quorum semantics still mean
        // exactly one wins, since the first to reach quorum locks all 3
        // instances and subsequent SET NX calls fail on every node.
        $key = $this->key();
        $n = 10;
        $locks = [];
        for ($i = 0; $i < $n; $i++) {
            $locks[] = new Lock($this->adapter(), $key, 5.0);
        }

        $acquired = 0;
        foreach ($locks as $lock) {
            if ($lock->acquire()) {
                $acquired++;
            }
        }

        $this->assertSame(1, $acquired, 'Exactly one of N RedLock contenders should win');

        foreach ($locks as $lock) {
            $lock->release();
        }
    }

    public function testRefreshExtendsTtlAcrossQuorum(): void
    {
        $key = $this->key();
        $lock = new Lock($this->adapter(), $key, 0.5);
        $this->assertTrue($lock->acquire());

        usleep(300_000);

        $lock->refresh(2.0);
        $remaining = $lock->getRemainingLifetime();
        $this->assertNotNull($remaining);
        $this->assertGreaterThan(1.0, $remaining);

        $lock->release();
    }

    public function testSubQuorumAcquireFailsCleanly(): void
    {
        // 1 real client + 2 throwing clients => can't reach quorum (needs 2 of 3).
        // The compare-and-delete Lua run by best-effort cleanup means any partial
        // success on the real client is rolled back without leaking state.
        $real = self::clients()[0];
        $key = 'lock-test:sub-quorum:'.uniqid();

        $adapter = new RedLockAdapter([$real, $this->throwingRedisClient(), $this->throwingRedisClient()]);

        $token = $adapter->save($key, 5.0);
        $this->assertNull($token, 'Sub-quorum acquire must return null');

        // Verify cleanup: the real instance must NOT hold the key after the
        // failed acquire. (If best-effort cleanup didn't run, the real instance
        // would still have an orphaned SET.)
        $this->assertFalse($real->get($key), 'Best-effort cleanup must remove partial-acquire state');
    }

    public function testAllInstancesUnreachableGracefulFailure(): void
    {
        // All three clients throw on every operation. save() must return null
        // without an unhandled exception escaping; subsequent calls behave as
        // not-acquired.
        $adapter = new RedLockAdapter([
            $this->throwingRedisClient(),
            $this->throwingRedisClient(),
            $this->throwingRedisClient(),
        ]);

        $key = 'lock-test:all-unreachable:'.uniqid();

        $this->assertNull($adapter->save($key, 5.0));
        $this->assertFalse($adapter->delete($key, 'fake-token'));
        $this->assertFalse($adapter->extend($key, 'fake-token', 5.0));
        $this->assertFalse($adapter->exists($key, 'fake-token'));
        $this->assertNull($adapter->getRemainingTtl($key, 'fake-token'));
    }

    public function testTokenUniquenessAcrossAdapterInstances(): void
    {
        // Two RedLock adapters run in the same process (same hostname, same
        // pid). Their tokens MUST still be unique — collision would let one
        // adapter's release() match another's acquire(). Generate enough
        // tokens that a uniqid()-based collision would have shown up.
        $adapterA = $this->adapter();
        $adapterB = $this->adapter();

        $tokens = [];
        for ($i = 0; $i < 200; $i++) {
            $key = 'lock-test:token-uniq:'.$i.':'.uniqid();
            $a = $adapterA->save($key, 1.0);
            $b = $adapterB->save($key.':b', 1.0);
            $this->assertNotNull($a);
            $this->assertNotNull($b);
            $tokens[] = $a;
            $tokens[] = $b;
            $adapterA->delete($key, $a);
            $adapterB->delete($key.':b', $b);
        }

        $this->assertCount(400, array_unique($tokens), 'All tokens must be unique across adapter instances');
    }

    /**
     * Returns a `\Redis` subclass whose operations all throw `\RedisException`,
     * simulating an unreachable instance for the RedLock failure paths. The
     * adapter's constructor accepts it because `getMode()` on an unconnected
     * client returns `Redis::ATOMIC` (= 0).
     */
    private function throwingRedisClient(): Redis
    {
        return new class extends Redis
        {
            public function set($key, $value, mixed $opts = null): Redis|bool
            {
                throw new \RedisException('Connection refused');
            }

            /**
             * @param  array<int|string, mixed>  $args
             */
            public function eval($script, $args = [], $numKeys = 0): mixed
            {
                throw new \RedisException('Connection refused');
            }

            public function get($key): mixed
            {
                throw new \RedisException('Connection refused');
            }
        };
    }
}
