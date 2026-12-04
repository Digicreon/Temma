#!/usr/bin/php
<?php

/**
 * Validation script for the log messages (\Temma\Base\Log):
 * - the following lines of a multi-line message are indented (a message can't forge other log lines);
 * - control characters (terminal escape sequences, C1 controls, bidirectional controls) are replaced by question marks;
 * - line feeds and tabs are kept (except the line feeds at the end of the message), invalid UTF-8 sequences are
 *   replaced;
 * - the callbacks receive the cleaned message;
 * - a log file which can't be written throws an exception, unless the writing errors are ignored (no exception nor PHP
 *   warning, the callbacks still receive the messages);
 * - the Datadog log manager sends each message immediately (JSON content, API key), on the same connection (local
 *   keep-alive HTTP server), and doesn't wait more than its timeout (2 seconds by default, "timeout" key of the
 *   "x-datadog" configuration) for a server which doesn't answer (local server which accepts the connections and never
 *   answers); without the curl extension, the Datadog tests are skipped.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');

/* ********** TEST MICRO-FRAMEWORK ********** */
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
// writes a log message and returns the written lines
function logLines(mixed $message) : array {
	ob_start();
	\Temma\Base\Log::log('Temma/Test', 'WARN', $message);
	$output = ob_get_clean();
	return (explode("\n", rtrim($output, "\n")));
}
\Temma\Base\Log::logToStdOut();

/* ********** TESTS ********** */
print(TµAnsi::bold("Log messages\n"));
$lines = logLines("first line\n2026-01-01T00:00:00+01:00 [abcd] CRIT -Temma/Web- forged line");
check('the following lines of a message are indented (no forged line)',
      (count($lines) === 2) && preg_match('/^\d{4}-\S+ \[\w+\] WARN .*first line$/', $lines[0]) &&
      ($lines[1] === "\t2026-01-01T00:00:00+01:00 [abcd] CRIT -Temma/Web- forged line"));
$lines = logLines("a\rb\r\nc");
check('carriage returns are line feeds, and the following lines are indented', (count($lines) === 3) && ($lines[1] === "\tb") && ($lines[2] === "\tc"));
$lines = logLines("a\n\tb\nc");
check('a following line which already starts with a tab is not indented again', (count($lines) === 3) && ($lines[1] === "\tb") && ($lines[2] === "\tc"));
$lines = logLines("esc \e]0;title\x07 csi \e[2J c1 \u{9B}31m bidi \u{202E}x tab\tend \xff");
check('control characters are replaced by question marks, tabs are kept, invalid UTF-8 is replaced',
      str_ends_with($lines[0], "esc ?]0;title? csi ?[2J c1 ?31m bidi ?x tab\tend ?"));
$lines = logLines("first line\n 2026-01-01T00:00:00+01:00 [abcd] CRIT forged line starting with a space");
check('a following line which starts with a space is indented too', $lines[1] === "\t 2026-01-01T00:00:00+01:00 [abcd] CRIT forged line starting with a space");
$lines = logLines(['key' => 'value']);
check('the following lines of an array (print_r) are indented',
      ($lines[1] === "\t(") && ($lines[2] === "\t    [key] => value") && ($lines[3] === "\t)"));
check('a message which ends with a line feed doesn\'t add an empty line', count($lines) === 4);
$lines = logLines("response\r\n");
check('a message which ends with a carriage return and a line feed doesn\'t add an empty line', count($lines) === 1);
// the callbacks (and the log managers) receive the cleaned message
$received = null;
\Temma\Base\Log::addCallback(function($traceId, $message) use (&$received) {
	$received = $message;
});
logLines("a\nb \e[2J");
check('the callbacks receive the cleaned message', is_string($received) && str_ends_with($received, "a\n\tb ?[2J"));

print(TµAnsi::bold("Log file writing errors\n"));
\Temma\Base\Log::logToStdOut(false);
// PHP warnings are counted (except those suppressed with @)
$warnings = 0;
set_error_handler(function(int $errno) use (&$warnings) {
	if (error_reporting() & $errno)
		$warnings++;
	return (true);
});
// (a stream which can't be opened: the writing fails, as on a full disk)
\Temma\Base\Log::setLogFile('php://fd/99');
try {
	\Temma\Base\Log::log('Temma/Test', 'WARN', 'lost message');
	$thrown = false;
} catch (\Temma\Exceptions\IO $e) {
	$thrown = true;
}
check('a log file which can\'t be written throws an exception', $thrown);
\Temma\Base\Log::setLogFile('php://fd/99', true);
$received = null;
$warnings = 0;
try {
	\Temma\Base\Log::log('Temma/Test', 'WARN', 'ignored error');
	$thrown = false;
} catch (\Throwable $e) {
	$thrown = true;
}
check('writing errors ignored: no exception nor PHP warning, the callbacks receive the message',
      !$thrown && ($warnings === 0) && is_string($received) && str_ends_with($received, 'ignored error'));
restore_error_handler();

print(TµAnsi::bold("Datadog log manager\n"));
/**
 * Create a Datadog log manager.
 * @param	string	$url		Datadog URL.
 * @param	mixed	$timeout	Configured timeout.
 * @return	\Temma\LogManagers\Datadog	The log manager.
 */
function datadogManager(string $url, mixed $timeout) : \Temma\LogManagers\Datadog {
	$config = new class($url, $timeout) {
		public function __construct(private string $_url, private mixed $_timeout) {
		}
		public function xtra(string $section, string $key) : mixed {
			return (['url' => $this->_url, 'apiKey' => 'secret-key', 'service' => 'test', 'timeout' => $this->_timeout][$key] ?? null);
		}
	};
	return (new \Temma\LogManagers\Datadog(new \Temma\Base\Loader(['config' => $config])));
}
/**
 * Return the duration of the sending of a message, in seconds.
 * @param	string	$url		Datadog URL.
 * @param	mixed	$timeout	Configured timeout.
 * @return	float	The duration.
 */
function datadogDuration(string $url, mixed $timeout) : float {
	$datadog = datadogManager($url, $timeout);
	$start = microtime(true);
	$datadog->log('abcd', 'message', 'ERROR', 'Temma/Test');
	return (microtime(true) - $start);
}
if (!extension_loaded('curl')) {
	print(TµAnsi::color('yellow', "The curl extension is not loaded, Datadog tests skipped.") . "\n");
} else {
	// local keep-alive HTTP server (separate process): records each request (connection number, API key, content)
	$workDir = sys_get_temp_dir() . '/temma-log-test-' . bin2hex(random_bytes(6));
	if (!mkdir($workDir, 0700))
		exit(1);
	register_shutdown_function(function() use ($workDir) {
		exec('rm -rf ' . escapeshellarg($workDir));
	});
	file_put_contents("$workDir/server.php", <<<'EOT'
		<?php
		$server = stream_socket_server('tcp://127.0.0.1:0');
		print(stream_socket_get_name($server, false) . "\n");
		$connection = 0;
		while (($client = @stream_socket_accept($server, 20))) {
			$connection++;
			// requests sent on the connection
			while (($line = fgets($client)) !== false) {
				$headers = [];
				while (($line !== false) && (trim($line) !== '')) {
					[$name, $value] = array_pad(explode(':', $line, 2), 2, '');
					$headers[mb_strtolower(trim($name))] = trim($value);
					$line = fgets($client);
				}
				$length = (int)($headers['content-length'] ?? 0);
				$body = '';
				while (strlen($body) < $length && (($chunk = fread($client, $length - strlen($body))) !== false) && ($chunk !== ''))
					$body .= $chunk;
				file_put_contents($argv[1], json_encode(['connection' => $connection, 'key' => ($headers['dd-api-key'] ?? null), 'body' => $body], JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
				fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 2\r\n\r\n{}");
			}
			fclose($client);
		}

		EOT);
	$process = proc_open([PHP_BINARY, '-d', 'memory_limit=512M', "$workDir/server.php", "$workDir/requests.txt"], [1 => ['pipe', 'w']], $pipes);
	$address = trim((string)fgets($pipes[1]));
	$datadog = datadogManager("http://$address/api/v2/logs", 5);
	$datadog->log('abcd', 'first message é', 'ERROR', 'Temma/Test');
	$datadog->log('abcd', 'second message', 'WARN', 'Temma/Test');
	$datadog->log('efgh', 'third message', 'NOTE', null);
	unset($datadog);
	usleep(200000);
	proc_terminate($process);
	proc_close($process);
	$requests = array_map(fn($line) => json_decode($line, true), file("$workDir/requests.txt", FILE_IGNORE_NEW_LINES) ?: []);
	$first = json_decode($requests[0]['body'] ?? '', true);
	check('Datadog: each message is sent, with the API key and the JSON content',
	      (count($requests) === 3) && (($requests[0]['key'] ?? null) === 'secret-key') && (($first['message'] ?? null) === 'first message é') &&
	      (($first['status'] ?? null) === 'ERROR') && (($first['ddtags'] ?? null) === 'traceId:abcd,class:Temma/Test') &&
	      (($first['service'] ?? null) === 'test'));
	check('Datadog: the connection is kept between the messages', array_column($requests, 'connection') === [1, 1, 1]);
	// local server: the connections are accepted by the system (listening socket), but never answered
	$server = stream_socket_server('tcp://127.0.0.1:0');
	$serverAddress = stream_socket_get_name($server, false);
	$duration = datadogDuration("http://$serverAddress/api/v2/logs", 0.5);
	check('Datadog: the configured timeout is used for a server which doesn\'t answer', ($duration >= 0.4) && ($duration < 1.5));
	$duration = datadogDuration("http://$serverAddress/api/v2/logs", null);
	check('Datadog: timeout of 2 seconds by default', ($duration >= 1.8) && ($duration < 3.5));
	$duration = datadogDuration("http://$serverAddress/api/v2/logs", 'abc');
	check('Datadog: an invalid timeout gives the default timeout', ($duration >= 1.8) && ($duration < 3.5));
	fclose($server);
}

/* ********** RESULT ********** */
print(TµAnsi::bold($failed ? "$failed test(s) failed out of $count\n" : "All tests passed ($count)\n"));
exit($failed ? 1 : 0);

