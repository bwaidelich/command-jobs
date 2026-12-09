<?php

declare(strict_types=1);

namespace wwwision\commandJobs\tests\ports\commandExecutor;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use wwwision\commandJobs\commandDefinition\CommandDefinitionOptions;
use wwwision\commandJobs\commandDefinition\CommandWithArguments;
use wwwision\commandJobs\ports\commandExecutor\CommandExecutorEvent;
use wwwision\commandJobs\ports\commandExecutor\CommandHeartbeat;
use wwwision\commandJobs\ports\commandExecutor\SymfonyProcessCommandExecutor;

#[CoversClass(SymfonyProcessCommandExecutor::class)]
#[CoversClass(CommandHeartbeat::class)]
final class SymfonyProcessCommandExecutorTest extends TestCase
{
    public function test_run_returns_complete_output(): void
    {
        self::assertSame(5_000_000, strlen($this->runPhp('echo str_repeat("x", 5_000_000);')));
    }

    public function test_run_dispatches_heartbeats_while_command_is_running(): void
    {
        $invocations = 0;
        $this->runPhp('usleep(300_000);', onEvent: static function (CommandExecutorEvent $event) use (&$invocations) {
            self::assertInstanceOf(CommandHeartbeat::class, $event);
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

    public function test_run_stops_command_gracefully_if_event_handler_throws_an_exception(): void
    {
        if (!extension_loaded('pcntl')) {
            self::markTestSkipped('The pcntl extension is required');
        }
        $file = tempnam(sys_get_temp_dir(), 'command-jobs-test');
        $code = sprintf('pcntl_async_signals(true); pcntl_signal(SIGTERM, function () { fwrite(STDERR, "stopping"); usleep(200_000); file_put_contents(%1$s, "graceful"); exit; }); file_put_contents(%1$s, "started"); while (true) { usleep(10_000); }', var_export($file, true));
        try {
            $this->runPhp($code, onEvent: static function (CommandExecutorEvent $event) use ($file) {
                if (file_get_contents($file) === 'started') {
                    throw new RuntimeException('stop it');
                }
            });
            self::fail('Expected exception was not thrown');
        } catch (RuntimeException $e) {
            self::assertSame('stop it', $e->getMessage());
            self::assertSame('graceful', file_get_contents($file));
        } finally {
            unlink($file);
        }
    }

    public function test_run_does_not_start_command_if_event_handler_throws_an_exception_beforehand(): void
    {
        $file = sys_get_temp_dir() . '/command-jobs-test-' . bin2hex(random_bytes(8));
        try {
            $this->runPhp(sprintf('touch(%s);', var_export($file, true)), onEvent: static fn () => throw new RuntimeException('do not start'));
            self::fail('Expected exception was not thrown');
        } catch (RuntimeException $e) {
            self::assertSame('do not start', $e->getMessage());
            self::assertFileDoesNotExist($file);
        }
    }

    private function runPhp(string $code, int|null $timeout = null, Closure|null $onEvent = null): string
    {
        $executor = new SymfonyProcessCommandExecutor();
        if ($onEvent !== null) {
            $executor->onEvent($onEvent);
        }
        return $executor->run(CommandWithArguments::fromParts([PHP_BINARY, '-r', $code]), CommandDefinitionOptions::create(timeout: $timeout));
    }
}
