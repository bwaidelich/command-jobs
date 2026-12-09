<?php

declare(strict_types=1);

namespace wwwision\commandJobs\ports\commandExecutor;

use Closure;

/**
 * Optional extension of the {@see CommandExecutor} that allows locks to be renewed and runs to be interrupted while a command is running
 *
 * Implementations have to dispatch a {@see CommandHeartbeat} before a command is started and at least every few seconds while it is running.
 * If a callback throws an exception, the command must not be started, or must be stopped if it is running already, and the exception has to be rethrown.
 */
interface ObservableCommandExecutor extends CommandExecutor
{
    /**
     * @param Closure(CommandExecutorEvent): void $callback
     */
    public function onEvent(Closure $callback): void;
}
