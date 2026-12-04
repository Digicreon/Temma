#!/usr/bin/php
<?php

/**
 * Comma (command-line manager) validation script:
 * - command designation forms: "Obj action", "Obj:action", "Obj::action", "Obj/action";
 * - positional parameters, URL-like ("Obj/action/val1/val2") or as separate arguments;
 * - named parameters ("--param=value", "--flag") and combination with positional ones;
 * - the '--' end-of-options marker for values starting with a dash;
 * - automatic fallback on the \Temma\Cli namespace for framework's built-in commands;
 * - with the DEBUG log level of the 'Temma/Cli' class (own level, default level or single level), the stack trace is
 *   displayed on the error output (exit code 1), also when the command replaced its error output (xinetd script);
 * - an exception thrown by a command is displayed and logged at the ERROR level, also an HTTP 500 error thrown by the
 *   application with a previous exception, and a PHP error (\Error) thrown by the constructor of the controller;
 * - an error converted to an HTTP 500 error by \Temma\Web\Controller is logged once (by the controller), and the
 *   message of the original exception is displayed (tested if the controller keeps the original exception as previous
 *   exception);
 * - a flow control exception (FlowHalt) ends the command like the corresponding returned status (no error);
 * - an error raised when a data source or a log manager is created (invalid DSN, PHP error or framework exception
 *   raised by a constructor, exception without message) is displayed and logged like an error of a command (place of
 *   the error, stack trace with the DEBUG log level), without fatal error; a log manager which doesn't exist or doesn't
 *   implement the interface is displayed as such;
 * - a log file which can't be written, or a log manager whose log() method raises an error, doesn't hide the error of
 *   the command (exit code 1, no fatal error).
 * Builds a sandbox application and runs the real bin/comma script as a subprocess.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');

/* ********** SANDBOX APPLICATION ********** */
$appPath = sys_get_temp_dir() . '/temma-comma-test-' . getmypid();
foreach (['bin', 'cli', 'cli/Temma/Cli', 'etc', 'log', 'tmp', 'www'] as $dir)
	mkdir("$appPath/$dir", 0755, true);
register_shutdown_function(function() use ($appPath) {
	exec('rm -rf ' . escapeshellarg($appPath));
});
// real comma script (copied, because it resolves the project root from its own path)
copy(__DIR__ . '/../bin/comma', "$appPath/bin/comma");
// framework library
symlink(realpath(__DIR__ . '/../lib'), "$appPath/lib");
// configuration
file_put_contents("$appPath/etc/temma.php", "<?php return ['application' => ['dataSources' => []], 'loglevels' => 'CRIT'];");
// CLI test controller
file_put_contents("$appPath/cli/TestMath.php", <<<'EOT'
<?php
class TestMath extends \Temma\Web\Controller {
	public function __invoke() {
		print("root\n");
	}
	public function add(string $a='0', string $b='0', string $c='0') {
		print(((int)$a + (int)$b + (int)$c) . "\n");
	}
	public function show(string $text='') {
		print("[$text]\n");
	}
	public function flag(bool $verbose=false) {
		print($verbose ? "on\n" : "off\n");
	}
	public function fail() {
		throw new \Temma\Exceptions\Http('Invalid input.', 400);
	}
	public function crash() {
		// HTTP 500 error thrown by the application, with a previous exception
		throw new \Temma\Exceptions\Http('Payment failed.', 500, new \RuntimeException('Timeout.'));
	}
	public function disk() {
		// error converted to an HTTP 500 error by the controller
		throw new \RuntimeException('Disk full.');
	}
	public function halt() {
		throw new \Temma\Exceptions\FlowHalt();
	}
}
EOT);
// configuration with a log file (which must exist: it is never created by the command line)
file_put_contents("$appPath/etc/temma-log.php", "<?php return ['application' => ['dataSources' => [], 'logFile' => 'log/temma.log'], 'loglevels' => 'WARN'];");
// configuration with the DEBUG log level for the command line
file_put_contents("$appPath/etc/temma-debug.php", "<?php return ['application' => ['dataSources' => []], 'loglevels' => ['default' => 'WARN', 'Temma/Cli' => 'DEBUG']];");
// configurations with the DEBUG log level as default level, and as single level
file_put_contents("$appPath/etc/temma-debug-default.php", "<?php return ['application' => ['dataSources' => []], 'loglevels' => ['default' => 'DEBUG']];");
file_put_contents("$appPath/etc/temma-debug-single.php", "<?php return ['application' => ['dataSources' => []], 'loglevels' => 'DEBUG'];");
// command which closes the error output (like the xinetd script, whose error output is replaced by /dev/null), then
// fails
file_put_contents("$appPath/cli/Closer.php", <<<'EOT'
<?php
class Closer extends \Temma\Web\Controller {
	private $_null = null;
	public function __wakeup() {
		fclose(STDERR);
		$this->_null = fopen('/dev/null', 'w');
	}
	public function run() {
		throw new \RuntimeException('Storage unavailable.');
	}
}
EOT);
// command whose controller constructor throws a PHP error
file_put_contents("$appPath/cli/Broken.php", <<<'EOT'
<?php
class Broken extends \Temma\Web\Controller {
	public function __construct(...$args) {
		throw new \Error('Broken constructor.');
	}
	public function run() {
		print("run\n");
	}
}
EOT);
touch("$appPath/log/temma.log");
// application controller taking precedence over the \Temma\Cli fallback
file_put_contents("$appPath/cli/Hello.php", <<<'EOT'
<?php
class Hello extends \Temma\Web\Controller {
	public function world() {
		print("app\n");
	}
}
EOT);
// fake framework built-in commands (autoloaded from the 'cli' directory of the sandbox)
file_put_contents("$appPath/cli/Temma/Cli/Hello.php", <<<'EOT'
<?php
namespace Temma\Cli;
class Hello extends \Temma\Web\Controller {
	public function world() {
		print("framework\n");
	}
}
EOT);
file_put_contents("$appPath/cli/Temma/Cli/Greet.php", <<<'EOT'
<?php
namespace Temma\Cli;
class Greet extends \Temma\Web\Controller {
	public function hi(string $name='nobody') {
		print("hi $name\n");
	}
}
EOT);
// fake framework built-in command in a sub-namespace
mkdir("$appPath/cli/Temma/Cli/Sub", 0755, true);
file_put_contents("$appPath/cli/Temma/Cli/Sub/Task.php", <<<'EOT'
<?php
namespace Temma\Cli\Sub;
class Task extends \Temma\Web\Controller {
	public function run() {
		print("subtask\n");
	}
}
EOT);
// fake front controller and static file (for the development server tests)
file_put_contents("$appPath/www/index.php", '<?php print("FRONT:" . $_SERVER["REQUEST_URI"] . ":" . getenv("ENVIRONMENT"));');
file_put_contents("$appPath/www/static.txt", 'STATIC-OK');
// namespaced application controller
mkdir("$appPath/cli/App", 0755, true);
file_put_contents("$appPath/cli/App/Deep.php", <<<'EOT'
<?php
namespace App;
class Deep extends \Temma\Web\Controller {
	public function run(string $x='') {
		print("deep:$x\n");
	}
}
EOT);

/* ********** TEST HARNESS ********** */
$count = 0;
$failed = 0;
function check(string $label, bool $ok) : void {
	global $count, $failed;
	$count++;
	if (!$ok)
		$failed++;
	print(TµAnsi::faint(sprintf('%02d', $count)) . ' ' .
	      TµAnsi::color(($ok ? 'green' : 'red'), ($ok ? 'OK' : 'KO')) . ' ' .
	      "$label\n");
}
// run a comma command in the sandbox, return [stdout, exit code]
function comma(string $args) : array {
	global $appPath;
	exec('cd ' . escapeshellarg($appPath) . " && php bin/comma $args 2>/dev/null", $output, $code);
	return ([implode("\n", $output), $code]);
}

/* ********** COMMAND DESIGNATION FORMS ********** */
print(TµAnsi::bold("Command designation forms\n"));
[$out, $code] = comma('TestMath add --a=3 --b=4');
check("historical form 'Obj action --params'", $out === '7' && $code === 0);
[$out, ] = comma('TestMath:add --a=3 --b=4');
check("colon form 'Obj:action'", $out === '7');
[$out, ] = comma('TestMath::add --a=3 --b=4');
check("double-colon form 'Obj::action'", $out === '7');
[$out, ] = comma('TestMath/add --a=3 --b=4');
check("slash form 'Obj/action'", $out === '7');
[$out, ] = comma('TestMath');
check("root action 'Obj' alone", $out === 'root');
[$out, ] = comma("'\\App\\Deep/run' --x=ok");
check("namespaced object '\\App\\Deep/run'", $out === 'deep:ok');

/* ********** POSITIONAL PARAMETERS ********** */
print(TµAnsi::bold("Positional parameters\n"));
[$out, ] = comma('TestMath/add/3/4');
check("URL-like 'Obj/action/val1/val2'", $out === '7');
[$out, ] = comma('TestMath/add/3/4/-5');
check("URL-like with negative value", $out === '2');
[$out, ] = comma('TestMath:add/3/4');
check("mixed separators 'Obj:action/val1/val2'", $out === '7');
[$out, ] = comma('TestMath add 3 4');
check("space-separated values 'Obj action val1 val2'", $out === '7');
[$out, ] = comma('TestMath/add 3 4');
check("slash form with space-separated values", $out === '7');
[$out, ] = comma('TestMath/add/3 4');
check("URL-like and space-separated values combined", $out === '7');
[$out, ] = comma("TestMath show /var/www");
check("space-separated value containing slashes", $out === '[/var/www]');

/* ********** NAMED AND COMBINED PARAMETERS ********** */
print(TµAnsi::bold("Named and combined parameters\n"));
[$out, ] = comma('TestMath/add/3 --b=4');
check("positional combined with named", $out === '7');
[$out, ] = comma('TestMath/flag --verbose');
check("boolean flag parameter", $out === 'on');
[$out, ] = comma("TestMath/show --text='a b'");
check("quoted named value", $out === '[a b]');

/* ********** THE '--' MARKER ********** */
print(TµAnsi::bold("The '--' end-of-options marker\n"));
[$out, ] = comma('TestMath/add 3 4 -- -5');
check("negative value after '--'", $out === '2');
[$out, ] = comma('TestMath/add --b=3 -- -5');
check("'--' marker after a named parameter", $out === '-2');
[$out, ] = comma('TestMath/show -- --raw');
check("value looking like an option after '--'", $out === '[--raw]');

/* ********** ERRORS ********** */
print(TµAnsi::bold("Errors\n"));
[$out, $code] = comma('TestMath/add -5');
check("single-dash argument rejected", $code === 2);
[$out, $code] = comma('TestMath --a=3');
check("no parameter allowed for the root action", $code === 1);
[$out, $code] = comma('NoSuchObject/action');
check("unknown object", $code === 3);

/* ********** \Temma\Cli FALLBACK ********** */
print(TµAnsi::bold("Fallback on the \\Temma\\Cli namespace\n"));
[$out, ] = comma('Greet/hi/Bob');
check("fallback 'Greet/hi' => \\Temma\\Cli\\Greet", $out === 'hi Bob');
[$out, ] = comma('Hello/world');
check("application controller takes precedence", $out === 'app');
[$out, ] = comma("'\\Temma\\Cli\\Hello/world'");
check("explicit framework namespace still works", $out === 'framework');
[$out, ] = comma("'Sub\\Task/run'");
check("fallback works for sub-namespaces", $out === 'subtask');
[$out, ] = comma("'App\\Deep/run' --x=ok");
check("relative application namespace takes precedence", $out === 'deep:ok');

/* ********** ERRORS ********** */
print(TµAnsi::bold("Errors\n"));
[$out, $code] = comma('nostderr conf=etc/temma-log.php TestMath/fail');
$log = (string)file_get_contents("$appPath/log/temma.log");
check("an exception stops the command with an error message, logged at the ERROR level",
      ($code === 1) && str_contains($out, 'Invalid input.') && str_contains($log, 'ERROR') && str_contains($log, 'Invalid input.') &&
      str_contains($log, "$appPath/cli/TestMath.php"));
file_put_contents("$appPath/log/temma.log", '');
// DEBUG log level: the stack trace is displayed on the error output, the exit code is still 1; returns the standard
// output, the error output and the exit code
function debugCommand(string $configFile, string $command) : array {
	global $appPath;
	exec('cd ' . escapeshellarg($appPath) . " && php bin/comma nostderr conf=etc/$configFile $command 2>tmp/stderr.txt", $output, $code);
	$stderr = (string)file_get_contents("$appPath/tmp/stderr.txt");
	unlink("$appPath/tmp/stderr.txt");
	return ([implode("\n", $output), $stderr, $code]);
}
[$out, $stderr, $code] = debugCommand('temma-debug.php', 'TestMath/fail');
check("DEBUG log level: the stack trace of the exception is displayed on the error output, the exit code is 1",
      ($code === 1) && str_contains($out, 'Invalid input.') && !str_contains($out, '#0 ') && str_contains($stderr, '#0 ') &&
      str_contains($stderr, 'Temma\\Exceptions\\Http') && !str_contains($stderr, 'Fatal error'));
[$out, $stderr, $code] = debugCommand('temma-debug-default.php', 'TestMath/fail');
check("DEBUG log level as default level: the stack trace is displayed", ($code === 1) && str_contains($stderr, '#0 '));
[$out, $stderr, $code] = debugCommand('temma-debug-single.php', 'TestMath/fail');
check("DEBUG log level as single level: the stack trace is displayed", ($code === 1) && str_contains($stderr, '#0 '));
[$out, $stderr, $code] = debugCommand('temma-log.php', 'TestMath/fail');
check("WARN log level: no stack trace", ($code === 1) && !str_contains($stderr, '#0 '));
[$out, $stderr, $code] = debugCommand('temma-debug-single.php', 'Closer/run');
check("DEBUG log level, error output closed by the command: the exit code is 1, no fatal error",
      ($code === 1) && !str_contains($out . $stderr, 'Fatal error'));
file_put_contents("$appPath/log/temma.log", '');
[$out, $code] = comma('nostderr conf=etc/temma-log.php Broken/run');
$log = (string)file_get_contents("$appPath/log/temma.log");
check("a PHP error thrown by the constructor of the controller is displayed and logged at the ERROR level",
      ($code === 1) && str_contains($out, 'Broken constructor.') && str_contains($log, 'ERROR') && str_contains($log, 'Broken constructor.'));
file_put_contents("$appPath/log/temma.log", '');
[$out, $code] = comma('nostderr conf=etc/temma-log.php TestMath/halt');
check("a FlowHalt exception ends the command like the EXEC_HALT status, without error",
      ($code === \Temma\Web\Controller::EXEC_HALT) && !str_contains($out, 'Error') && ((string)file_get_contents("$appPath/log/temma.log") === ''));
// (does the controller keep the original exception as previous exception of the HTTP 500 error?)
eval('class CommaTestThrower extends \Temma\Web\Controller { public function go() { throw new \RuntimeException("x"); } }');
$request = new \Temma\Web\Request(false);
$request->setParams([]);
\Temma\Base\Log::disable();
try {
	(new \Temma\Web\Controller(new \Temma\Base\Loader(['request' => $request])))->_subProcess('CommaTestThrower', 'go');
	$keepsPrevious = false;
} catch (\Temma\Exceptions\Http $e) {
	$keepsPrevious = ($e->getPrevious() instanceof \RuntimeException);
}
if ($keepsPrevious) {
	file_put_contents("$appPath/log/temma.log", '');
	[$out, $code] = comma('nostderr conf=etc/temma-log.php TestMath/disk');
	$log = (string)file_get_contents("$appPath/log/temma.log");
	check("an error converted by the controller is logged once, and the message of the original exception is displayed",
	      ($code === 1) && str_contains($out, 'Disk full.') && (substr_count($log, ' ERROR ') === 1));
	[$out, $stderr, $code] = debugCommand('temma-debug.php', 'TestMath/disk');
	check("DEBUG log level: the stack trace of the original exception of a converted error is displayed",
	      ($code === 1) && str_contains($stderr, 'RuntimeException') && str_contains($stderr, '#0 '));
} else {
	print(TµAnsi::faint("(error converted by the controller: not tested, the controller doesn't keep the original exception)\n"));
}
[$out, $code] = comma('nostderr conf=etc/temma-log.php TestMath/crash');
$log = (string)file_get_contents("$appPath/log/temma.log");
check("an HTTP 500 error thrown by the application with a previous exception is logged and displayed",
      ($code === 1) && str_contains($out, 'Payment failed.') && str_contains($log, 'ERROR') && str_contains($log, 'Payment failed.'));
file_put_contents("$appPath/etc/temma-bad-dsn.php", "<?php return ['application' => ['dataSources' => ['cache' => 'redis://localhost/abc'], " .
                                                    "'logFile' => 'log/temma.log'], 'loglevels' => 'WARN'];");
file_put_contents("$appPath/log/temma.log", '');
exec('cd ' . escapeshellarg($appPath) . ' && php bin/comma nostderr conf=etc/temma-bad-dsn.php TestMath/add/1/2 2>&1', $badDsnOutput, $code);
$out = implode("\n", $badDsnOutput);
$log = (string)file_get_contents("$appPath/log/temma.log");
check("a data source which can't be created (invalid DSN) is displayed and logged at the ERROR level, without fatal error",
      ($code === 1) && str_contains($out, 'Invalid Redis DSN') && !str_contains($out, 'Fatal error') && str_contains($log, 'ERROR') &&
      str_contains($log, 'Invalid Redis DSN'));
// (data source objects whose constructor raises a PHP error, or throws an exception without message)
file_put_contents("$appPath/cli/CommaBrokenDs.php", '<?php class CommaBrokenDs extends \Temma\Base\Datasource { ' .
                                                    'public function __construct() { $object = null; $object->connect(); } }');
file_put_contents("$appPath/cli/CommaSilentDs.php", '<?php class CommaSilentDs extends \Temma\Base\Datasource { ' .
                                                    'public function __construct() { throw new \RuntimeException(); } }');
foreach (['broken' => 'CommaBrokenDs', 'silent' => 'CommaSilentDs'] as $name => $class) {
	file_put_contents("$appPath/etc/temma-ds-$name.php", "<?php return ['application' => ['dataSources' => ['ds' => ['object' => '\\$class']], " .
	                                                     "'logFile' => 'log/temma.log'], 'loglevels' => ['default' => 'WARN', 'Temma/Cli' => 'DEBUG']];");
}
file_put_contents("$appPath/log/temma.log", '');
[$out, $stderr, $code] = debugCommand('temma-ds-broken.php', 'TestMath/add/1/2');
$log = (string)file_get_contents("$appPath/log/temma.log");
check("a PHP error raised by a data source object is logged with its place and displayed, its stack trace is displayed with the DEBUG log level",
      ($code === 1) && str_contains($out, 'Call to a member function connect() on null') && str_contains($log, 'ERROR') &&
      str_contains($log, 'CommaBrokenDs.php:1') && str_contains($stderr, '#0 ') && !str_contains($out . $stderr, 'Fatal error'));
file_put_contents("$appPath/log/temma.log", '');
[$out, $stderr, $code] = debugCommand('temma-ds-silent.php', 'TestMath/add/1/2');
$log = (string)file_get_contents("$appPath/log/temma.log");
check("an exception without message thrown by a data source object is displayed as 'Error' and logged with its place",
      ($code === 1) && str_contains($out, 'Error') && str_contains($log, 'RuntimeException') && str_contains($log, 'CommaSilentDs.php:1'));
// (log managers: a PHP error raised by the constructor, and a log manager which doesn't exist)
file_put_contents("$appPath/cli/CommaBrokenLogManager.php", '<?php class CommaBrokenLogManager implements \Temma\Web\LogManager { ' .
                                                            'public function __construct() { $object = null; $object->connect(); } ' .
                                                            'public function log(?string $traceId, string $text, ?string $priority, ?string $class) : void {} }');
foreach (['broken' => '\\\\CommaBrokenLogManager', 'missing' => '\\\\CommaNoSuchLogManager'] as $name => $class) {
	file_put_contents("$appPath/etc/temma-lm-$name.php", "<?php return ['application' => ['dataSources' => [], 'logManager' => '$class', " .
	                                                     "'logFile' => 'log/temma.log'], 'loglevels' => ['default' => 'WARN', 'Temma/Cli' => 'DEBUG']];");
}
file_put_contents("$appPath/log/temma.log", '');
[$out, $stderr, $code] = debugCommand('temma-lm-broken.php', 'TestMath/add/1/2');
$log = (string)file_get_contents("$appPath/log/temma.log");
check("a PHP error raised by the constructor of a log manager is logged with its place and displayed, its stack trace is displayed with the DEBUG log level",
      ($code === 1) && str_contains($out, 'Call to a member function connect() on null') && str_contains($log, 'CommaBrokenLogManager.php:1') &&
      str_contains($stderr, '#0 ') && !str_contains($out . $stderr, "doesn't exist") && !str_contains($out . $stderr, 'Fatal error'));
file_put_contents("$appPath/log/temma.log", '');
[$out, $stderr, $code] = debugCommand('temma-lm-missing.php', 'TestMath/add/1/2');
$log = (string)file_get_contents("$appPath/log/temma.log");
check("a log manager which doesn't exist is displayed and logged as such",
      ($code === 1) && str_contains($out, "Log manager '\\CommaNoSuchLogManager' doesn't exist.") && str_contains($log, "doesn't exist."));
// (log file which can't be written when the error is logged)
file_put_contents("$appPath/etc/temma-log-unwritable.php", "<?php return ['application' => ['dataSources' => [], 'logFile' => 'php://fd/99'], " .
                                                           "'loglevels' => 'WARN'];");
[$out, $stderr, $code] = debugCommand('temma-log-unwritable.php', 'TestMath/fail');
check("the log file can't be written: the error of the command is displayed anyway, the exit code is 1",
      ($code === 1) && str_contains($out, 'Invalid input.') && !str_contains($out . $stderr, 'Fatal error'));
file_put_contents("$appPath/etc/temma-lm-missing-unwritable.php", "<?php return ['application' => ['dataSources' => [], " .
                                                                  "'logManager' => '\\\\CommaNoSuchLogManager', 'logFile' => 'php://fd/99'], " .
                                                                  "'loglevels' => 'WARN'];");
[$out, $stderr, $code] = debugCommand('temma-lm-missing-unwritable.php', 'TestMath/add/1/2');
check("the log file can't be written: a log manager which doesn't exist is displayed as such",
      ($code === 1) && str_contains($out, "Log manager '\\CommaNoSuchLogManager' doesn't exist.") && !str_contains($out . $stderr, 'Fatal error'));
// (log managers: framework exception thrown by the constructor, log manager whose log() method raises an error)
file_put_contents("$appPath/cli/CommaConfigLogManager.php", '<?php class CommaConfigLogManager implements \Temma\Web\LogManager { ' .
                                                            'public function __construct() { throw new \Temma\Exceptions\Framework("Missing log configuration.", ' .
                                                            '\Temma\Exceptions\Framework::CONFIG); } ' .
                                                            'public function log(?string $traceId, string $text, ?string $priority, ?string $class) : void {} }');
file_put_contents("$appPath/cli/CommaThrowingLogManager.php", '<?php class CommaThrowingLogManager implements \Temma\Web\LogManager { ' .
                                                              'public function log(?string $traceId, string $text, ?string $priority, ?string $class) : void { ' .
                                                              'throw new \RuntimeException("Log service unreachable."); } }');
file_put_contents("$appPath/cli/CommaNotALogManager.php", '<?php class CommaNotALogManager { }');
$logManagerConfigs = [
	'config'          => "'\\\\CommaConfigLogManager'",
	'throwing'        => "'\\\\CommaThrowingLogManager'",
	'throwing-notalm' => "['\\\\CommaThrowingLogManager', '\\\\CommaNotALogManager']",
];
foreach ($logManagerConfigs as $name => $logManager) {
	file_put_contents("$appPath/etc/temma-lm-$name.php", "<?php return ['application' => ['dataSources' => [], 'logManager' => $logManager, " .
	                                                     "'logFile' => 'log/temma.log'], 'loglevels' => ['default' => 'WARN', 'Temma/Cli' => 'DEBUG']];");
}
file_put_contents("$appPath/log/temma.log", '');
[$out, $stderr, $code] = debugCommand('temma-lm-config.php', 'TestMath/add/1/2');
$log = (string)file_get_contents("$appPath/log/temma.log");
check("a framework exception thrown by the constructor of a log manager is logged with its place, its stack trace is displayed with the DEBUG log level",
      ($code === 1) && str_contains($out, 'Missing log configuration.') && str_contains($log, 'CommaConfigLogManager.php:1') &&
      str_contains($stderr, '#0 '));
[$out, $stderr, $code] = debugCommand('temma-lm-throwing.php', 'TestMath/fail');
check("a log manager whose log() method raises an error: the error of the command is displayed, the exit code is 1",
      ($code === 1) && str_contains($out, 'Invalid input.') && !str_contains($out . $stderr, 'Fatal error'));
[$out, $stderr, $code] = debugCommand('temma-lm-throwing-notalm.php', 'TestMath/add/1/2');
check("a log manager whose log() method raises an error: an invalid log manager is displayed as such",
      ($code === 1) && str_contains($out, "Log manager '\\CommaNotALogManager' doesn't implement") && !str_contains($out . $stderr, 'Fatal error'));

/* ********** HELP ********** */
print(TµAnsi::bold("Help\n"));
[$out, $code] = comma('help TestMath/add');
check("'help Obj/action' accepted", $code === 0 && str_contains($out, 'add') && !str_contains($out, 'Action: show'));
[$out, $code] = comma('help Greet');
check("'help' uses the \\Temma\\Cli fallback", $code === 0 && str_contains($out, 'hi'));

/* ********** BUFFERING OF THE LOG MESSAGES ********** */
print(TµAnsi::bold("Buffering of the log messages\n"));
file_put_contents("$appPath/cli/LogBuffer.php", <<<'EOT'
<?php
class LogBuffer extends \Temma\Web\Controller {
	public function run() {
		\Temma\Base\Log::log('App/Test', 'INFO', 'buffered-context');
		\Temma\Base\Log::log('App/Other', 'WARN', 'written-warning');
	}
}
EOT);
file_put_contents("$appPath/etc/temma-buffering.php", "<?php return ['application' => ['dataSources' => []], 'loglevels' => 'WARN', " .
                                                      "'bufferingLoglevels' => 'INFO'];");
file_put_contents("$appPath/etc/temma-nobuffering.php", "<?php return ['application' => ['dataSources' => []], 'loglevels' => 'WARN'];");
// returns the error output of a command
function commaStderr(string $args) : string {
	global $appPath;
	exec('cd ' . escapeshellarg($appPath) . " && php bin/comma $args 2>&1 >/dev/null", $output);
	return (implode("\n", $output));
}
$stderr = commaStderr('conf=etc/temma-buffering.php LogBuffer/run');
$infoPos = strpos($stderr, 'buffered-context');
$warnPos = strpos($stderr, 'written-warning');
check("'bufferingLoglevels' is applied by the command line: the buffered message is written before the next written message",
      ($infoPos !== false) && ($warnPos !== false) && ($infoPos < $warnPos));
$stderr = commaStderr('conf=etc/temma-nobuffering.php LogBuffer/run');
check("without 'bufferingLoglevels', the messages under the threshold are not written",
      !str_contains($stderr, 'buffered-context') && str_contains($stderr, 'written-warning'));

/* ********** DEVELOPMENT SERVER ********** */
print(TµAnsi::bold("Development server (Temma/serve)\n"));
$port = 20000 + (getmypid() % 10000);
// launch the server in its own session, to be able to kill the whole process group
exec('cd ' . escapeshellarg($appPath) . " && setsid php bin/comma Temma/serve/$port --env=testenv > tmp/serve.log 2>&1 & echo \$!", $pidOutput);
$servePid = (int)($pidOutput[0] ?? 0);
register_shutdown_function(function() use ($servePid) {
	if ($servePid)
		exec("kill -- -$servePid 2>/dev/null");
});
// wait for the server to be up
$up = false;
for ($i = 0; $i < 50; $i++) {
	usleep(100000);
	if (($sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2))) {
		fclose($sock);
		$up = true;
		break;
	}
}
check('the server starts', $up);
check('static files are served as-is', @file_get_contents("http://127.0.0.1:$port/static.txt") === 'STATIC-OK');
check('other URLs are routed to the front controller', @file_get_contents("http://127.0.0.1:$port/foo/bar?x=1") === 'FRONT:/foo/bar?x=1:testenv');
$serveLog = (string)@file_get_contents("$appPath/tmp/serve.log");
check("the banner shows the '.localhost' URL", str_contains($serveLog, ".localhost:$port"));
exec('cd ' . escapeshellarg($appPath) . " && php bin/comma Temma/serve/$port 2>/dev/null", $busyOutput, $busyCode);
check('busy port => error', $busyCode !== 0);

/* ********** RESULT ********** */
print(TµAnsi::bold($failed ? "$failed test(s) failed out of $count\n" : "All tests passed ($count)\n"));
exit($failed ? 1 : 0);

