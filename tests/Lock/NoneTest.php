<?php

namespace Utopia\Tests;

use Utopia\Lock\Adapter;
use Utopia\Lock\Adapter\None as NoneAdapter;
use Utopia\Lock\Lock;

class NoneTest extends Base
{
    protected function adapter(): Adapter
    {
        return new NoneAdapter();
    }

    public function testNoneAlwaysGrants(): void
    {
        // Unlike a real adapter, None grants the lock even when already held
        // by another Lock instance. This is intentional — None is fail-open.
        $key = $this->key();
        $a = new Lock($this->adapter(), $key, 5.0);
        $b = new Lock($this->adapter(), $key, 5.0);

        $this->assertTrue($a->acquire());
        $this->assertTrue($b->acquire());

        $a->release();
        $b->release();
    }

    public function testGetName(): void
    {
        $this->assertSame('none', $this->adapter()->getName());
    }
}
