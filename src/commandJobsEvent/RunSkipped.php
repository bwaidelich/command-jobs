<?php

declare(strict_types=1);

namespace wwwision\commandJobs\commandJobsEvent;

final readonly class RunSkipped implements CommandJobsEvent
{
    public function severity(): CommandJobsEventSeverity
    {
        return CommandJobsEventSeverity::INFO;
    }

    public function __toString(): string
    {
        return 'run skipped (another run is active)';
    }
}
