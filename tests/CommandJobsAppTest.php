<?php

declare(strict_types=1);

namespace wwwision\commandJobs\tests;

use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;
use wwwision\commandJobs\commandDefinition\CommandDefinition;
use wwwision\commandJobs\commandDefinition\CommandDefinitionId;
use wwwision\commandJobs\commandDefinition\CommandDefinitionOptions;
use wwwision\commandJobs\commandDefinition\CommandDefinitions;
use wwwision\commandJobs\commandDefinition\CommandWithArguments;
use wwwision\commandJobs\commandJob\CommandJob;
use wwwision\commandJobs\commandJob\CommandJobId;
use wwwision\commandJobs\commandJob\CommandJobs;
use wwwision\commandJobs\CommandJobsApp;
use wwwision\commandJobs\commandJobsEvent\CommandJobsEvent;
use wwwision\commandJobs\commandJobsEvent\RunEnded;
use wwwision\commandJobs\commandJobsEvent\RunSkipped;
use wwwision\commandJobs\commandJobsEvent\RunStarted;
use wwwision\commandJobs\commandJobsEvent\RunWaiting;
use wwwision\commandJobs\commandResult\CommandResult;
use wwwision\commandJobs\commandResult\CommandResults;
use wwwision\commandJobs\ports\commandDefinitionRepository\CommandDefinitionRepository;
use wwwision\commandJobs\ports\commandExecutor\CommandExecutor;
use wwwision\commandJobs\ports\commandExecutor\CommandHeartbeat;
use wwwision\commandJobs\ports\commandExecutor\ObservableCommandExecutor;
use wwwision\commandJobs\ports\commandJobRepository\CommandJobRepository;
use wwwision\commandJobs\ports\commandResultRepository\CommandResultRepository;
use wwwision\commandJobs\ports\runLock\RunLock;
use wwwision\commandJobs\ports\runLock\RunLockLost;
use wwwision\commandJobs\RunInterrupted;

#[CoversClass(CommandJobsApp::class)]
#[CoversClass(RunInterrupted::class)]
#[CoversClass(RunSkipped::class)]
#[CoversClass(RunWaiting::class)]
final class CommandJobsAppTest extends TestCase
{
    private const JOB_1 = '20260101000001';
    private const JOB_2 = '20260101000002';

    /** @var list<CommandResult> */
    private array $storedResults = [];

    /** @var list<class-string<CommandJobsEvent>> */
    private array $events = [];

    public function test_jobs_are_executed_without_lock(): void
    {
        $results = $this->createApp(null)->runPendingJobs(stopOnError: false);

        self::assertCount(2, $results);
        self::assertSame([RunStarted::class, RunEnded::class], $this->runEvents());
    }

    public function test_lock_is_released_after_the_run(): void
    {
        $lock = $this->createLock();
        $results = $this->createApp($lock)->runPendingJobs(stopOnError: false);

        self::assertCount(2, $results);
        self::assertSame(['tryAcquire', 'isHeld', 'isHeld', 'release'], $lock->calls);
    }

    public function test_run_is_skipped_if_another_run_is_active_and_wait_is_false(): void
    {
        $lock = $this->createLock(available: false);
        $results = $this->createApp($lock)->runPendingJobs(stopOnError: false, wait: false);

        self::assertCount(0, $results);
        self::assertSame([], $this->storedResults);
        self::assertSame([RunSkipped::class], $this->runEvents());
        self::assertSame(['tryAcquire'], $lock->calls);
    }

    public function test_pending_jobs_are_determined_after_waiting_for_the_other_run(): void
    {
        $lock = $this->createLock(available: false, onAcquire: fn () => $this->storedResults[] = self::createResult(self::JOB_1));
        $results = $this->createApp($lock)->runPendingJobs(stopOnError: false);

        self::assertSame([self::JOB_2], $results->map(static fn (CommandResult $result) => $result->commandJobId->value));
        self::assertSame([RunWaiting::class, RunStarted::class, RunEnded::class], $this->runEvents());
    }

    public function test_run_stops_after_storing_the_result_if_the_lock_was_lost(): void
    {
        $lock = $this->createLock(held: false);
        try {
            $this->createApp($lock)->runPendingJobs(stopOnError: false);
            self::fail('Expected exception was not thrown');
        } catch (RunLockLost) {
        }

        self::assertSame([self::JOB_1], array_map(static fn (CommandResult $result) => $result->commandJobId->value, $this->storedResults));
        self::assertSame(['tryAcquire', 'isHeld', 'release'], $lock->calls);
    }

    public function test_lock_is_released_if_the_run_fails_unexpectedly(): void
    {
        $lock = $this->createLock();
        $app = $this->createApp($lock);
        $app->onEvent(static fn () => throw new RuntimeException('some error'));
        try {
            $app->runPendingJobs(stopOnError: false);
            self::fail('Expected exception was not thrown');
        } catch (RuntimeException $e) {
            self::assertSame('some error', $e->getMessage());
        }

        self::assertSame(['tryAcquire', 'release'], $lock->calls);
    }

    public function test_heartbeats_renew_the_lock(): void
    {
        $lock = $this->createLock();
        $this->createApp($lock, self::createObservableExecutor())->runPendingJobs(stopOnError: false);

        self::assertSame(['tryAcquire', 'renew', 'renew', 'isHeld', 'renew', 'renew', 'isHeld', 'release'], $lock->calls);
    }

    public function test_heartbeats_of_other_apps_that_share_the_executor_are_ignored(): void
    {
        $executor = self::createObservableExecutor();
        $lock = $this->createLock();
        $this->createApp($lock, $executor);
        $this->createApp(null, $executor)->runPendingJobs(stopOnError: false);

        self::assertSame([], $lock->calls);
    }

    public function test_interrupt_stops_the_command_and_the_run(): void
    {
        $lock = $this->createLock();
        $app = null;
        $app = $this->createApp($lock, self::createObservableExecutor(static function () use (&$app) {
            $app->interrupt();
        }));
        self::assertRunIsInterrupted($app);

        self::assertCount(1, $this->storedResults);
        self::assertFalse($this->storedResults[0]->success);
        self::assertSame('The run was interrupted', $this->storedResults[0]->output);
        self::assertSame('release', end($lock->calls));
    }

    public function test_interrupt_completes_the_command_if_the_executor_is_not_observable(): void
    {
        $app = null;
        $executor = $this->createStub(CommandExecutor::class);
        $executor->method('run')->willReturnCallback(static function () use (&$app) {
            $app->interrupt();
            return 'completed';
        });
        $app = $this->createApp(null, $executor);
        self::assertRunIsInterrupted($app);

        self::assertCount(1, $this->storedResults);
        self::assertTrue($this->storedResults[0]->success);
    }

    public function test_no_jobs_are_executed_if_the_run_was_interrupted_while_waiting(): void
    {
        $app = null;
        $lock = $this->createLock(available: false, onAcquire: static function () use (&$app) {
            $app->interrupt();
        });
        $app = $this->createApp($lock);
        self::assertRunIsInterrupted($app);

        self::assertSame([], $this->storedResults);
        self::assertSame(['tryAcquire', 'acquire', 'release'], $lock->calls);
    }

    public function test_interrupt_has_no_effect_if_no_run_is_active(): void
    {
        $app = $this->createApp(null);
        $app->interrupt();

        self::assertCount(2, $app->runPendingJobs(stopOnError: false));
    }

    private static function assertRunIsInterrupted(CommandJobsApp $app): void
    {
        try {
            $app->runPendingJobs(stopOnError: false);
            self::fail('Expected exception was not thrown');
        } catch (RunInterrupted) {
        }
    }

    /**
     * @return list<class-string<CommandJobsEvent>>
     */
    private function runEvents(): array
    {
        return array_values(array_filter($this->events, static fn (string $event) => str_contains($event, '\\Run')));
    }

    private static function createResult(string $jobId): CommandResult
    {
        return new CommandResult(CommandJobId::fromString($jobId), CommandDefinitionId::fromString('some-definition'), new DateTimeImmutable(), 0, true, '');
    }

    private function createLock(bool $available = true, bool $held = true, Closure|null $onAcquire = null): RunLock
    {
        return new class ($available, $held, $onAcquire) implements RunLock {
            /** @var list<string> */
            public array $calls = [];

            public function __construct(private readonly bool $available, private readonly bool $held, private readonly Closure|null $onAcquire)
            {
            }

            public function tryAcquire(): bool
            {
                $this->calls[] = 'tryAcquire';
                return $this->available;
            }

            public function acquire(): void
            {
                $this->calls[] = 'acquire';
                if ($this->onAcquire !== null) {
                    ($this->onAcquire)();
                }
            }

            public function renew(): void
            {
                $this->calls[] = 'renew';
            }

            public function isHeld(): bool
            {
                $this->calls[] = 'isHeld';
                return $this->held;
            }

            public function release(): void
            {
                $this->calls[] = 'release';
            }
        };
    }

    /**
     * @param Closure(): void|null $whileRunning invoked between two heartbeats
     */
    private static function createObservableExecutor(Closure|null $whileRunning = null): ObservableCommandExecutor
    {
        return new class ($whileRunning) implements ObservableCommandExecutor {
            /** @var list<Closure> */
            private array $callbacks = [];

            public function __construct(private readonly Closure|null $whileRunning)
            {
            }

            public function onEvent(Closure $callback): void
            {
                $this->callbacks[] = $callback;
            }

            public function run(CommandWithArguments $command, CommandDefinitionOptions $options): string
            {
                $this->heartbeat();
                if ($this->whileRunning !== null) {
                    ($this->whileRunning)();
                }
                $this->heartbeat();
                return 'completed';
            }

            private function heartbeat(): void
            {
                foreach ($this->callbacks as $callback) {
                    $callback(new CommandHeartbeat());
                }
            }
        };
    }

    private function createApp(RunLock|null $lock, CommandExecutor|null $executor = null): CommandJobsApp
    {
        $definitionId = CommandDefinitionId::fromString('some-definition');
        $definition = new CommandDefinition($definitionId, 'Some description', CommandWithArguments::fromParts(['some-command']), CommandDefinitionOptions::create());
        $definitionRepository = $this->createStub(CommandDefinitionRepository::class);
        $definitionRepository->method('getAll')->willReturn(CommandDefinitions::fromArray([$definition]));
        $definitionRepository->method('findById')->willReturn($definition);
        $jobRepository = $this->createStub(CommandJobRepository::class);
        $jobRepository->method('getAll')->willReturn(CommandJobs::fromArray([
            new CommandJob(CommandJobId::fromString(self::JOB_1), $definitionId),
            new CommandJob(CommandJobId::fromString(self::JOB_2), $definitionId),
        ]));
        $resultRepository = $this->createStub(CommandResultRepository::class);
        $resultRepository->method('getAll')->willReturnCallback(fn () => CommandResults::fromArray($this->storedResults));
        $resultRepository->method('add')->willReturnCallback(function (CommandResult $result): void {
            $this->storedResults[] = $result;
        });
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable());
        $app = new CommandJobsApp($definitionRepository, $jobRepository, $resultRepository, $executor ?? $this->createStub(CommandExecutor::class), $clock, $lock);
        $app->onEvent(function (CommandJobsEvent $event): void {
            $this->events[] = $event::class;
        });
        return $app;
    }
}
