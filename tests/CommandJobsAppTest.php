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
use wwwision\commandJobs\ports\commandJobRepository\CommandJobRepository;
use wwwision\commandJobs\ports\commandResultRepository\CommandResultRepository;
use wwwision\commandJobs\ports\runLock\RunLock;
use wwwision\commandJobs\ports\runLock\RunLockLost;

#[CoversClass(CommandJobsApp::class)]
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

    private function createApp(RunLock|null $lock): CommandJobsApp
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
        $app = new CommandJobsApp($definitionRepository, $jobRepository, $resultRepository, $this->createStub(CommandExecutor::class), $clock, $lock);
        $app->onEvent(function (CommandJobsEvent $event): void {
            $this->events[] = $event::class;
        });
        return $app;
    }
}
