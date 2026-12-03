<?php

declare(strict_types=1);

namespace wwwision\commandJobs\commandJobsEvent;

final readonly class RunWaiting implements CommandJobsEvent
{
    public function severity(): CommandJobsEventSeverity
    {
        return CommandJobsEventSeverity::INFO;
    }

    public function __toString(): string
    {
        return 'waiting for another run to finish';
    }
}
