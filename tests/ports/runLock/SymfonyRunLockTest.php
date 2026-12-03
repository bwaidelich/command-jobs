<?php

declare(strict_types=1);

namespace wwwision\commandJobs\tests\ports\runLock;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;
use wwwision\commandJobs\ports\runLock\SymfonyRunLock;

#[CoversClass(SymfonyRunLock::class)]
final class SymfonyRunLockTest extends TestCase
{
    public function test_lock_can_only_be_acquired_once_until_it_is_released(): void
    {
        $store = self::createExpiringStore();
        $lock1 = new SymfonyRunLock($store, 'some-name');
        $lock2 = new SymfonyRunLock($store, 'some-name');

        self::assertTrue($lock1->tryAcquire());
        self::assertFalse($lock2->tryAcquire());
        $lock1->release();
        self::assertTrue($lock2->tryAcquire());
    }

    public function test_locks_with_different_names_do_not_affect_each_other(): void
    {
        $store = self::createExpiringStore();

        self::assertTrue((new SymfonyRunLock($store, 'some-name'))->tryAcquire());
        self::assertTrue((new SymfonyRunLock($store, 'other-name'))->tryAcquire());
    }

    public function test_renew_prevents_lock_from_expiring(): void
    {
        $store = self::createExpiringStore();
        $lock1 = new SymfonyRunLock($store, 'some-name', timeToLive: 0.3, renewalInterval: 0.05, retryInterval: 0.01);
        $lock2 = new SymfonyRunLock($store, 'some-name');
        $lock1->tryAcquire();
        $end = microtime(true) + 0.6;
        while (microtime(true) < $end) {
            $lock1->renew();
            usleep(10_000);
        }

        self::assertFalse($lock2->tryAcquire());
        self::assertTrue($lock1->isHeld());
    }

    public function test_renew_respects_the_renewal_interval(): void
    {
        $store = self::createExpiringStore();
        $lock = new SymfonyRunLock($store, 'some-name');
        $lock->tryAcquire();
        $renewalsBefore = $store->renewals;
        $lock->renew();
        $lock->renew();

        self::assertSame($renewalsBefore, $store->renewals);
    }

    public function test_lock_is_lost_if_it_was_taken_over_and_release_does_not_affect_the_new_owner(): void
    {
        $store = self::createExpiringStore();
        $lock1 = new SymfonyRunLock($store, 'some-name', timeToLive: 0.05);
        $lock2 = new SymfonyRunLock($store, 'some-name');
        $lock1->tryAcquire();
        usleep(100_000);

        self::assertTrue($lock2->tryAcquire());
        self::assertFalse($lock1->isHeld());
        $lock1->release();
        self::assertTrue($lock2->isHeld());
    }

    public function test_lock_is_still_held_after_a_temporary_failure(): void
    {
        $store = self::createExpiringStore();
        $errors = 0;
        $lock = new SymfonyRunLock($store, 'some-name', timeToLive: 5, renewalInterval: 0, retryInterval: 0.001, onRenewalError: static function () use (&$errors) {
            $errors++;
        });
        $lock->tryAcquire();
        $store->failures = 3;
        $lock->renew();

        self::assertTrue($lock->isHeld());
        self::assertSame(3, $errors);
    }

    public function test_lock_is_lost_if_it_cannot_be_renewed_in_time(): void
    {
        $store = self::createExpiringStore();
        $lock = new SymfonyRunLock($store, 'some-name', timeToLive: 0.1, retryInterval: 0.01);
        $lock->tryAcquire();
        $store->failures = PHP_INT_MAX;

        self::assertFalse($lock->isHeld());
    }

    /**
     * An in-memory store with expiring locks that can simulate failures
     */
    private static function createExpiringStore(): PersistingStoreInterface
    {
        return new class implements PersistingStoreInterface {
            public int $failures = 0;
            public int $renewals = 0;

            /** @var array<string, array{owner: int, expiration: float}> */
            private array $locks = [];

            public function save(Key $key): void
            {
                $lock = $this->locks[(string)$key] ?? null;
                if ($lock !== null && $lock['owner'] !== spl_object_id($key) && $lock['expiration'] > microtime(true)) {
                    throw new LockConflictedException();
                }
                $this->locks[(string)$key] = ['owner' => spl_object_id($key), 'expiration' => microtime(true) + 300];
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
                if ($this->failures > 0) {
                    $this->failures--;
                    throw new RuntimeException('Store is not available');
                }
                if (!$this->exists($key)) {
                    throw new LockConflictedException();
                }
                $this->renewals++;
                $this->locks[(string)$key]['expiration'] = microtime(true) + $ttl;
            }

            public function delete(Key $key): void
            {
                if (($this->locks[(string)$key]['owner'] ?? null) === spl_object_id($key)) {
                    unset($this->locks[(string)$key]);
                }
            }

            public function exists(Key $key): bool
            {
                $lock = $this->locks[(string)$key] ?? null;
                return $lock !== null && $lock['owner'] === spl_object_id($key) && $lock['expiration'] > microtime(true);
            }
        };
    }
}
