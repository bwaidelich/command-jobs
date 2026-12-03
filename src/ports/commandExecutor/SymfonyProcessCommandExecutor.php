<?php

declare(strict_types=1);

namespace wwwision\commandJobs\ports\commandExecutor;

use Closure;
use RuntimeException;
use Symfony\Component\Process\Process;
use wwwision\commandJobs\commandDefinition\CommandDefinitionOptions;
use wwwision\commandJobs\commandDefinition\CommandWithArguments;

final readonly class SymfonyProcessCommandExecutor implements CommandExecutor
{
    /**
     * @param Closure(): void|null $whileRunning Invoked frequently while a command is running, e.g. to renew a lock
     */
    public function __construct(
        private Closure|null $whileRunning = null,
    ) {
    }

    public function run(CommandWithArguments $command, CommandDefinitionOptions $options): string
    {
        $process = new Process($command->toArray());
        if ($options->timeout !== null) {
            $process->setTimeout($options->timeout);
        }
        $receivedOutput = false;
        $process->start(function ($type, $buffer) use (&$receivedOutput) {
            if ($type === Process::ERR) {
                throw new RuntimeException($buffer);
            }
            $receivedOutput = true;
        });
        while ($process->isRunning()) {
            $process->checkTimeout();
            if ($this->whileRunning !== null) {
                ($this->whileRunning)();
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
