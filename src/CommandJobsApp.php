<?php

declare(strict_types=1);

namespace wwwision\commandJobs;

use Closure;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Throwable;
use wwwision\commandJobs\commandDefinition\CommandDefinition;
use wwwision\commandJobs\commandDefinition\CommandDefinitionId;
use wwwision\commandJobs\commandDefinition\CommandDefinitionOptions;
use wwwision\commandJobs\commandDefinition\CommandWithArguments;
use wwwision\commandJobs\commandJob\CommandJob;
use wwwision\commandJobs\commandJob\CommandJobId;
use wwwision\commandJobs\commandJobsEvent\CommandExecuted;
use wwwision\commandJobs\commandJobsEvent\CommandJobsEvent;
use wwwision\commandJobs\commandJobsEvent\RunEnded;
use wwwision\commandJobs\commandJobsEvent\RunSkipped;
use wwwision\commandJobs\commandJobsEvent\RunStarted;
use wwwision\commandJobs\commandJobsEvent\RunWaiting;
use wwwision\commandJobs\commandResult\CommandResult;
use wwwision\commandJobs\commandResult\CommandResults;
use wwwision\commandJobs\ports\commandDefinitionRepository\CommandDefinitionRepository;
use wwwision\commandJobs\ports\commandExecutor\CommandExecutor;
use wwwision\commandJobs\ports\commandExecutor\CommandExecutorEvent;
use wwwision\commandJobs\ports\commandExecutor\CommandHeartbeat;
use wwwision\commandJobs\ports\commandExecutor\ObservableCommandExecutor;
use wwwision\commandJobs\ports\commandJobRepository\CommandJobRepository;
use wwwision\commandJobs\ports\commandResultRepository\CommandResultRepository;
use wwwision\commandJobs\ports\runLock\RunLock;
use wwwision\commandJobs\ports\runLock\RunLockLost;

final class CommandJobsApp
{
    /**
     * @var array<Closure(CommandJobsEvent): void>
     */
    private array $eventHandlers = [];

    private bool $runActive = false;

    private bool $interrupted = false;

    public function __construct(
        private readonly CommandDefinitionRepository $commandDefinitionRepository,
        private readonly CommandJobRepository $commandJobRepository,
        private readonly CommandResultRepository $commandResultRepository,
        private readonly CommandExecutor $commandExecutor,
        private readonly ClockInterface $clock,
        private readonly RunLock|null $runLock = null,
    ) {
        if ($this->commandExecutor instanceof ObservableCommandExecutor) {
            $this->commandExecutor->onEvent($this->handleCommandExecutorEvent(...));
        }
    }

    /**
     * @param Closure(CommandJobsEvent): void $callback
     */
    public function onEvent(Closure $callback): void
    {
        $this->eventHandlers[] = $callback;
    }

    /**
     * @return list<string>
     */
    public function commandDefinitionIds(): array
    {
        return $this->commandDefinitionRepository->getAll()->map(fn (CommandDefinition $commandDefinition) => $commandDefinition->id->value);
    }

    /**
     * @param bool $wait Whether to wait if another run is active. Otherwise, no jobs are executed in this case (only applies if a {@see RunLock} is configured)
     */
    public function runPendingJobs(bool $stopOnError, bool $wait = true): CommandResults
    {
        $this->runActive = true;
        $this->interrupted = false;
        try {
            return $this->runPendingJobsWithLock($stopOnError, $wait);
        } finally {
            $this->runActive = false;
        }
    }

    /**
     * Stop the active run: The running command is stopped and its job is stored as failed, no further jobs are executed and {@see runPendingJobs()} throws a {@see RunInterrupted} exception
     *
     * This only sets a flag, so it can safely be invoked from a signal handler. It has no effect if no run is active.
     * If the run is still waiting for another one, it ends as soon as it has acquired the lock.
     * If the {@see CommandExecutor} is not an {@see ObservableCommandExecutor}, the running command is completed first
     */
    public function interrupt(): void
    {
        if ($this->runActive) {
            $this->interrupted = true;
        }
    }

    private function runPendingJobsWithLock(bool $stopOnError, bool $wait): CommandResults
    {
        if ($this->runLock === null) {
            return $this->executePendingJobs($stopOnError);
        }
        if (!$this->runLock->tryAcquire()) {
            if (!$wait) {
                $this->dispatch(new RunSkipped());
                return CommandResults::fromArray([]);
            }
            $this->dispatch(new RunWaiting());
            $this->runLock->acquire();
        }
        try {
            return $this->executePendingJobs($stopOnError);
        } finally {
            $this->runLock->release();
        }
    }

    private function executePendingJobs(bool $stopOnError): CommandResults
    {
        $appliedCommands = $this->commandResultRepository->getAll()->withoutFailed()->getCommandJobIds();
        $pendingCommands = $this->commandJobRepository->getAll()->filter(fn (CommandJob $commandJob) => !$appliedCommands->contain($commandJob->id));
        $this->dispatch(new RunStarted($pendingCommands));
        $commandResults = [];
        foreach ($pendingCommands as $commandJob) {
            $this->throwIfInterrupted();
            $commandResult = $this->executeCommand($commandJob);
            $commandResults[] = $commandResult;
            $this->throwIfInterrupted();
            if ($stopOnError && !$commandResult->success) {
                break;
            }
            if ($this->runLock !== null && !$this->runLock->isHeld()) {
                throw new RunLockLost(sprintf('The lock was lost while running job "%s", stopping because another run might be active', $commandJob->id->value), 1796297400);
            }
        }
        $result = CommandResults::fromArray($commandResults);
        $this->dispatch(new RunEnded($result));
        return $result;
    }

    public function addCommandDefinition(CommandDefinitionId $commandDefinitionId, string $description, CommandWithArguments $commandWithArguments, CommandDefinitionOptions $options): CommandDefinition
    {
        $existingCommandDefinition = $this->commandDefinitionRepository->findById($commandDefinitionId);
        if ($existingCommandDefinition !== null) {
            throw new InvalidArgumentException(sprintf('Command definition "%s" already exists.', $commandDefinitionId->value), 1758629259);
        }
        $commandDefinition = new CommandDefinition($commandDefinitionId, $description, $commandWithArguments, $options);
        $this->commandDefinitionRepository->add($commandDefinition);
        return $commandDefinition;
    }

    public function addCommandJob(CommandDefinitionId $commandDefinitionId): CommandJob
    {
        $commandDefinition = $this->commandDefinitionRepository->findById($commandDefinitionId);
        if ($commandDefinition === null) {
            throw new InvalidArgumentException(sprintf('Command definition "%s" does not exist.', $commandDefinitionId->value), 1758627579);
        }
        $commandJob = new CommandJob(CommandJobId::fromDateTime($this->clock->now()), $commandDefinitionId);
        $this->commandJobRepository->add($commandJob);
        return $commandJob;
    }

    private function executeCommand(CommandJob $commandJob): CommandResult
    {
        $commandDefinition = $this->commandDefinitionRepository->findById($commandJob->commandDefinitionId);
        if ($commandDefinition === null) {
            throw new RuntimeException(sprintf('Failed to find command definition with id "%s"', $commandJob->commandDefinitionId->value), 1758624333);
        }
        $executionTime = $this->clock->now();
        try {
            $output = trim($this->commandExecutor->run($commandDefinition->cmd, $commandDefinition->options));
            $commandResult = new CommandResult(
                commandJobId: $commandJob->id,
                commandDefinitionId: $commandDefinition->id,
                executionTime: $executionTime,
                executionDurationInMilliseconds: (int)(round(($this->clock->now()->format('U.u') - $executionTime->format('U.u')) * 1000)),
                success: true,
                output: $output,
            );
        } catch (Throwable $e) {
            $commandResult = new CommandResult(
                commandJobId: $commandJob->id,
                commandDefinitionId: $commandDefinition->id,
                executionTime: $executionTime,
                executionDurationInMilliseconds: (int)(round(($this->clock->now()->format('U.u') - $executionTime->format('U.u')) * 1000)),
                success: false,
                output: $e->getMessage(),
            );
        }
        $this->commandResultRepository->add($commandResult);
        $this->dispatch(new CommandExecuted($commandResult, $commandDefinition));
        return $commandResult;
    }

    private function handleCommandExecutorEvent(CommandExecutorEvent $event): void
    {
        // The executor might be shared with other instances, so events that don't belong to a run of this one are ignored
        if (!$this->runActive || !$event instanceof CommandHeartbeat) {
            return;
        }
        $this->throwIfInterrupted();
        $this->runLock?->renew();
    }

    private function throwIfInterrupted(): void
    {
        if ($this->interrupted) {
            throw new RunInterrupted('The run was interrupted', 1796371200);
        }
    }

    private function dispatch(CommandJobsEvent $commandJobsEvent): void
    {
        foreach ($this->eventHandlers as $eventHandler) {
            $eventHandler($commandJobsEvent);
        }
    }
}
