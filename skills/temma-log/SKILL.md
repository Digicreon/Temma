---
name: temma-log
description: Write and configure logs in a Temma PHP framework project. Use when adding log messages, tuning log levels and log classes, sending logs to Syslog, Datadog or a centralized platform with log managers, or debugging with the log/temma.log file.
license: MIT
---

# Logging in Temma

`\Temma\Base\Log` writes application logs, by default to `log/temma.log` (and to stderr
for CLI scripts, unless the `nostderr` option of `bin/comma` is given). It is initialized
by the framework and by `bin/comma` (log file and log managers): just use it.

CLI scripts write to the log file only if it already exists, can be written by their user
and is not a symbolic link: `bin/comma` never creates it (a file created by another user,
e.g. root or the deployment user, could not be written by the web server, whose log
writes would then fail). Create the log file with the web server's user. A `php://`
stream is always used, except `php://stderr` when messages are already written on stderr.

## Writing log messages

```php
use \Temma\Base\Log as TµLog;

TµLog::l('Always-written message');                       // unconditional
TµLog::l(['zone' => 'internal', 'idx' => 3]);             // any data (print_r-serialized)

TµLog::log('WARN', 'Something odd happened.');            // level + message
TµLog::log('myapp', 'DEBUG', 'Entering import loop.');    // log class + level + message
```

Each written message is cleaned (it may contain user data): carriage returns are
converted to line feeds; line feeds at the end of the message are removed; the following
lines of a multi-line message are indented with a tab (unless they already start with a
tab; lines starting with a space, like those of `print_r()`, are indented too), so a
message can't forge other log lines; control and formatting characters (ESC, C1
characters, bidirectional controls...), except line feeds and tabs, and invalid UTF-8
sequences are replaced by `?`. Callbacks and log managers receive the cleaned message.

**Levels**, from lowest to highest criticality: `DEBUG`, `INFO` (default of an unleveled
message), `NOTE` (normal but meaningful event), `WARN` (malfunction, but the current
processing can continue), `ERROR` (malfunction, the current processing must stop), `CRIT`
(risk of damaging the environment, e.g. data loss).

**Log classes** partition messages by subsystem (free labels: `'myapp'`, `'data'`...;
the framework uses `Temma/Base`, `Temma/Web`, `Temma/Asynk`...). A message appears only
if its level reaches the threshold configured for its class; the classes absent from the
configuration (and the messages without class) use the `default` threshold. Without
`loglevels`, the threshold is `WARN` for all classes. A list without a `default` key
hides the messages of all the classes it doesn't contain: always add a `default` entry.

## Configuring thresholds (`etc/temma.php`)

```php
// single threshold for everything
'loglevels' => 'ERROR',

// or per log class
'loglevels' => [
	'default'    => 'WARN',       // messages without a class, and classes not listed
	'myapp'      => 'DEBUG',      // verbose during development
	'Temma/Base' => 'ERROR',      // framework internals
],
```

Also: `logFile` (`application` section) redefines or disables (`false`) the log file (a
relative path is relative to the project root; a `php://` stream such as `php://stdout`
or `php://stderr` can be used, e.g. in a container; they are lost with the xinetd script
of Asynk, see the `temma-asynk` skill); `bufferingLoglevels` (same format as
`loglevels`: a class which is not listed uses the default value) keeps the messages
under the threshold in memory and writes them, in their order, before the next written
message (e.g. `'loglevels' => 'WARN', 'bufferingLoglevels' => 'DEBUG'` gives the debug
context of each warning or error, whatever the class). It also applies to command-line
scripts; Asynk workers remove the buffered messages at each turn of their loop. In
development, raising a class to `DEBUG` is the standard way to trace execution; in
production, keep `WARN`/`ERROR`.

## Runtime control

Static methods, rarely needed (the framework initializes everything):
`TµLog::disable()`/`enable()`, `logToStdOut(bool)`, `logToStdErr(bool)` (default for
CLI), `setLogFile($path, $ignoreErrors=false)` (a log file which can't be written throws
an exception, unless `$ignoreErrors` is true: the messages are then lost),
`clearBuffer()` (removes the buffered messages without writing them: call it at the end
of each processing of a long-running process), `addCallback($fn)` (called for each
message with request id, message, level, class).

## Log managers (Syslog, Datadog, custom)

Log managers receive every log message, to forward them to a centralized platform
(instead of, or in addition to, the log file). Declared in the `application` section:

```php
'application' => [
	'logManager' => '\Temma\LogManagers\Syslog',       // or a list of managers
	// 'logFile' => false,                             // to disable local file writing
],
```

Built-in managers:
- `\Temma\LogManagers\Syslog`: sends the messages to the local syslog server only
  (nothing is written on stderr by this manager); facility `LOG_USER` by default, option
  in `'x-syslog' => ['facility' => 'LOG_LOCAL0']` (`LOG_LOCAL0` to `LOG_LOCAL7`); message
  identifier `temma`, or the value of the PHP directive `syslog.ident` if it was changed
  (its default value is `php`);
- `\Temma\LogManagers\Datadog`: sends each message to Datadog immediately (needs the curl
  extension; the connection is kept between the messages of a process); configuration in
  `'x-datadog'` (API key, `service` name, `timeout` of each request in seconds, 2 by
  default...; see the doc page).

A custom manager implements `\Temma\Web\LogManager` with a
`log($requestId, $message, $level, $class)` method; the 4-character request identifier
groups all messages of a single request. Declare its class name in `logManager`. Put
its class in `lib/`: log managers are also loaded by `bin/comma`, and a log manager which
can't be loaded makes every command-line script fail (Asynk workers included).

## Good practices

- Use log classes from day one (`TµLog::log('myapp', ...)`) so production verbosity can
  be tuned per subsystem.
- Reserve `l()` for temporary debugging: it bypasses thresholds.
- `ERROR`/`CRIT` should mean "someone must look at this": pair them with a log manager
  or monitoring in production.

## Levels used by the web framework (`Temma/Web` class)

- `NOTE`: requests refused by the framework (invalid URL, unknown action, URL parameters
  which don't match the action's signature: 404) and refusals of the attributes (`Auth`,
  `Method`, `Methods\*`, `Referer`, `Check\*`); the entry point of the framework logs
  the HTTP 4xx errors at this level too (including the `\Temma\Exceptions\Http` and
  `\Temma\Exceptions\Application` thrown by a controller, whose message starts with
  the names of the controller and of the method; see the `temma-controller` skill).
- `ERROR`: any other exception thrown by a controller (HTTP 500), and the other errors
  reaching the entry point of the framework; the exceptions which are neither
  `\Temma\Exceptions\Http` nor `\Temma\Exceptions\Application` are logged with their
  stack trace (`\Temma\Exceptions\Framework` included, e.g. output data which don't
  respect the validation contract: `BAD_OUTPUT` code, HTTP 500).

## Further reading

- https://www.temma.net/en/documentation/log
- https://www.temma.net/en/documentation/log-managers
- https://www.temma.net/en/documentation/log-syslog
- https://www.temma.net/en/documentation/log-datadog
