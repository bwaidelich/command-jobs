<?php

declare(strict_types=1);

namespace wwwision\commandJobs\tests\cli;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

#[CoversNothing]
final class RunCommandTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/command-jobs-test-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/root', 0777, true);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->directory]))->mustRun();
    }

    public static function storage_dataProvider(): iterable
    {
        yield 'filesystem' => ['storage' => 'filesystem'];
        yield 'database' => ['storage' => 'database'];
    }

    #[DataProvider('storage_dataProvider')]
    public function test_overlapping_runs_execute_a_job_only_once(string $storage): void
    {
        $this->prepareSlowJob($storage);
        $run1 = $this->startRunAndWaitForJob();
        $run2 = $this->cli('run');
        $run2->run();
        $run1->wait();

        self::assertSame(0, $run1->getExitCode(), $run1->getErrorOutput());
        self::assertSame(0, $run2->getExitCode(), $run2->getErrorOutput());
        self::assertStringContainsString('run ended (1 succeeded, 0 failed)', $run1->getOutput());
        self::assertStringContainsString('waiting for another run to finish', $run2->getOutput());
        self::assertStringContainsString('run ended (no pending commands)', $run2->getOutput());
        self::assertSame('x', file_get_contents($this->directory . '/executions'));
    }

    #[DataProvider('storage_dataProvider')]
    public function test_no_wait_skips_the_run_if_another_run_is_active(string $storage): void
    {
        $this->prepareSlowJob($storage);
        $run1 = $this->startRunAndWaitForJob();
        $run2 = $this->cli('run', '--no-wait');
        $run2->run();

        self::assertTrue($run1->isRunning());
        self::assertSame(0, $run2->getExitCode(), $run2->getErrorOutput());
        self::assertStringContainsString('run skipped (another run is active)', $run2->getOutput());
        $run1->wait();
        self::assertSame('x', file_get_contents($this->directory . '/executions'));
    }

    public function test_run_uses_the_configured_lock(): void
    {
        $this->writeConfig('filesystem', ['dsn' => 'flock://' . $this->directory . '/custom-lock', 'name' => 'some-name']);
        $this->cli('run')->mustRun();

        self::assertNotEmpty(glob($this->directory . '/custom-lock/*.lock'));
        self::assertDirectoryDoesNotExist($this->directory . '/root/.command-jobs-lock');
    }

    public function test_run_fails_if_the_configured_lock_dsn_is_empty(): void
    {
        $this->writeConfig('filesystem', ['dsn' => '%env(COMMAND_JOBS_TEST_UNDEFINED)%']);
        $process = $this->cli('run');
        $process->run();

        self::assertNotSame(0, $process->getExitCode());
        self::assertStringContainsString('lock.dsn', $process->getErrorOutput());
    }

    private function prepareSlowJob(string $storage): void
    {
        if ($storage === 'database' && !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('The pdo_sqlite extension is required');
        }
        $this->writeConfig($storage);
        $code = sprintf('file_put_contents(%s, "x", FILE_APPEND); sleep(2);', var_export($this->directory . '/executions', true));
        $this->cli('add-definition', '--', 'slow', 'Slow command', PHP_BINARY, '-r', $code)->mustRun();
        $this->cli('add-job', 'slow')->mustRun();
    }

    private function startRunAndWaitForJob(): Process
    {
        $run = $this->cli('run');
        $run->start();
        $end = microtime(true) + 10;
        while (!file_exists($this->directory . '/executions')) {
            self::assertLessThan($end, microtime(true), 'Job was not started: ' . $run->getOutput() . $run->getErrorOutput());
            usleep(10_000);
        }
        return $run;
    }

    /**
     * @param array<string, string> $lock
     */
    private function writeConfig(string $storage, array $lock = []): void
    {
        $config = [
            'commandResults' => [
                'storage' => $storage,
                'options' => $storage === 'database'
                    ? ['dsn' => 'pdo-sqlite:///' . $this->directory . '/database.sqlite']
                    : ['path' => $this->directory . '/root/commandResults.yaml'],
            ],
        ];
        if ($lock !== []) {
            $config['lock'] = $lock;
        }
        file_put_contents($this->directory . '/root/config.yaml', Yaml::dump($config));
    }

    private function cli(string $command, string ...$arguments): Process
    {
        return new Process([PHP_BINARY, dirname(__DIR__, 2) . '/bin/command-jobs', $command, '--root=' . $this->directory . '/root', ...$arguments]);
    }
}
