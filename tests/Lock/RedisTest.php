<?php

namespace Utopia\Tests;

use Redis;
use Utopia\Lock\Adapter;
use Utopia\Lock\Adapter\Redis as RedisAdapter;
use Utopia\Lock\Exception\LockAcquireException;
use Utopia\Lock\Lock;

class RedisTest extends Base
{
    private static ?Redis $client = null;

    private static function client(): Redis
    {
        if (self::$client instanceof Redis) {
            return self::$client;
        }
        $host = getenv('REDIS_HOST') ?: 'redis';
        $port = (int) (getenv('REDIS_PORT') ?: 6379);
        $client = new Redis();
        $client->connect($host, $port);
        self::$client = $client;

        return $client;
    }

    protected function adapter(): Adapter
    {
        return new RedisAdapter(self::client());
    }

    public function testConflictingAcquireReturnsFalseNonBlocking(): void
    {
        $key = $this->key();
        $held = new Lock($this->adapter(), $key, 5.0);
        $other = new Lock($this->adapter(), $key, 5.0);

        $this->assertTrue($held->acquire());
        $this->assertFalse($other->acquire());

        $held->release();
    }

    public function testBlockingAcquireRespectsTimeout(): void
    {
        $key = $this->key();
        $held = new Lock($this->adapter(), $key, 5.0);
        $other = new Lock($this->adapter(), $key, 5.0);

        $this->assertTrue($held->acquire());

        $start = microtime(true);
        $result = $other->acquire(blocking: true, waitTimeout: 0.3, retryDelay: 0.05);
        $elapsed = microtime(true) - $start;

        $this->assertFalse($result);
        $this->assertGreaterThanOrEqual(0.3, $elapsed);
        $this->assertLessThan(1.0, $elapsed);

        $held->release();
    }

    public function testBlockingAcquireSucceedsAfterRelease(): void
    {
        $key = $this->key();
        $held = new Lock($this->adapter(), $key, 5.0);
        $other = new Lock($this->adapter(), $key, 5.0);

        $this->assertTrue($held->acquire());
        $held->release();

        $this->assertTrue($other->acquire(blocking: true, waitTimeout: 0.3, retryDelay: 0.05));
        $other->release();
    }

    public function testRefreshExtendsTtl(): void
    {
        $lock = new Lock($this->adapter(), $this->key(), 0.5);
        $this->assertTrue($lock->acquire());

        usleep(300_000); // 300ms

        $lock->refresh(2.0);
        $remaining = $lock->getRemainingLifetime();

        $this->assertNotNull($remaining);
        $this->assertGreaterThan(1.0, $remaining);
        $lock->release();
    }

    public function testReleaseFailsSilentlyAfterTtlExpiry(): void
    {
        $lock = new Lock($this->adapter(), $this->key(), 0.1);
        $this->assertTrue($lock->acquire());
        usleep(200_000); // outlive the TTL
        // The lock is gone server-side; release is still safe to call.
        $lock->release();
        $this->assertFalse($lock->isAcquired());
    }

    public function testRefreshReturnsFalseAfterTtlExpiry(): void
    {
        $lock = new Lock($this->adapter(), $this->key(), 0.1);
        $this->assertTrue($lock->acquire());
        usleep(200_000);

        $this->assertFalse($lock->refresh());
        $this->assertFalse($lock->isAcquired(), 'Local state should clear after refresh detects ownership loss');
    }

    public function testOneWinnerUnderConcurrentAcquire(): void
    {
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

        $this->assertSame(1, $acquired, 'Exactly one of N contenders should win');

        foreach ($locks as $lock) {
            $lock->release();
        }
    }

    public function testDestructorReleasesLock(): void
    {
        $key = 'lock-test:destructor:'.uniqid();

        $held = new Lock($this->adapter(), $key, 5.0);
        $this->assertTrue($held->acquire());
        unset($held); // trigger destructor

        $other = new Lock($this->adapter(), $key, 5.0);
        $this->assertTrue($other->acquire(), 'Lock should be free after destructor ran');
        $other->release();
    }

    public function testGetName(): void
    {
        $this->assertSame('redis', $this->adapter()->getName());
    }

    public function testSynchronizedTimeoutThrowsLockAcquireException(): void
    {
        $key = $this->key();
        $held = new Lock($this->adapter(), $key, 5.0);
        $other = new Lock($this->adapter(), $key, 5.0);

        $this->assertTrue($held->acquire());

        $callbackRan = false;
        $thrown = null;
        try {
            $other->synchronized(
                function () use (&$callbackRan) {
                    $callbackRan = true;
                },
                blocking: true,
                waitTimeout: 0.2,
                retryDelay: 0.05,
            );
        } catch (LockAcquireException $e) {
            $thrown = $e;
        }

        $held->release();

        $this->assertFalse($callbackRan, 'Callback must not run when acquire times out');
        $this->assertInstanceOf(LockAcquireException::class, $thrown);
        $this->assertStringContainsString($key, $thrown->getMessage());
    }

    public function testDestructorSwallowsBackendErrors(): void
    {
        // Custom adapter that throws on delete — simulates Redis being
        // unreachable when the destructor tries to clean up. The destructor's
        // try/catch must swallow this; PHP must NOT surface the exception
        // during garbage collection.
        $adapter = new class implements Adapter
        {
            public bool $deleteCalled = false;

            public function save(string $key, float $ttl): ?string
            {
                return 'fake-token';
            }

            public function delete(string $key, string $token): bool
            {
                $this->deleteCalled = true;
                throw new \RedisException('Redis unreachable');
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
                return 'throwing';
            }
        };

        $lock = new Lock($adapter, 'lock-test:destructor-error:'.uniqid(), 5.0);
        $this->assertTrue($lock->acquire());

        // Triggers __destruct(); the test passes iff no exception escapes.
        unset($lock);

        $this->assertTrue($adapter->deleteCalled, 'Destructor should attempt cleanup');
    }
}
