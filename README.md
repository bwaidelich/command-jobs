# Command Jobs

Coordinate execution of one-time commands

This library can be used to enqueue arbitrary commands that need to be executed on all stages, this includes:

- database migrations
- data fixtures / transformations
- one-time bug fixes
- ...

## Usage

Install via [composer](https://getcomposer.org):

```bash
composer require wwwision/command-jobs
```

and run pending command jobs via

```bash
vendor/bin/command-jobs run
```

## Configuration

Upon first run, the CLI will create a `config.yaml` file in the root folder with the following contents:

```yaml
commandResults:
  storage: filesystem
  options:
    path: /some/path/to/commandResults.yaml
```

> [!NOTE]  
> All configuration options allow to refer to environment variables in the form `%env(SOME_VARIABLE)%`

### Store command results in a database

To store command results in a MySQL/MariaDB database, the following configuration can be used:

```yaml
commandResults:
  storage: database
  options:
    dsn: '%env(DATABASE_URL)%'
    tableName: command_jobs_results
```

> [!NOTE]  
> If the `database` storage is configured, the `doctrine/dbal` package has to be installed

### Configure the lock

Overlapping runs are prevented by default, without any configuration. See [Locking](#locking) for details and how to use a different lock.

### Options

#### `root`

By default, the `run` command will create a `command-jobs` folder in the current directory, that contains YAML files for [Command Definitions](#command-definition), [Command Jobs](#command-job), [Command Results](#command-results) and a `.gitignore` file that excludes Command Results from being added to VCS.
The `--root` option allows to specify a different root directory for those three files:

```bash
vendor/bin/command-jobs run --root=/some/other/folder
```

#### `stop-on-error`

Commands that fail or return an exit code other than `0` lead to an error (and the `run` command to exit with an error code as well). By default, remaining pending [Command Jobs](#command-job) will still be executed.
It might make sense to stop processing of those jobs entirely in this case:

```bash
vendor/bin/command-jobs run --stop-on-error
```

#### `no-wait`

If another run is active, the `run` command waits for it to finish and then executes the jobs that are still pending. With the `--no-wait` option it exits immediately instead, without running any jobs and with exit code `0`:

```bash
vendor/bin/command-jobs run --no-wait
```

This is useful for cron jobs, for example. It should not be used if a deployment relies on the jobs being executed.

#### default options

The `run` command supports default options that control verbosity and styling of the output:

```
Usage:
  vendor/bin/command-jobs run [options]

Options:
  -r, --root=ROOT       Root directory
      --stop-on-error   Intercept execution upon errors
      --no-wait         Exit without running any jobs if another run is active, instead of waiting for it
  -h, --help            Display help for the given command. When no command is given display help for the list command
      --silent          Do not output any message
  -q, --quiet           Only errors are displayed. All other output is suppressed
  -V, --version         Display this application version
      --ansi|--no-ansi  Force (or disable --no-ansi) ANSI output
  -n, --no-interaction  Do not ask any interactive question
  -v|vv|vvv, --verbose  Increase the verbosity of messages: 1 for normal output, 2 for more verbose output and 3 for debug
```

## Long-running jobs

The `run` command executes pending jobs one after another and waits for each of them to finish. To prevent long-running jobs (e.g. backfills or reindexing) from blocking a deployment, they can be put in a separate [root](#root):

```bash
vendor/bin/command-jobs add-definition --root=command-jobs-deferred --timeout=3600 products.reindex "Rebuilds the product search index" bin/reindex products
vendor/bin/command-jobs add-job --root=command-jobs-deferred products.reindex
```

Those jobs are ignored by the regular `run` command and have to be executed separately, for example via cron, systemd or a Kubernetes Job:

```bash
vendor/bin/command-jobs run --root=command-jobs-deferred --no-wait
```

With `--no-wait`, nothing happens if the previous run is still active.

Each root has its own configuration, definitions, jobs and results. There is no guaranteed order between jobs of different roots, so a job must not rely on a job from another root.

> [!IMPORTANT]
> - Commands are aborted after 60 seconds by default. Use the `--timeout` option of `add-definition` to specify a generous limit. `--timeout=0` disables it, but then a command that hangs blocks all following runs of the same root until it is stopped manually
> - If the results are [stored in a database](#store-command-results-in-a-database), specify a different `tableName` for each root. Otherwise, the roots wait for each other and jobs that happen to have the same id could be skipped

## Locking

Every `run` acquires a lock automatically, no configuration is needed. If another run is active, it waits until that one is finished, without a time limit, and then executes the jobs that are still pending. With the [`--no-wait`](#no-wait) option it exits immediately instead.

By default, the lock depends on the configured storage of the command results:

| Result storage         | Default lock                                                             | Prevents overlapping runs                |
|------------------------|--------------------------------------------------------------------------|------------------------------------------|
| `filesystem` (default) | File in a `.command-jobs-lock` folder next to the command results        | on the same server                       |
| `database`             | Row in a `command_jobs_lock` table in the same database (created on demand) | on all servers that use this database |

Only runs that share their command results block each other. [Separate roots](#long-running-jobs) with their own results file or table can run at the same time.

### Use a different lock

Any [DSN supported by symfony/lock](https://symfony.com/doc/current/lock.html) can be specified in the `config.yaml` file:

```yaml
lock:
  dsn: '%env(LOCK_DSN)%' # for example "redis://localhost" or "flock:///some/path"
  name: my-project # optional
```

By default, the name of the lock is derived from the location of the command results (database and table name, or path of the file). Specify a `name` if

- multiple projects share the same lock storage and their database and table names are identical. Otherwise, they wait for each other
- the same results file has a different path on each server. Otherwise, their runs can overlap

> [!NOTE]  
> Some locks require additional packages. For Redis that is `symfony/cache` and either the `redis` PHP extension or `predis/predis`

### Expiration

Locks that are stored in a database or in Redis expire after 60 seconds. They are renewed every 15 seconds while a command is running, so jobs can take longer than that. This has two consequences:

- If a run is killed forcefully, other runs have to wait for up to a minute before they can continue
- If the lock storage is unavailable for too long, the lock can be lost. In this case the current job is completed and its result is stored, but no further jobs are executed and the `run` command fails

File locks don't expire. If a run is killed forcefully, its lock is released as soon as the command that it started has ended, too.

### Interrupted runs

If a run is stopped via `SIGINT` (Ctrl-C) or `SIGTERM` (for example by a cancelled deployment or a container that is shut down), the running command is terminated and gets 5 seconds to finish gracefully. The job is stored as failed, the lock is released and no further jobs are executed. This requires the `pcntl` PHP extension.

> [!IMPORTANT]
> Jobs that were interrupted are executed again with the next run, so commands should be safe to be repeated.
> If a run is killed forcefully (`SIGKILL`), or if the `pcntl` extension is missing, the command might continue to run in the background. With a lock that expires, the next run can then start the same command while it is still running

### PHP API

When using the PHP API, there is no default lock. It has to be passed to the `CommandJobsApp`:

```php
$app = new CommandJobsApp(
    // ...
    runLock: new SymfonyRunLock($store, 'some-name'),
);
```

A run can be stopped with `$app->interrupt()`, for example from a signal handler. `runPendingJobs()` throws a `RunInterrupted` exception in this case.

Custom command executors should implement the `ObservableCommandExecutor` interface. Otherwise, the lock is not renewed while a command is running, and commands are completed before an interrupted run stops.

## Concepts

### Command Definition

In order for commands to be enqueued/executed, they have to be explicitly defined. This prevents invalid or potentially dangerous commands to be executed automatically. Furthermore, it allows commands to have a description and to be reused.
A Command Definition consists of:

- `id` – a unique string, that identifies it. It might make sense to use dots for namespaces to group definitions (e.g. `"db.migrate.products-initial"`)
- `description` – a string, that explains the intention of a command (e.g. `"Creates required product tables – this command is idempotent"`)
- `cmd` – the actual command to execute. This is represented as an array that consists of an element for the command itself and one for each argument (e.g.`["some-command", "arg1", "\"arg2 with spaces\""]`)

The `add-definition` CLI command can be used to add Command Definitions:

```
Usage:
  vendor/bin/command-jobs add-definition [options] [--] [<id> [<description> [<cmd>...]]]

Arguments:
  id                    ID of the command definition
  description           Description of the command definition
  cmd                   The command to execute (command and arguments, separated by spaces)

Options:
  -r, --root=ROOT       Root directory
      --timeout=TIMEOUT  Timeout (in seconds) for the command to run
  -h, --help            Display help for the given command. When no command is given display help for the list command
      --silent          Do not output any message
  -q, --quiet           Only errors are displayed. All other output is suppressed
  -V, --version         Display this application version
      --ansi|--no-ansi  Force (or disable --no-ansi) ANSI output
  -n, --no-interaction  Do not ask any interactive question
  -v|vv|vvv, --verbose  Increase the verbosity of messages: 1 for normal output, 2 for more verbose output and 3 for debug
```

### Command Job

To enqueue commands, a corresponding Command Job has to be added. Each Command Job is executed once (unless if fails) when `vendor/bin/command-jobs run` is invoked.
A Command Job consists of:

- `id` – a unique string, that identifies it. This is the timestamp at the time of creation in the format `YmdHis` (e.g. `20250925151814`)
- `commandDefinitionId` – the id of an existing [Command Definition](#command-definition)

The `add-job` CLI command can be used to add Command Jobs:

```
Usage:
  vendor/bin/command-jobs add-job [options] [--] [<definition>]

Arguments:
  definition            ID of the command definition

Options:
  -r, --root=ROOT       Root directory
  -h, --help            Display help for the given command. When no command is given display help for the list command
      --silent          Do not output any message
  -q, --quiet           Only errors are displayed. All other output is suppressed
  -V, --version         Display this application version
      --ansi|--no-ansi  Force (or disable --no-ansi) ANSI output
  -n, --no-interaction  Do not ask any interactive question
  -v|vv|vvv, --verbose  Increase the verbosity of messages: 1 for normal output, 2 for more verbose output and 3 for debug
```

### Command Result

The result of any execution of a [Command Jobs](#command-job) is stored as a Command Result.
By default, the results are stored in a `commandResults.yaml` file.

> [!IMPORTANT]  
> The `commandResults.yaml` file is specific to a single installation, it must not be added to the VCS
> It is therefore excluded via `.gitignore` file by default

A Command Result consists of:

- `commandJobId` – the id of the [Command Jobs](#command-job) that was executed
- `commandDefinitionId` – the id of the corresponding [Command Definition](#command-definition)
- `executionTime` – date and time of the execution
- `executionDurationInMilliseconds` – execution runtime in milliseconds
- `success` – a boolean flag that is `true` if the exit code of the command was `0` and otherwise `false`
- `output` - the string output of the command – or the exception message if it failed

## Contribution

Contributions in the form of [issues](https://github.com/bwaidelich/command-jobs/issues) or [pull requests](https://github.com/bwaidelich/command-jobs/pulls) are highly appreciated

## License

See [LICENSE](./LICENSE)
