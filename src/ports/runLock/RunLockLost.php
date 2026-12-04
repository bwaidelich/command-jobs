<?php

declare(strict_types=1);

namespace wwwision\commandJobs\ports\runLock;

use RuntimeException;

final class RunLockLost extends RuntimeException
{
}
