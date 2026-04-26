<?php

namespace Utopia\Lock\Exception;

/**
 * Thrown only on hard release/refresh failures — i.e. the backend is
 * unreachable. Soft failures (lock already gone, never acquired, ownership
 * lost server-side) return `false` from release()/refresh() rather than
 * throwing.
 */
class LockReleaseException extends LockException
{
}
