<?php

declare(strict_types=1);

namespace wwwision\commandJobs\ports\runLock;

/**
 * Prevents multiple runs of the same jobs from overlapping
 */
interface RunLock
{
    /**
     * Try to acquire the lock without waiting for it
     *
     * @return bool false if the lock is currently held by another run
     */
    public function tryAcquire(): bool;

    /**
     * Acquire the lock and wait for it as long as it is held by another run
     */
    public function acquire(): void;

    /**
     * Prevent the lock from expiring. This is expected to be called frequently while a command is running, and it must not throw
     */
    public function renew(): void;

    /**
     * Whether the lock is still held by this run
     */
    public function isHeld(): bool;

    /**
     * Release the lock. This must not throw and must not affect the lock if it is held by another run in the meantime
     */
    public function release(): void;
}
