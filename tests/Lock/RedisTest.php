<?php

namespace Utopia\Tests;

use Redis;
use Utopia\Lock\Adapter;
use Utopia\Lock\Adapter\Redis as RedisAdapter;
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
}
