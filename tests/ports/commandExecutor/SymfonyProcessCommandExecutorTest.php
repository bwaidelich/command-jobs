<?php

declare(strict_types=1);

namespace wwwision\commandJobs\tests\ports\commandExecutor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use wwwision\commandJobs\commandDefinition\CommandDefinitionOptions;
use wwwision\commandJobs\commandDefinition\CommandWithArguments;
use wwwision\commandJobs\ports\commandExecutor\SymfonyProcessCommandExecutor;

#[CoversClass(SymfonyProcessCommandExecutor::class)]
final class SymfonyProcessCommandExecutorTest extends TestCase
{
    public function test_run_returns_complete_output(): void
    {
        self::assertSame(5_000_000, strlen($this->runPhp('echo str_repeat("x", 5_000_000);')));
    }

    public function test_run_invokes_callback_while_command_is_running(): void
    {
        $invocations = 0;
        $this->runPhp('usleep(300_000);', whileRunning: static function () use (&$invocations) {
            $invocations++;
        });
        self::assertGreaterThan(3, $invocations);
    }

    public function test_run_fails_if_exit_code_is_not_zero(): void
    {
        $this->expectExceptionObject(new RuntimeException('some output'));
        $this->runPhp('echo "some output"; exit(1);');
    }

    public function test_run_fails_if_command_writes_to_stderr(): void
    {
        $this->expectExceptionObject(new RuntimeException('some error'));
        $this->runPhp('fwrite(STDERR, "some error");');
    }

    public function test_run_fails_if_timeout_is_exceeded(): void
    {
        $this->expectException(ProcessTimedOutException::class);
        $this->runPhp('sleep(10);', timeout: 1);
    }

    private function runPhp(string $code, int|null $timeout = null, \Closure|null $whileRunning = null): string
    {
        return (new SymfonyProcessCommandExecutor($whileRunning))->run(CommandWithArguments::fromParts([PHP_BINARY, '-r', $code]), CommandDefinitionOptions::create(timeout: $timeout));
    }
}
