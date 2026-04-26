<?php

namespace Utopia\Lock;

interface Adapter
{
    /**
     * Attempt to store a lock for the given key with the given TTL.
     *
     * @param  string  $key
     * @param  float  $ttl Seconds.
     * @return string|null Ownership token on success, null on conflict.
     */
    public function save(string $key, float $ttl): ?string;

    /**
     * Release the lock iff $token is the current owner.
     *
     * @param  string  $key
     * @param  string  $token
     * @return bool True iff we owned the lock and successfully removed it.
     */
    public function delete(string $key, string $token): bool;

    /**
     * Extend the TTL iff $token is the current owner.
     *
     * @param  string  $key
     * @param  string  $token
     * @param  float  $ttl Seconds.
     * @return bool True iff we still owned the lock and extended its TTL.
     */
    public function extend(string $key, string $token, float $ttl): bool;

    /**
     * Check whether the given token is the current owner of the lock.
     */
    public function exists(string $key, string $token): bool;

    /**
     * Remaining TTL in seconds if the token owns the lock; null otherwise.
     */
    public function getRemainingTtl(string $key, string $token): ?float;

    public function getName(): string;
}
