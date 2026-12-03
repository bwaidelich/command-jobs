<?php

declare(strict_types=1);

namespace wwwision\commandJobs\ports\commandExecutor;

use Closure;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;
use wwwision\commandJobs\commandDefinition\CommandDefinitionOptions;
use wwwision\commandJobs\commandDefinition\CommandWithArguments;

final readonly class SymfonyProcessCommandExecutor implements CommandExecutor
{
    /**
     * Number of seconds a command has to terminate gracefully if it is stopped by the callback
     */
    private const GRACE_PERIOD = 5;

    /**
     * @param Closure(): void|null $whileRunning Invoked before a command is started and frequently while it is running, e.g. to renew a lock. If it throws an exception, the command is stopped
     */
    public function __construct(
        private Closure|null $whileRunning = null,
    ) {
    }

    public function run(CommandWithArguments $command, CommandDefinitionOptions $options): string
    {
        if ($this->whileRunning !== null) {
            ($this->whileRunning)();
        }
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
            if ($this->whileRunning !== null) {
                try {
                    ($this->whileRunning)();
                } catch (Throwable $e) {
                    $stopping = true;
                    $process->stop(self::GRACE_PERIOD);
                    throw $e;
                }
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
}
