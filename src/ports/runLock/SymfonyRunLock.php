<?php

declare(strict_types=1);

namespace wwwision\commandJobs\ports\runLock;

use Closure;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\Lock;
use Symfony\Component\Lock\PersistingStoreInterface;

final class SymfonyRunLock implements RunLock
{
    private readonly Lock $lock;

    private float $lastRenewal = 0.0;

    private float $lastRenewalAttempt = 0.0;

    private bool $lost = false;

    /**
     * @param float $timeToLive Number of seconds after which the lock expires if it is not renewed (only applies to stores that support expiration)
     * @param float $renewalInterval Number of seconds between two renewals
     * @param float $retryInterval Number of seconds between two attempts to acquire the lock, or to renew it after a failure
     * @param Closure(): void|null $onRenewalError Invoked if the store failed to renew the lock, e.g. to re-establish its connection
     */
    public function __construct(
        PersistingStoreInterface $store,
        string $name,
        private readonly float $timeToLive = 60.0,
        private readonly float $renewalInterval = 15.0,
        private readonly float $retryInterval = 1.0,
        private readonly Closure|null $onRenewalError = null,
    ) {
        $this->lock = new Lock(new Key($name), $store, $this->timeToLive, autoRelease: false);
    }

    public function tryAcquire(): bool
    {
        try {
            $acquired = $this->lock->acquire();
        } catch (LockAcquiringException) {
            // Database stores create their table on demand, which fails if another process does the same simultaneously
            $this->sleep();
            $acquired = $this->lock->acquire();
        }
        if ($acquired) {
            $this->lost = false;
            $this->lastRenewal = $this->lastRenewalAttempt = microtime(true);
        }
        return $acquired;
    }

    public function acquire(): void
    {
        while (!$this->tryAcquire()) {
            $this->sleep();
        }
    }

    public function renew(): void
    {
        $now = microtime(true);
        if ($this->lost || $now - $this->lastRenewal < $this->renewalInterval || $now - $this->lastRenewalAttempt < $this->retryInterval) {
            return;
        }
        $this->attemptRenewal();
    }

    public function isHeld(): bool
    {
        while (!$this->lost && !$this->attemptRenewal()) {
            if (microtime(true) - $this->lastRenewal >= $this->timeToLive) {
                $this->lost = true;
                break;
            }
            $this->sleep();
        }
        return !$this->lost;
    }

    public function release(): void
    {
        try {
            $this->lock->release();
        } catch (LockReleasingException) {
            // The lock will expire eventually
        }
    }

    private function attemptRenewal(): bool
    {
        $this->lastRenewalAttempt = microtime(true);
        try {
            $this->lock->refresh();
        } catch (LockConflictedException) {
            $this->lost = true;
            return false;
        } catch (LockAcquiringException) {
            // The store might be unavailable temporarily, so this does not mean that the lock is lost
            if ($this->onRenewalError !== null) {
                ($this->onRenewalError)();
            }
            return false;
        }
        $this->lastRenewal = microtime(true);
        return true;
    }

    private function sleep(): void
    {
        usleep((int)($this->retryInterval * 1_000_000));
    }
}
