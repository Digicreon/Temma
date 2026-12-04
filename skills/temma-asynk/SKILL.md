---
name: temma-asynk
description: Run asynchronous and deferred processing in a Temma PHP framework project with Asynk. Use when offloading slow tasks (emails, LLM calls, imports) out of the request cycle, configuring task transport/storage (MySQL, Redis, Beanstalkd, SQS, xinetd), setting up workers, crontab or Supervisor, configuring retries of failed tasks, keeping long tasks alive (`touch()`, `ttr`), or managing tasks (AsynkManager command).
license: MIT
---

# Asynchronous processing with Asynk

Asynk defers any method call to background execution, with a one-word change: prefix the
dependency-injection access with `asynk`.

```php
// synchronous call
$this->_loader->MyObject->myMethod($param1, $param2);

// same call, executed asynchronously
$this->_loader->asynk->MyObject->myMethod($param1, $param2);

// namespaced object: array notation
$this->_loader->asynk['\My\Name\Space\MyObject']->myMethod($param1, $param2);
```

The call is recorded as a **task** (target object, method, serialized parameters) and
executed later by a separate process, launched by `bin/comma`: the target class must be
in `lib/` (see "Notes"). Typical candidates: sending emails, LLM calls, imports/exports,
image processing.

## Architecture: transport and storage

Configuration lives in `x-asynk` (`etc/temma.php`). Two keys name **data sources** (see
the `temma-datasource` skill); other keys set the retries (`retries`), the pause of
polling workers without task (`loopDelay`), the time to run of Beanstalkd jobs and the
visibility extension of SQS messages (`ttr`, see "Long tasks") and the MySQL table (see
below):

- `storage`: where tasks are stored until processed (MySQL or Redis; not set with a
  Beanstalk or SQS transport, the queue holds the tasks);
- `transport`: how execution is triggered (unset = polling by crontab/workers; a
  `socket` source = xinetd; a Beanstalk or SQS source = message queue).

Supported combinations, from simplest to most scalable:

| transport | storage | Execution |
|---|---|---|
| (none) | MySQL or Redis | crontab (every minute) or polling workers |
| socket | MySQL or Redis | xinetd (immediate), crontab as backup (processes the tasks missed by xinetd and the delayed tasks) |
| Beanstalk / SQS | (none) | workers (task data inside the queue message, JSON envelope of the task included: 64 KiB by default with Beanstalkd, `-z` option of `beanstalkd`; 1 MiB with SQS, or less if the queue's `MaximumMessageSize` attribute is lower) |

Any other combination (e.g. a queue transport with a storage) throws a
`\Temma\Exceptions\Framework` (CONFIG) when Asynk is used.

Recommendations: database storage + crontab is the simplest setup (add xinetd for near
real-time execution); Beanstalkd is the recommended queue for high volume (SQS works,
but is polled and billed per request). Start `beanstalkd` with its binlog (`-b` option):
without it, a restart of the server loses the waiting tasks, the planned new attempts
and the failed tasks.

Example (SQS transport):

```php
'application' => [
	'dataSources' => [
		'sqs' => 'sqs://ACCESS_KEY:SECRET@QUEUE_URL',
	],
],
'x-asynk' => [
	'transport' => 'sqs',
],
```

## Security

The target of a task is fetched from the loader (class name or loader key), and its
method is called with the parameters of the task. So being able to write tasks into the
storage or the message queue means being able to execute code: anyone who can do it can
call the public methods of any class the loader can instantiate, with any parameters.
Protect access to these services: Beanstalkd has no authentication, and the Redis data
source of Temma doesn't authenticate (a Redis server with a password can't be used), so
restrict their network access (firewall, private network, listening on a local address
only: `bind` for Redis, `-l` for Beanstalkd; for Redis, a Unix socket with restricted
rights: `unixsocketperm`); restrict the MySQL account, the SQS queue and its AWS
credentials. The target and the action of a task must never come from user data (only
its parameters may contain some).

## MySQL storage table

```sql
CREATE TABLE Task (
	id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
	dateCreation    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	dateUpdate      DATETIME ON UPDATE CURRENT_TIMESTAMP,
	status          ENUM('waiting', 'reserved', 'processing', 'error') NOT NULL DEFAULT 'waiting',
	token           CHAR(16) CHARACTER SET ascii COLLATE ascii_general_ci,
	target          TINYTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
	action          TINYTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
	data            MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci,
	-- fields used only when retries are enabled ("retries" configuration)
	attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
	dateNextAttempt DATETIME,
	error           TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci,
	PRIMARY KEY (id),
	INDEX status (status, dateNextAttempt),
	INDEX token (token)
);
```

Without `retries`, an index on the status alone (`INDEX status (status)`) is faster: the
waiting tasks are then read by identifier. Database/table/field names are remappable in
`x-asynk` (`base`, `table`, `id`, `dateCreation`, `dateUpdate`, `status`, `token`,
`target`, `action`, `data`, `attempts`, `dateNextAttempt`, `error`), or a custom DAO can
be used: a subclass of `\Temma\Dao\Dao` (e.g. `'dao' => '\MyApp\TaskDao'`), whose
constructor takes the same parameters (data source, cache, table, identifier field,
base, fields). The `attempts`, `dateNextAttempt` and `error` fields are needed only if
`retries` is enabled (`true` or a list, even empty, which stores the error message and
the number of attempts without retrying).

A task is reserved without long locks: the first waiting tasks (10 at most) are read,
then the first one is reserved by an `UPDATE` (status, token, update date and, with
`retries`, number of attempts) which fails if another worker reserved it in the meantime
(the other ones are then tried in a random order; if all of them were taken, the search
starts again, as long as waiting tasks are found). Workers may wait briefly for the row
lock of the same first task, but can't deadlock. With `retries`, tasks are processed by
date of next attempt (set in UTC at creation; tasks put back in the queue by `retry` come
first), otherwise by identifier. The reservation sets `dateUpdate` itself (`recover`
relies on it). The queries interrupted by a MySQL deadlock (error 1213 or SQLSTATE 40001)
are executed up to 3 times in total for the reservation, the end of the processing
(removal or invalidation), `touch()`, `recover` and `removeTask()` (not for
`retryTask()`, `retryFailedTasks()` and `purgeFailedTasks()`), except inside a
transaction of the application: a deadlock rolls back the whole transaction, so the
exception is thrown to the application.

A task must end the transactions it starts (`commit()` or `rollback()`; or use
`transaction()`, which rolls back when an exception is thrown, without propagating it,
so the task doesn't fail; a PHP error, or a failure of the commit (also caused by a
buffered request of the function still pending at its end, executed by the commit), is
propagated after the rollback): the data source used as storage is usually the one of
the application, so its connection is shared with the tasks, and an open transaction
would make the other workers wait for its locks. Only the connection of the SQL storage
of Asynk is checked: a transaction left open on it (started, neither committed nor rolled
back) is rolled back and logged as ERROR, whether the task ended normally or threw an
exception; if the task ended normally, it fails without a new attempt (if it threw an
exception, the usual retry rules apply). A transaction left open on another connection
(e.g. when Asynk uses a dedicated data source) is not detected. Likewise, the buffered
requests (`exec($sql, true)`) left by a task on this connection (outside of a
transaction) are executed at the end of the task, not by the next request of Asynk: if
one fails, the task fails; if the task fails, its buffered requests still pending are
removed without execution (WARN log), a new attempt creates them again.

The update date (`dateUpdate`, used by `recover`) is set by the MySQL server, in the
time zone of the session: use the `SYSTEM` (default) or UTC time zone for the MySQL
server or session used by Asynk, and don't change it in a task (`SET time_zone`). With a
named time zone (e.g. `Europe/Paris`), the dates of the repeated hour of the change to
winter time are ambiguous: `recover` could take back a task being processed, which would
run twice.

## Retries

By default, a failed task is put aside at once (except with SQS, where the message is
delivered again at the end of each visibility timeout, until the end of the retention
period of the queue; see [references/sqs.md](references/sqs.md)). The `retries` key of
`x-asynk` lists the delays before each new attempt (integers in seconds, or strings with
an optional unit `s`, `m`, `h`, `d`, case-insensitive); `true` gives the default list
`['1m', '2m', '15m', '1h', '4h', '12h', '1d', '2d']` (8 new attempts over about 3.7
days, suited to a temporarily unavailable external service); `false` or no key disables
retries. An invalid delay, a delay longer than 4,294,967,295 seconds (about 136 years,
the Beanstalkd limit), or more than 100 delays, throws a `\Temma\Exceptions\Framework`
(CONFIG) when Asynk is used.

```php
'x-asynk' => [
	'storage' => 'db',
	'retries' => ['30s', '5m', '1h'],   // or true
],
```

Only exceptions are retried: a PHP error (`\Error`, e.g. a `TypeError`), an unknown
target object or method, or a transaction left open by a task which ended normally
(MySQL storage, see above) puts the task aside immediately (with SQS, see the table).
Behavior by configuration:

| Configuration | New attempt | Task put aside |
|---|---|---|
| MySQL storage | `waiting` status with `dateNextAttempt` (UTC; needs the extra fields) | `error` status |
| Redis storage | identifier in the `asynk_delayed` sorted set (score = date of next attempt; directly in `asynk` if the delay is 0), moved back to `asynk` when due (checked at most every 10 s by each worker or crontab run) | identifier in the `asynk_failed` list |
| Beanstalkd | job released with a delay | job buried |
| SQS | visibility timeout changed (SQS limits it to 12 hours after the reception: longer delays are reduced to 12 hours minus one minute after the reception) | last attempt: message hidden until about 12 hours after its reception; when it was received more than retries + 1 times, it is hidden the same way without being processed (ERROR log the first time, INFO afterwards); PHP error, unknown target object or method: the message is replaced by a copy marked as failed, which is never processed (hidden about 12 hours at each reception); configure a dead-letter queue in AWS (`maxReceiveCount` = number of retries + 1) |

With SQS, read [references/sqs.md](references/sqs.md) before configuring retries or the
queue: queue type (standard queues only, not FIFO), visibility timeout, retention period,
dead-letter queue and replay of failed tasks, limit of messages in flight, AWS SDK
version, IAM permissions.

With xinetd (MySQL or Redis storage), delayed tasks are processed by the crontab, which
must be configured; the script launched by xinetd ignores a task which is not waiting or
whose next attempt date is not reached. If xinetd can't be reached when a task is
created or retried, a WARN is logged (no exception): the task is stored and will be
processed by the crontab. A task created inside an SQL transaction should be created
after the commit (otherwise xinetd may not see it yet; it is then processed by the
crontab). Without `#timeout` in the socket DSN, an unreachable xinetd host blocks the
task creation for `default_socket_timeout` (60 s): set a short timeout (e.g.
`tcp://host:11137#2`). The error message (`"ExceptionClass: message"`, invalid UTF-8
characters replaced, truncated to 10,000 bytes) and the number of attempts are stored
with MySQL (extra fields) and Redis; Beanstalkd and SQS count the attempts themselves.

**Crashes count as attempts** (when `retries` is set): the number of attempts is
incremented when the processing starts, so a processing interrupted by a crash of the
worker (fatal error, memory limit, killed process) is counted. MySQL and Redis: see
`recover` below. Beanstalkd: a job whose reservation expired (time to run, see "Long
tasks") or whose worker disconnected is delivered again; if it was reserved more times
than the number of retries + 1, it is buried without being processed. Without `retries`,
a job whose worker crashed is delivered again at once, indefinitely. SQS: the receive
count includes the crashes. Invalid messages (not a task) are put aside too. With
Beanstalkd and `retries`, don't kick buried Asynk jobs by hand (`kick()`, Beanstalkd
admin tools): the reservation counter is kept, so the job is generally buried again
without being processed (if it has already used up its attempts). Use
`AsynkManager/retry`, `retryTask()` or `retryFailedTasks()`, which create the job again.
With MySQL and Redis, a worker whose task was recovered by `recover` (processing too
long) doesn't modify it at the end of its processing (neither removal nor new attempt;
WARN log: the task may have been processed twice).

## Long tasks: touch()

A task whose processing lasts too long is given to another worker, and runs twice:
- Beanstalkd: after the time to run of the job (`ttr` key of `x-asynk`, in seconds, 900
  by default, from 1 to 4294967295; an invalid value throws a
  `\Temma\Exceptions\Framework` (CONFIG) when Asynk is used); a crashed worker closes its
  connection, so its job is delivered again at once: the time to run only matters for a
  stuck worker, a very long processing, or a worker whose machine stopped abruptly or
  whose network was cut (the connection is not closed on the server side);
- SQS: after the visibility timeout of the queue (configured in AWS, 30 s by default, 12
  hours at most); `ttr` is then the duration during which a message is hidden after a
  `touch()`, and must be at least the visibility timeout of the queue (each `touch()`,
  the first one included, sets the visibility to `ttr` seconds from now, so a shorter
  `ttr` would shorten it);
- MySQL and Redis: when `recover` runs with a duration shorter than the processing.

During its processing, the task can tell that it is still running: a
`\Temma\Asynk\Task` object representing the current task is available in the loader
under the `__asynkCurrentTask` key (null outside of an Asynk processing, e.g. when the
method is called synchronously; when a task executes another task with `executeTask()`,
the previous value is restored afterwards):

```php
// task creation (in a controller, for example)
$this->_loader->asynk->Import->importFile($path);

// object executing the task (lib/Import.php)
/** Import of files, executed by Asynk. */
class Import implements \Temma\Base\Loadable {
	/** Dependency injection component. */
	private \Temma\Base\Loader $_loader;

	/**
	 * Constructor.
	 * @param	\Temma\Base\Loader	$loader	Dependency injection component.
	 */
	public function __construct(\Temma\Base\Loader $loader) {
		$this->_loader = $loader;
	}
	/**
	 * Import a file, line by line.
	 * @param	string	$path	Path to the file.
	 */
	public function importFile(string $path) : void {
		foreach (file($path) as $line) {
			$this->_importLine($line);
			// can be called at each iteration: the information is sent at most once per minute
			$this->_loader->__asynkCurrentTask?->touch();
		}
	}
	// ...
}
```

`touch()` sends the information at most once per minute (with Beanstalkd and SQS, once
per half time to run if `ttr` is shorter than 2 minutes); the other calls are ignored,
so it can be called at each iteration of a loop without further thought. The first call
sends it immediately. With Beanstalkd and SQS, `ttr` must be much longer than one
iteration of the loop which calls `touch()`. Effect: Beanstalkd extends the reservation
(the time to run starts again); SQS hides the message for `ttr` seconds from now (never
more than 12 hours minus one minute after its reception: a task can't last longer with
SQS); MySQL and Redis set the update date of the task, so `recover` doesn't take it back
(its duration must then be 2 minutes at least, see below). If the information can't be
sent (Beanstalkd reservation expired or lost with the connection, task recovered by
another process, SQS message received more than 12 hours ago, error of the storage or of
the message queue), a WARN log is written; no exception is thrown. With SQS, the first
call must happen before the visibility timeout of the queue expires. With MySQL, call
`touch()` outside the transactions of the application (a touch inside a long transaction
keeps the task row locked until the commit: `recover` waits, then fails with a lock wait
timeout), or use a data source dedicated to Asynk (same DSN, another name, so another
connection); the buffered requests of the task pending on the storage connection are
executed before the update (if one fails, `touch()` throws its exception). The object
also provides `getId()` (with SQS, the identifier of the message, which doesn't change
when it is received again) and `getAttempts()` (number of started attempts, the current
one included; without `retries`, always 1 with MySQL or Beanstalkd).

When the task is not reserved by the worker anymore at the end of a successful
processing (Beanstalkd job whose reservation expired or was lost with the connection,
and which is still reserved by another worker at the time of the removal, or was already
removed; invalid SQS receipt handle; MySQL or Redis task recovered by `recover`), it is
not removed and a WARN is logged (the task may have been processed twice; SQS doesn't
always report it); the worker continues. Any other Beanstalkd job whose reservation
expired is removed normally, without WARN (also when it was reserved by another worker,
then released or buried). After the loss of the connection to Beanstalkd (beanstalkd
restarted, network failure), the first command sent fails (a `touch()` call ignored
because of its minimal interval sends nothing): removal of a successful task (ERROR log,
the crontab worker stops, the daemon pauses; the task, put back in the queue by
Beanstalkd, is processed again), `touch()` (WARN log) or command sent by the task (e.g.
task creation: the task fails).

## Task management: AsynkManager command

```sh
bin/comma AsynkManager/stats                  # number of waiting, delayed, processing, failed tasks
bin/comma AsynkManager/list                   # tasks (20 per state by default)
bin/comma AsynkManager/list/failed            # or --state=failed --limit=50
bin/comma AsynkManager/show/123               # details: parameters, attempts, last error...
bin/comma AsynkManager/retry/123              # failed or delayed task back in the queue (attempts reset; notified to xinetd)
bin/comma AsynkManager/retry/all              # all failed tasks back in the queue (not notified to xinetd: processed by the crontab)
bin/comma AsynkManager/remove/123             # remove a task permanently (not while it is processed)
bin/comma AsynkManager/purge                  # remove all failed tasks
bin/comma AsynkManager/recover --minutes=120  # tasks processing (and not touched) for more than N minutes (crashed workers; 60 by default)
```

States: `waiting`, `delayed`, `processing`, `failed`. All actions work with MySQL and Redis
storages, with or without xinetd (Redis task identifiers are strings like
`1764150000.123456-3fXk9b`). `attempts` is the number of started attempts. Dates are
displayed in the `YYYY-MM-DD HH:MM:SS` format, in the local time zone. Terminal escape
sequences are removed from the displayed values and the other control and formatting
characters are replaced by `?` (the values may come from user data); the following lines
of a multi-line error are indented. Error messages are written on the error output (exit
code 1). `--limit` and `--minutes` must be integers greater than 0; other values, and an
option given without value (`--id`, `--state`, `--limit`, `--minutes`), are refused with
an error message; `show`, `retry` and `remove` without identifier display
`A task identifier is required.` The command can't be executed by a web request (404).
`list`: MySQL tasks sorted by identifier; Redis waiting tasks in the order in which they
will be processed, delayed tasks by date of next attempt, the other ones in the order in
which they entered their state.
`recover` (MySQL and Redis storages): without `retries`, the tasks are put back in the
queue; with `retries`, the interrupted processing counts as an attempt (new attempt with
the configured delay, or task put aside; error message
`Processing interrupted (crashed worker?).`). The duration must be greater than the longest
task, or, for tasks which call `touch()`, than the longest duration between two touches
and 2 minutes at least (touches are sent once per minute at most); otherwise a task could
be processed twice. With Redis, `recover` also repairs the lists and removes the old
reservations (after a crash or a concurrent management operation, an identifier can be
lost between two lists: the task stays invisible until the next `recover`); the lists
are read at once, the tasks by batches (tasks modified less than one minute ago are not
repaired, they may be in transition). Running it by cron (commented line in
`etc/asynk/crontab`) is recommended with MySQL and mandatory with Redis, on one server
only.
Limits: Beanstalkd lists only the first failed job (`list` without state lists it),
`retry` creates the job again (new identifier, displayed; counters reset; if the new job
can't be made ready, a WARN is logged and it is processed within one hour; if the
removal of the old job gets no answer, the new one is kept delayed one hour, with a
WARN: the task may be processed twice), `recover` is not available (Beanstalkd puts back
expired reservations); SQS only supports `stats` (approximate; `failed` is `unknown`).

The same operations are available in PHP through `$this->_loader['\Temma\Asynk\AsynkDao']`:
- `getStats()` returns the number of tasks by state (`waiting`, `delayed`, `processing`,
  `failed`); with SQS, the numbers are approximate, the tasks waiting for a new attempt
  and the messages put aside (failed tasks and their copies) are counted as `processing`,
  `delayed` counts only the messages sent with a delay (`DelaySeconds`), and `failed` is
  null; with Redis, they are the lengths of the lists (approximate after a crash or a
  concurrent operation, until the next `recover`);
- `getTask($id)` and `listTasks(?string $state=null, int $limit=20)` return arrays with
  the keys `id`, `state`, `dateCreation`, `dateStart`, `target`, `action`, `data`,
  `attempts`, `dateNextAttempt`, `error` (`getTask()` returns null for an unknown task;
  `listTasks()` returns null when the configuration can't list the tasks: SQS, or
  Beanstalkd with a state other than `failed`);
- `retryTask($id)` returns the identifier of the task put back in the queue (the new job
  identifier with Beanstalkd), or null; `retryFailedTasks()`, `purgeFailedTasks()` and
  `recoverTasks(int $minutes)` return a number of tasks; `removeTask($id)` returns a
  boolean (a task being processed can't be removed);
- with SQS, the methods other than `getStats()` and `listTasks()` throw a
  `\Temma\Exceptions\Application`; `recoverTasks()` throws one with Beanstalkd and SQS; an
  invalid state throws one too.

To write a custom worker, use `getNextTask()` (or `getTaskFromId()`, `isTaskReady()` and
`reserveTask()`), `executeTask()` (returns false if the task failed; the task is then
already invalidated, unless it couldn't be: WARN log if it is not reserved by this
process anymore or if the queue (Beanstalkd, SQS) failed or refused the change, ERROR
log if the storage (MySQL, Redis) failed; the task will then be processed again) and
`removeFetchedTask()` after a success. `invalidateFetchedTask($task, $error, $retry)`
returns the delay before the next attempt, null if no new attempt is planned, or false
(WARN log) if the task was not invalidated (not reserved by this process anymore,
Beanstalkd or SQS error). `touchFetchedTask()` is used by `Task::touch()`. Between two
empty `getNextTask()` calls, wait only if `waitsForTasks()` returns false (it returns
true with Beanstalkd, and with SQS when a long polling duration greater than 0 is set in
the DSN, e.g. `#20`: `getNextTask()` then waits itself, 20 seconds at most). After a
storage or queue error, `reconnect()` closes the connections to the storage and the
transport; they are opened again automatically when needed (the worker calls it
automatically).

## Execution setups

The project skeletons ship ready-to-adapt files in `etc/asynk/`:

- **crontab** (every minute): copy `etc/asynk/crontab` to `/etc/cron.d/<name>` after
  adapting the path and the user (`www-data` by default; never `root`); it runs
  `cd /path/to/project && bin/comma '\Temma\Cli\Asynk\Worker' crontab`; if a run lasts
  more than one minute, another one starts in parallel (a commented line uses
  `flock -n tmp/asynk-worker.lock`, a lock file in the project's `tmp` directory, to run
  only one at a time); another commented line runs `AsynkManager/recover --minutes=120`
  every hour (MySQL and Redis storages only; recommended with MySQL, mandatory with
  Redis; on one server only); in crontab mode, the worker processes the waiting tasks
  then stops, with the exit code 1 if the storage can't be reached (with Beanstalkd, it
  stops when no task was received for 20 seconds; with SQS and a long polling duration
  greater than 0, when no task was received during one wait);
- **xinetd** (immediate execution): declare a socket data source
  (`'sock' => 'tcp://localhost:11137#2'`, with a short connection timeout) as
  `transport`, adapt (path, and user: the same as the crontab, never `root`) and copy
  `etc/asynk/xinetd` to `/etc/xinetd.d/<name>`; combine with the crontab as a safety
  net (tasks missed by xinetd and delayed tasks are picked up by cron); restrict the
  access to the port (`only_from`, `bind`, or a firewall); `instances` and `per_source`
  limit the number of simultaneous processes (commented in the template, recommended);
  by default xinetd accepts 50 connections per second, then disables the service for
  10 seconds (the tasks are then processed by the crontab): the commented `cps = 200 5`
  line raises this limit; the script reads at most 128 bytes within 5 seconds in total
  for the task identifier, then its standard input is replaced by `/dev/null` (the task
  and external commands can't read data sent by the network client); it sends nothing to
  the network client: its standard output and error output (the network connection) are
  replaced by `/dev/null`, so the output of the task and of external commands is
  discarded, PHP errors are logged only if `error_log` is set in the PHP configuration,
  the log messages written to a `php://stdout` or `php://stderr` log file are lost (use a
  real log file or a log manager), and the `STDIN`, `STDOUT` and `STDERR` PHP constants
  can't be used by the tasks (a read or a write throws a `TypeError`); an initialization
  error of Asynk (e.g. invalid `x-asynk` configuration) is logged as ERROR and the script
  exits with the code 1; an invalid `logManager` makes `bin/comma` fail before the script
  starts: the error is logged as ERROR (log file), and its message is written on the
  standard output, so sent to the network client (exit code 1);
- **workers** (background daemons): long-running `bin/comma '\Temma\Cli\Asynk\Worker'`
  processes, one task at a time each; run several in parallel for volume. Keep them
  alive with Supervisor: adapt `etc/asynk/supervisor.conf` (its `command` path and
  `numprocs`, `user`), copy it to `/etc/supervisor/conf.d/`, then `supervisorctl reread`
  and `update`. With the pcntl extension, a worker receiving SIGTERM or SIGINT ends its
  current task before stopping (`stopwaitsecs` in `supervisor.conf` must be longer than
  the longest task; with Beanstalkd and SQS, a waiting worker stops within 20 seconds,
  and a task received during this wait is processed before stopping; with SQS, failed
  copies coming back together are all put aside first, which may delay the stop); the
  signal interrupts the `sleep()` and `usleep()` calls of the task being processed,
  which return early (a task which waits must check the time actually elapsed), but the
  worker still waits for the end of the task. Polling workers (MySQL, Redis, and SQS
  without long polling duration greater than 0 in the DSN) process the waiting tasks one
  after the other, then wait 60 s when no task is found (`loopDelay` key to change:
  integer or string of digits, from 0 to 4294967295, 1 s at least is used; an invalid
  value throws a `\Temma\Exceptions\Framework` (CONFIG)); Beanstalkd workers, and SQS
  workers with a long polling duration greater than 0 in the DSN (e.g. `#20`), wait for
  the next task (20 s at most) and don't use `loopDelay`. A storage or queue error is
  logged as ERROR (the worker reconnects and continues after `loopDelay`); an error
  caused by the stop signal is logged as INFO. MySQL and Redis data sources (storage,
  and those used by the tasks) reconnect by themselves after a lost connection (with
  MySQL, outside of a transaction, the request is executed a second time; see the
  `temma-dao` skill): no need to restart the worker.

## Notes

- Task parameters must be JSON-encodable (scalars, arrays; objects are received as
  arrays: pass identifiers or arrays), otherwise the asynchronous call throws a
  `\Temma\Exceptions\Application` (BAD_PARAM).
- The target object is instantiated through the dependency injection component at
  execution time, by `bin/comma` (worker, crontab, xinetd script): its class must be
  loadable from the command line, so placed in `lib/` (classes of `controllers/` can't
  be loaded by `bin/comma`, see the `temma-cli` skill), and it must not depend on objects
  registered in the loader only during web requests.
- Asynk logs under the `Temma/Asynk` log class (see the `temma-log` skill); e.g.
  `'loglevels' => ['default' => 'WARN', 'Temma/Asynk' => 'NOTE']` (keep a `default`
  entry, otherwise the other classes are not logged). Like all `bin/comma` commands, the
  workers and the xinetd script write to the log file (`logFile`, only if it already
  exists, can be written by their user and is not a symbolic link), to the log managers
  (`logManager`), and on the error output unless `nostderr` is given (as in the xinetd
  template). Logged texts coming from tasks or external services are cleaned (one line,
  without control characters, 1000 characters at most); SQS messages are identified by
  their `MessageId`.
- Failed tasks (exception or PHP error) are logged as ERROR, then retried or put aside
  (see "Retries"; the new attempt, or the absence of new attempt, is logged as WARN); a
  queue message received too many times is put aside without processing (ERROR log the
  first time, INFO afterwards: without dead-letter queue, an SQS message comes back every
  12 hours until the end of its retention period). Manage them with the `AsynkManager`
  command. Put aside tasks are kept (even without `retries`, except with SQS): remove
  them regularly (`AsynkManager/purge`).
- Redis storage (with or without xinetd): tasks in the `asynk_tasks` hash (identifier =>
  task); identifiers in the lists `asynk` (waiting), `asynk_processing`, `asynk_failed`
  and the sorted set `asynk_delayed`; reservations in the `asynk_claims` hash (a task is
  processed only once, even if its identifier is several times in a list; the management
  operations also reserve the task while they modify it). Without Lua scripts or
  transactions, a crash between two writes can leave an identifier in the wrong list:
  `recover` repairs them (it must run regularly with Redis). The key names are fixed:
  use a Redis base dedicated to Asynk (a `flush()` or `clear('*')` of the application
  would remove the tasks). The Redis server must never evict the keys of Asynk: set
  `maxmemory-policy noeviction` (default value), even on a server dedicated to Asynk
  (otherwise, when its memory is full, Redis may evict keys of any base). With this
  policy, a full memory makes Redis refuse the writes: the tasks can't be created,
  processed or purged until some memory is freed. AOF persistence (`appendonly yes`) is
  recommended: with snapshots only, a crash of Redis loses the tasks created since the
  last snapshot, and the tasks ended since then are processed again.

## Further reading

- https://www.temma.net/en/documentation/asynk
