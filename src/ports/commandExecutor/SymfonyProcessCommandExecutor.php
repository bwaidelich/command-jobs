<?php

declare(strict_types=1);

namespace wwwision\commandJobs\ports\commandExecutor;

use Closure;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;
use wwwision\commandJobs\commandDefinition\CommandDefinitionOptions;
use wwwision\commandJobs\commandDefinition\CommandWithArguments;

final class SymfonyProcessCommandExecutor implements ObservableCommandExecutor
{
    /**
     * Number of seconds a command has to terminate gracefully if it is stopped because an event handler threw an exception
     */
    private const GRACE_PERIOD = 5;

    /**
     * @var array<Closure(CommandExecutorEvent): void>
     */
    private array $eventHandlers = [];

    public function onEvent(Closure $callback): void
    {
        $this->eventHandlers[] = $callback;
    }

    public function run(CommandWithArguments $command, CommandDefinitionOptions $options): string
    {
        $this->dispatch(new CommandHeartbeat());
        $process = new Process($command->toArray());
        if ($options->timeout !== null) {
            $process->setTimeout($options->timeout);
        }
        $receivedOutput = false;
        /** @var bool $stopping */
        $stopping = false;
        $process->start(function ($type, $buffer) use (&$receivedOutput, &$stopping) {
            if ($type === Process::ERR && !$stopping) {
                throw new RuntimeException($buffer);
            }
            $receivedOutput = true;
        });
        while ($process->isRunning()) {
            $process->checkTimeout();
            try {
                $this->dispatch(new CommandHeartbeat());
            } catch (Throwable $e) {
                $stopping = true;
                $process->stop(self::GRACE_PERIOD);
                throw $e;
            }
            // Only pause if there is nothing to read, in order not to slow down commands with a lot of output
            if (!$receivedOutput) {
                usleep(10_000);
            }
            $receivedOutput = false;
        }
        $process->wait();
        if (!$process->isSuccessful()) {
            throw new RuntimeException($process->getOutput());
        }
        return $process->getOutput();
    }

    private function dispatch(CommandExecutorEvent $event): void
    {
        foreach ($this->eventHandlers as $eventHandler) {
            $eventHandler($event);
        }
    }
}
