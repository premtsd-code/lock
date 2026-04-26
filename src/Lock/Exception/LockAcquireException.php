<?php

namespace Utopia\Lock\Exception;

/**
 * Thrown when a lock cannot be acquired due to a hard backend failure
 * (e.g. Redis unreachable) or when synchronized() exceeds its wait budget.
 *
 * Note: a non-blocking acquire() that simply loses the race returns false —
 * it does NOT throw this exception.
 */
class LockAcquireException extends LockException
{
}
