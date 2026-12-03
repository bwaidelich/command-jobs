<?php

declare(strict_types=1);

namespace wwwision\commandJobs\ports\commandExecutor;

use RuntimeException;

final class CommandInterrupted extends RuntimeException
{
    public function __construct(
        public readonly int $signal,
    ) {
        parent::__construct(sprintf('Interrupted by signal %d', $signal), 1796299200);
    }
}
