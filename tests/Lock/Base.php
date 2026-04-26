<?php

namespace Utopia\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Utopia\Lock\Adapter;
use Utopia\Lock\Exception\LockAcquireException;
use Utopia\Lock\Lock;

abstract class Base extends TestCase
{
    /**
     * Each concrete adapter test provides a fresh adapter.
     * Must be callable repeatedly so tests can exercise conflicts.
     */
    abstract protected function adapter(): Adapter;

    /**
     * A key unique to the current test, to keep tests order-independent.
     */
    protected function key(): string
    {
        return 'lock-test:'.$this->getName().':'.uniqid();
    }

    public function testAcquireReturnsTrueWhenFree(): void
    {
        $lock = new Lock($this->adapter(), $this->key(), 5.0);

        $this->assertTrue($lock->acquire());
        $this->assertTrue($lock->isAcquired());
        $lock->release();
    }

    public function testReleaseIsIdempotent(): void
    {
        $lock = new Lock($this->adapter(), $this->key(), 5.0);

        $lock->acquire();
        $lock->release();
        $lock->release();

        $this->assertFalse($lock->isAcquired());
    }

    public function testSynchronizedRunsCallback(): void
    {
        $lock = new Lock($this->adapter(), $this->key(), 5.0);

        $result = $lock->synchronized(fn () => 'callback-value');

        $this->assertSame('callback-value', $result);
        $this->assertFalse($lock->isAcquired());
    }

    public function testSynchronizedReleasesOnException(): void
    {
        $lock = new Lock($this->adapter(), $this->key(), 5.0);

        $thrown = null;
        try {
            $lock->synchronized(function (): void {
                throw new RuntimeException('kaboom');
            });
        } catch (RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(RuntimeException::class, $thrown);
        $this->assertSame('kaboom', $thrown->getMessage());
        $this->assertFalse($lock->isAcquired());
    }

    public function testAcquireTwiceOnSameInstanceThrows(): void
    {
        $lock = new Lock($this->adapter(), $this->key(), 5.0);

        $this->assertTrue($lock->acquire());

        $this->expectException(LockAcquireException::class);
        try {
            $lock->acquire();
        } finally {
            $lock->release();
        }
    }

    public function testRefreshReturnsFalseWhenNotAcquired(): void
    {
        $lock = new Lock($this->adapter(), $this->key(), 5.0);

        $this->assertFalse($lock->refresh());
    }

    public function testReleaseReturnsFalseWhenNotAcquired(): void
    {
        $lock = new Lock($this->adapter(), $this->key(), 5.0);

        $this->assertFalse($lock->release());
    }

    public function testReleaseReturnsTrueOnSuccess(): void
    {
        $lock = new Lock($this->adapter(), $this->key(), 5.0);

        $lock->acquire();
        $this->assertTrue($lock->release());
    }

    public function testEmptyKeyRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Lock($this->adapter(), '', 5.0);
    }

    public function testNonPositiveTtlRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Lock($this->adapter(), 'x', 0.0);
    }

    public function testGetRemainingLifetimeNullWhenNotAcquired(): void
    {
        $lock = new Lock($this->adapter(), $this->key(), 5.0);

        $this->assertNull($lock->getRemainingLifetime());
    }
}
