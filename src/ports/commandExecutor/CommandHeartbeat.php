<?php

declare(strict_types=1);

namespace wwwision\commandJobs\ports\commandExecutor;

/**
 * Dispatched before a command is started and repeatedly while it is running
 */
final readonly class CommandHeartbeat implements CommandExecutorEvent
{
}
