#!/usr/bin/php
<?php

/**
 * Validation script for the Beanstalk data source:
 * - DSN parsing (optional port number);
 * - Pheanstalk 5 API (tube names, job identifiers, tube statistics);
 * - "falsy" payloads (0, "0", false, "") are decoded by get();
 * - set() with a null value removes the job;
 * - set() and mSet() don't escape the UTF-8 characters, and throw a Database exception if a value can't be JSON-encoded;
 * - mSet() sends falsy values with the given options; copyFrom() writes the reserved message in a file;
 * - mWrite() ignores null values (no job is removed) and rejects values which are not strings or numbers;
 * - read() returns null when no job is available (with a limited wait duration), and only reserves jobs of the
 *   configured tube;
 * - without wait duration, read() and get() wait until a job is available, beyond the duration of a single
 *   reservation request;
 * - bury() puts aside a reserved job, kick() puts buried jobs back in the queue;
 * - release() puts back a reserved job in the queue (with or without delay);
 * - stats() (Database exception if Beanstalkd returns a negative time left), peek() and peekBuried();
 * - Asynk creates tasks in the queue, buries the job of a failed task, or releases it with a delay if retries are enabled;
 * - Asynk task management (stats, list, show, retry, remove, purge), interruption signals (SIGINT, SIGTERM, SIGHUP)
 *   blocked while a job is created again (the previous mask is restored), copy of the job kept if the removal of the
 *   original job fails for an unknown reason;
 * - Asynk task execution (current task object, touch interval) and signals received during a wait (the command is
 *   not interrupted).
 *
 * The tests using the Pheanstalk library are executed only if it is available (Composer "vendor" directory of
 * the project, or autoloader given in the TEMMA_TEST_AUTOLOAD environment variable). They use a fake Beanstalkd
 * server created by the script (with the pcntl and posix extensions; it stops when the script ends), or a real server
 * if its DSN is given in the TEMMA_TEST_BEANSTALK environment variable (e.g. "beanstalk://localhost:11300/temma-test";
 * the tube must be empty).
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
\Temma\Base\Log::disable();
// PHP warnings and notices are converted to exceptions, so they make the tests fail
set_error_handler(function(int $errno, string $errstr, string $errfile, int $errline) {
	throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
});

/* ********** HELPERS ********** */
$count = 0;
$failed = 0;
/**
 * Executes a test and displays its result.
 * @param	string		$label	Description of the test.
 * @param	callable	$test	Function which returns true if the test is successful.
 *					If it throws an exception, the test fails and the exception is displayed.
 */
function check(string $label, callable $test) : void {
	global $count, $failed;
	$count++;
	$error = null;
	try {
		$ok = ($test() === true);
	} catch (\Throwable $t) {
		$ok = false;
		$error = get_class($t) . ': ' . $t->getMessage();
	}
	if (!$ok)
		$failed++;
	print(TµAnsi::faint(sprintf('%02d', $count)) . ' ' .
	      TµAnsi::color(($ok ? 'green' : 'red'), ($ok ? 'OK' : 'KO')) . ' ' .
	      "$label\n");
	if ($error)
		print('   ' . TµAnsi::faint($error) . "\n");
}
/**
 * Read the value of a private property.
 * @param	object	$object	The object.
 * @param	string	$name	Name of the property.
 * @return	mixed	The property's value.
 */
function property(object $object, string $name) : mixed {
	return ((new \ReflectionProperty($object, $name))->getValue($object));
}
/** Object whose method is called by an Asynk task: it reads the current task object and touches it. */
class BeanstalkTouchTask implements \Temma\Base\Loadable {
	/** Values read by the last execution: task identifier and touch interval. */
	static public array $read = [];
	/** Loader. */
	private \Temma\Base\Loader $_loader;

	/**
	 * Constructor.
	 * @param	\Temma\Base\Loader	$loader	Loader.
	 */
	public function __construct(\Temma\Base\Loader $loader) {
		$this->_loader = $loader;
	}
	/** Task method. */
	public function run() : void {
		$current = $this->_loader->__asynkCurrentTask;
		self::$read = [$current->getId(), property($current, '_touchInterval')];
		$current->touch();
	}
}
/**
 * Reserve a ready job of the tubes watched by a client of the fake Beanstalkd server.
 * @param	array	$jobs	List of jobs (modified if a job is reserved).
 * @param	array	$client	Client connection.
 * @return	?string	The "RESERVED" response, or null if no job is available.
 */
function reserveJob(array &$jobs, array $client) : ?string {
	foreach ($jobs as $id => &$job) {
		if ($job['ready'] && isset($client['watched'][$job['tube']])) {
			$job['ready'] = false;
			$job['reserves']++;
			$job['reservedBy'] = (int)$client['stream'];
			return ("RESERVED $id " . mb_strlen($job['data'], 'ascii') . "\r\n" . $job['data'] . "\r\n");
		}
	}
	return (null);
}
/**
 * Tell if a job of the fake Beanstalkd server is reserved by a given client.
 * @param	array	$jobs	List of jobs.
 * @param	string	$id	Job identifier.
 * @param	array	$client	Client connection.
 * @return	bool	True if the job exists and is reserved by the client.
 */
function reservedBy(array $jobs, string $id, array $client) : bool {
	return (isset($jobs[$id]) && (jobState($jobs[$id]) == 'reserved') && (($jobs[$id]['reservedBy'] ?? null) === (int)$client['stream']));
}
/**
 * Return the state of a job of the fake Beanstalkd server.
 * @param	array	$job	The job.
 * @return	string	"ready", "delayed", "buried" or "reserved".
 */
function jobState(array $job) : string {
	return ($job['ready'] ? 'ready' : ($job['delayedUntil'] ? 'delayed' : ($job['buried'] ? 'buried' : 'reserved')));
}
/**
 * Fake Beanstalkd server, handling the commands used by the data source.
 * Runs until the process is killed, or until its parent process ends.
 * The "reserve-with-timeout" command waits for a job, and the "release" command delays a job, with an accelerated time
 * (each second lasts 50 milliseconds). The "reserve" command (without timeout) is not supported.
 * @param	resource	$server		Server socket.
 * @param	int		$parentPid	PID of the parent process.
 */
function fakeServer($server, int $parentPid) : void {
	$jobs = [];
	$tubes = ['default' => true];
	$nextId = 1;
	$connections = [];
	while (true) {
		// quit if the parent process has ended
		if (posix_getppid() !== $parentPid)
			return;
		// delayed jobs whose delay is reached are ready
		foreach ($jobs as &$job) {
			if ($job['delayedUntil'] && (microtime(true) >= $job['delayedUntil'])) {
				$job['delayedUntil'] = null;
				$job['ready'] = true;
			}
		}
		unset($job);
		// answer the pending reservations (job available or timeout reached)
		foreach ($connections as &$client) {
			if (!isset($client['deadline']))
				continue;
			$response = reserveJob($jobs, $client);
			if (($response === null) && (microtime(true) < $client['deadline']))
				continue;
			unset($client['deadline']);
			fwrite($client['stream'], ($response ?? "TIMED_OUT\r\n"));
		}
		unset($client);
		// wait for a new connection or a command
		$read = array_column($connections, 'stream');
		$read[] = $server;
		$write = $except = null;
		if (!stream_select($read, $write, $except, 0, 20000))
			continue;
		foreach ($read as $stream) {
			if ($stream === $server) {
				$conn = stream_socket_accept($server);
				$connections[(int)$conn] = ['stream' => $conn, 'used' => 'default', 'watched' => ['default' => true]];
				continue;
			}
			$client = &$connections[(int)$stream];
			if (($line = fgets($stream)) === false) {
				// the jobs reserved by the client are put back in the queue
				foreach ($jobs as &$job) {
					if ((jobState($job) == 'reserved') && (($job['reservedBy'] ?? null) === (int)$stream))
						$job['ready'] = true;
				}
				unset($job);
				fclose($stream);
				unset($connections[(int)$stream]);
				continue;
			}
			$parts = explode(' ', rtrim($line, "\r\n"));
			$response = "UNKNOWN_COMMAND\r\n";
			switch ($parts[0]) {
				case 'use':
					$client['used'] = $parts[1];
					$tubes[$parts[1]] = true;
					$response = "USING {$parts[1]}\r\n";
					break;
				case 'watch':
					$client['watched'][$parts[1]] = true;
					$tubes[$parts[1]] = true;
					$response = 'WATCHING ' . count($client['watched']) . "\r\n";
					break;
				case 'ignore':
					if ((count($client['watched']) == 1) && isset($client['watched'][$parts[1]])) {
						$response = "NOT_IGNORED\r\n";
						break;
					}
					unset($client['watched'][$parts[1]]);
					$response = 'WATCHING ' . count($client['watched']) . "\r\n";
					break;
				case 'put':
					$data = mb_substr(stream_get_contents($stream, (int)$parts[4] + 2), 0, -2, 'ascii');
					$jobs[$nextId] = ['tube' => $client['used'], 'data' => $data, 'ready' => true, 'buried' => false, 'delayedUntil' => null,
					                  'reserves' => 0, 'releases' => 0, 'buries' => 0, 'kicks' => 0, 'priority' => (int)$parts[1],
					                  'delay' => (int)$parts[2], 'ttr' => (int)$parts[3]];
					if ((int)$parts[2] > 0) {
						$jobs[$nextId]['ready'] = false;
						$jobs[$nextId]['delayedUntil'] = microtime(true) + (int)$parts[2] * 0.05;
					}
					// (a delayed job whose data contain "send-signal:<number>" makes the server send this signal to the
					// test process, before the answer)
					if (((int)$parts[2] > 0) && preg_match('/send-signal:(\d+)/', $data, $matches))
						posix_kill($parentPid, (int)$matches[1]);
					// (the first removal of a job put without delay whose data contain "delete-error" fails)
					$jobs[$nextId]['deleteError'] = (((int)$parts[2] == 0) && str_contains($data, 'delete-error'));
					$response = "INSERTED $nextId\r\n";
					$nextId++;
					break;
				case 'reserve-with-timeout':
					if (!ctype_digit($parts[1] ?? '') || ((int)$parts[1] > 20)) {
						$response = "BAD_FORMAT\r\n";
						break;
					}
					$response = reserveJob($jobs, $client);
					if (($response === null) && ((int)$parts[1] > 0)) {
						// no job available: the response is sent when a job is available, or when the timeout is reached
						$client['deadline'] = microtime(true) + (int)$parts[1] * 0.05;
						unset($client);
						continue 2;
					}
					$response ??= "TIMED_OUT\r\n";
					break;
				case 'delete':
					// a job reserved by another client can't be deleted
					if (!isset($jobs[$parts[1]]) || ((jobState($jobs[$parts[1]]) == 'reserved') && !reservedBy($jobs, $parts[1], $client))) {
						$response = "NOT_FOUND\r\n";
						break;
					}
					if ($jobs[$parts[1]]['deleteError']) {
						$jobs[$parts[1]]['deleteError'] = false;
						$response = "INTERNAL_ERROR\r\n";
						break;
					}
					unset($jobs[$parts[1]]);
					$response = "DELETED\r\n";
					break;
				case 'touch':
					$response = reservedBy($jobs, $parts[1], $client) ? "TOUCHED\r\n" : "NOT_FOUND\r\n";
					break;
				case 'bury':
					// only a job reserved by the client can be buried
					if (!reservedBy($jobs, $parts[1], $client)) {
						$response = "NOT_FOUND\r\n";
						break;
					}
					$jobs[$parts[1]]['buried'] = true;
					$jobs[$parts[1]]['buries']++;
					$response = "BURIED\r\n";
					break;
				case 'kick':
					// buried jobs are kicked; if there is no buried job, delayed jobs are kicked
					$kicked = 0;
					$hasBuried = (bool)array_filter($jobs, fn($job) => (($job['tube'] == $client['used']) && (jobState($job) == 'buried')));
					foreach ($jobs as &$job) {
						if (($kicked < (int)$parts[1]) && ($job['tube'] == $client['used']) &&
						    (jobState($job) == ($hasBuried ? 'buried' : 'delayed'))) {
							$job['buried'] = false;
							$job['delayedUntil'] = null;
							$job['ready'] = true;
							$job['kicks']++;
							$kicked++;
						}
					}
					unset($job);
					$response = "KICKED $kicked\r\n";
					break;
				case 'kick-job':
					// buried and delayed jobs can be kicked
					if (!isset($jobs[$parts[1]]) || !in_array(jobState($jobs[$parts[1]]), ['buried', 'delayed'])) {
						$response = "NOT_FOUND\r\n";
						break;
					}
					$jobs[$parts[1]]['buried'] = false;
					$jobs[$parts[1]]['delayedUntil'] = null;
					$jobs[$parts[1]]['ready'] = true;
					$jobs[$parts[1]]['kicks']++;
					$response = "KICKED\r\n";
					break;
				case 'release':
					// only a job reserved by the client can be released
					if (!reservedBy($jobs, $parts[1], $client)) {
						$response = "NOT_FOUND\r\n";
						break;
					}
					$jobs[$parts[1]]['releases']++;
					$jobs[$parts[1]]['delay'] = (int)$parts[3];
					if ((int)$parts[3] > 0)
						$jobs[$parts[1]]['delayedUntil'] = microtime(true) + (int)$parts[3] * 0.05;
					else
						$jobs[$parts[1]]['ready'] = true;
					$response = "RELEASED\r\n";
					break;
				case 'stats-job':
					if (!isset($jobs[$parts[1]])) {
						$response = "NOT_FOUND\r\n";
						break;
					}
					$job = $jobs[$parts[1]];
					$timeLeft = $job['delayedUntil'] ? (int)ceil(max(0, $job['delayedUntil'] - microtime(true)) / 0.05) : 0;
					// (like Beanstalkd for a job whose reservation is expired but which was not put back in the queue)
					if ($job['data'] === 'negative time left')
						$timeLeft = -1;
					$stats = "---\nid: {$parts[1]}\ntube: {$job['tube']}\nstate: " . jobState($job) . "\npri: {$job['priority']}\nage: 0\n" .
					         'delay: ' . ($job['delay'] ?? 0) . "\nttr: {$job['ttr']}\ntime-left: $timeLeft\nfile: 0\nreserves: {$job['reserves']}\n" .
					         "timeouts: 0\nreleases: {$job['releases']}\nburies: {$job['buries']}\nkicks: {$job['kicks']}\n";
					$response = 'OK ' . mb_strlen($stats, 'ascii') . "\r\n$stats\r\n";
					break;
				case 'peek':
					$response = isset($jobs[$parts[1]]) ?
					            ("FOUND {$parts[1]} " . mb_strlen($jobs[$parts[1]]['data'], 'ascii') . "\r\n{$jobs[$parts[1]]['data']}\r\n") :
					            "NOT_FOUND\r\n";
					break;
				case 'peek-buried':
					$response = "NOT_FOUND\r\n";
					foreach ($jobs as $id => $job) {
						if ($job['tube'] == $client['used'] && jobState($job) == 'buried') {
							$response = "FOUND $id " . mb_strlen($job['data'], 'ascii') . "\r\n{$job['data']}\r\n";
							break;
						}
					}
					break;
				case 'stats-tube':
					if (!isset($tubes[$parts[1]])) {
						$response = "NOT_FOUND\r\n";
						break;
					}
					$states = array_count_values(array_map('jobState', array_filter($jobs, fn($job) => ($job['tube'] == $parts[1]))));
					$ready = $states['ready'] ?? 0;
					$reserved = $states['reserved'] ?? 0;
					$delayed = $states['delayed'] ?? 0;
					$buried = $states['buried'] ?? 0;
					$stats = "---\nname: {$parts[1]}\ncurrent-jobs-urgent: 0\ncurrent-jobs-ready: $ready\ncurrent-jobs-reserved: $reserved\n" .
					         "current-jobs-delayed: $delayed\ncurrent-jobs-buried: $buried\ntotal-jobs: 0\ncurrent-using: 0\ncurrent-waiting: 0\n" .
					         "current-watching: 0\npause: 0\ncmd-delete: 0\ncmd-pause-tube: 0\npause-time-left: 0\n";
					$response = 'OK ' . mb_strlen($stats, 'ascii') . "\r\n$stats\r\n";
					break;
			}
			unset($client);
			fwrite($stream, $response);
		}
	}
}

/* ********** TESTS WITHOUT SERVER ********** */
print(TµAnsi::bold("Beanstalk data source, DSN parsing\n"));
check('The port number is optional', function() {
	$bean = \Temma\Datasources\Beanstalk::factory('beanstalk://localhost/tube');
	$bean2 = \Temma\Datasources\Beanstalk::factory('beanstalk://localhost:1234/tube');
	return ((property($bean, '_port') === 11300) && (property($bean, '_tube') === 'tube') &&
	        (property($bean2, '_port') === 1234) && (property($bean2, '_host') === 'localhost'));
});
check('Invalid DSNs throw a Database exception', function() {
	foreach (['beanstalk://localhost', 'beanstalk://localhost:abc/tube', 'beanstalk://localhost/'] as $dsn) {
		try {
			\Temma\Datasources\Beanstalk::factory($dsn);
			return (false);
		} catch (\Temma\Exceptions\Database $e) {
		}
	}
	return (true);
});

check('A disabled data source sends and receives nothing, without connection', function() {
	$bean = \Temma\Datasources\Beanstalk::factory('beanstalk://127.0.0.1:1/tube')->disable();
	return ($bean->read('') === null && $bean->get('') === null && $bean->write('', 'x') === null &&
	        $bean->set('', 'x') === null && $bean->mWrite(['x']) === 0 && $bean->mSet(['x']) === 0 &&
	        $bean->count() === 0 && $bean->bury('1') === $bean && $bean->kick() === 0 && $bean->kick('1') === 0 &&
	        $bean->release('1', 10) === $bean && $bean->stats() === null && $bean->stats('1') === null &&
	        $bean->peek('1') === null && $bean->peekBuried() === null &&
	        $bean->copyFrom('', sys_get_temp_dir() . '/temma-beanstalk-test-' . getmypid()) === false &&
	        !file_exists(sys_get_temp_dir() . '/temma-beanstalk-test-' . getmypid()));
});

/* ********** TESTS WITH SERVER ********** */
$autoload = getenv('TEMMA_TEST_AUTOLOAD') ?: (__DIR__ . '/../vendor/autoload.php');
if (file_exists($autoload))
	require_once($autoload);
$dsn = getenv('TEMMA_TEST_BEANSTALK');
$fakePid = null;
if (!class_exists('\Pheanstalk\Pheanstalk')) {
	print("\n" . TµAnsi::color('yellow', 'Pheanstalk library not available, tests with a server skipped.') . "\n");
} else if (!$dsn && (!function_exists('pcntl_fork') || !function_exists('posix_getppid'))) {
	print("\n" . TµAnsi::color('yellow', 'The pcntl or posix extension is not loaded and TEMMA_TEST_BEANSTALK is not defined, tests with a server skipped.') . "\n");
} else {
	$fake = !$dsn;
	if ($fake) {
		// fake server, in a child process
		$server = stream_socket_server('tcp://127.0.0.1:0');
		$port = (int)explode(':', stream_socket_get_name($server, false))[1];
		$parentPid = getmypid();
		$fakePid = pcntl_fork();
		if (!$fakePid) {
			fakeServer($server, $parentPid);
			exit(0);
		}
		fclose($server);
		$dsn = "beanstalk://127.0.0.1:$port/temma-test";
	}
	print("\n" . TµAnsi::bold("Beanstalk data source ($dsn" . ($fake ? ', fake server' : '') . ")\n"));
	try {
		$bean = \Temma\Datasources\Beanstalk::factory($dsn);
		check('write() and read() send and receive a raw message', function() use ($bean) {
			$id = $bean->write('', 'raw message');
			$message = $bean->read('');
			$bean->remove($message['id']);
			return (is_string($id) && ($message === ['id' => $id, 'data' => 'raw message']));
		});
		check('set() and get() send and receive falsy values', function() use ($bean) {
			foreach ([0, '0', false, '', []] as $value) {
				$bean->set('', $value);
				$message = $bean->get('');
				$bean->remove($message['id']);
				if ($message['data'] !== $value)
					return (false);
			}
			return (true);
		});
		check('set() doesn\'t escape the UTF-8 characters (the size of the job is the size of the text)', function() use ($bean) {
			$bean->set('', ['text' => 'été 😀']);
			$message = $bean->read('');
			$bean->remove($message['id']);
			return ($message['data'] === '{"text":"été 😀"}');
		});
		check('read() and get() return null when no job is available', function() use ($bean) {
			return (($bean->read('', null, 0) === null) && ($bean->get('', null, 0) === null));
		});
		check('get() with a wait duration returns null when no job is available in time', function() use ($bean) {
			return ($bean->get('', null, 5) === null);
		});
		check('Without wait duration, get() waits until a job is available', function() use ($bean, $dsn) {
			// a child process sends a job after 2.5 seconds (more than a reservation request on the fake server)
			$pid = pcntl_fork();
			if (!$pid) {
				usleep(2500000);
				\Temma\Datasources\Beanstalk::factory($dsn)->set('', 'delayed job');
				exit(0);
			}
			// the test is interrupted if get() doesn't return
			pcntl_async_signals(true);
			pcntl_signal(SIGALRM, function() {
				throw new \Exception('get() never returned.');
			});
			pcntl_alarm(60);
			try {
				$start = microtime(true);
				$message = $bean->get('');
				$duration = microtime(true) - $start;
				$bean->remove($message['id']);
			} finally {
				pcntl_alarm(0);
				pcntl_waitpid($pid, $status);
			}
			return ($message['data'] === 'delayed job' && $duration >= 2);
		});
		check('read() limits the wait duration to 20 seconds', function() use ($bean) {
			$bean->set('', 'job');
			$message = $bean->get('', null, 60);
			$bean->remove($message['id']);
			return ($message['data'] === 'job');
		});
		check('count() returns the number of ready jobs', function() use ($bean) {
			$before = $bean->count();
			$bean->set('', 'job');
			$after = $bean->count();
			$message = $bean->get('');
			$bean->touch($message['id']);
			$bean->remove($message['id']);
			return ($after === ($before + 1));
		});
		check('set() with a null value removes the job, without sending a message', function() use ($bean) {
			$bean->set('', 'job');
			$message = $bean->get('');
			$before = $bean->count();
			$bean->set($message['id'], null);
			try {
				$bean->remove($message['id']);
			} catch (\Pheanstalk\Exception\JobNotFoundException $e) {
				return ($bean->count() === $before);
			}
			return (false);
		});
		check('mWrite() ignores null values, without removing the job with the same identifier', function() use ($bean) {
			$id = $bean->write('', 'first');
			$sent = $bean->mWrite([$id => null, 'x' => 'second', 'y' => 3]);
			$messages = [$bean->read(''), $bean->read(''), $bean->read('')];
			foreach ($messages as $message)
				$bean->remove($message['id']);
			return ($sent === 2 && (array_column($messages, 'data') === ['first', 'second', '3']) &&
			        $messages[0]['id'] === $id);
		});
		check('mSet() JSON-encodes the values and ignores null values', function() use ($bean) {
			$sent = $bean->mSet(['first', null, ['x' => 1]]);
			$messages = [$bean->get(''), $bean->get('')];
			foreach ($messages as $message)
				$bean->remove($message['id']);
			return ($sent === 2 && array_column($messages, 'data') === ['first', ['x' => 1]] &&
			        $bean->read('', null, 0) === null);
		});
		check('mSet() doesn\'t escape the UTF-8 characters either', function() use ($bean) {
			$bean->mSet([['text' => 'été 😀']]);
			$message = $bean->read('');
			$bean->remove($message['id']);
			return ($message['data'] === '{"text":"été 😀"}');
		});
		check('mWrite() rejects values which are not strings or numbers, without sending anything', function() use ($bean) {
			$before = $bean->count();
			try {
				$bean->mWrite(['first', ['array']]);
			} catch (\Temma\Exceptions\Database $e) {
				return ($bean->count() === $before);
			}
			return (false);
		});
		check('bury() puts aside a reserved job, kick() puts it back in the queue', function() use ($bean) {
			$id = $bean->write('', 'failed job');
			$message = $bean->read('');
			$buried = $bean->bury($message['id']);
			$afterBury = [$bean->count(), $bean->read('', null, 0)];
			$kicked = $bean->kick();
			$again = $bean->read('', null, 0);
			$bean->remove($again['id']);
			return ($buried === $bean && $afterBury === [0, null] && $kicked === 1 &&
			        $again === ['id' => $id, 'data' => 'failed job'] && $bean->kick() === 0);
		});
		check('kick() with an identifier kicks only this job (0 if it is not buried)', function() use ($bean) {
			$bean->mWrite(['first', 'second']);
			$first = $bean->read('');
			$second = $bean->read('');
			$bean->bury($first['id'])->bury($second['id']);
			$kicked = $bean->kick($second['id']);
			$message = $bean->read('', null, 0);
			$notBuried = $bean->kick($message['id']);
			$bean->remove($message['id']);
			$others = $bean->kick();
			$last = $bean->read('', null, 0);
			$bean->remove($last['id']);
			return ($kicked === 1 && $message['data'] === 'second' && $notBuried === 0 && $others === 1 &&
			        $last['data'] === 'first');
		});
		check('bury() throws an exception if the job is not reserved', function() use ($bean) {
			$id = $bean->write('', 'ready job');
			try {
				$bean->bury($id);
			} catch (\Pheanstalk\Exception\JobNotFoundException $e) {
				return (true);
			} finally {
				$bean->remove($id);
			}
			return (false);
		});
		check('Asynk buries the job of a failed task (and ignores a burial failure)', function() use ($bean) {
			$asynkDao = (new \ReflectionClass('\Temma\Asynk\AsynkDao'))->newInstanceWithoutConstructor();
			(new \ReflectionProperty($asynkDao, '_transport'))->setValue($asynkDao, $bean);
			(new \ReflectionProperty($asynkDao, '_transportClass'))->setValue($asynkDao, 'Temma\Datasources\Beanstalk');
			$bean->set('', ['target' => 'object', 'action' => 'method', 'data' => []]);
			$task = $asynkDao->getNextTask();
			$firstBury = $asynkDao->invalidateFetchedTask($task);
			// the job is not reserved anymore: burying it again fails (WARN log), the task is not invalidated
			$secondBury = $asynkDao->invalidateFetchedTask($task);
			$afterBury = $bean->read('', null, 0);
			$kicked = $bean->kick();
			$message = $bean->get('', null, 0);
			$bean->remove($message['id']);
			return ($firstBury === null && $secondBury === false && $afterBury === null && $kicked === 1 && $message['id'] === $task['id'] &&
			        $message['data']['target'] === 'object');
		});
		check('release() puts back a reserved job in the queue, immediately or after a delay', function() use ($bean) {
			$id = $bean->write('', 'released job');
			$message = $bean->read('');
			$released = $bean->release($message['id']);
			$again = $bean->read('', null, 0);
			$bean->release($again['id'], 2);
			$stats = $bean->stats($id);
			$notYet = $bean->read('', null, 0);
			$later = $bean->read('', null, 10);
			$finalStats = $bean->stats($id);
			$bean->remove($later['id']);
			return ($released === $bean && $again['id'] === $id && $stats['state'] === 'delayed' && $stats['releases'] === 2 &&
			        $notYet === null && $later['id'] === $id && $finalStats['state'] === 'reserved' && $finalStats['reserves'] === 3 &&
			        $bean->stats($id) === null);
		});
		check('release() throws an exception if the job is not reserved', function() use ($bean) {
			$id = $bean->write('', 'ready job');
			try {
				$bean->release($id);
			} catch (\Pheanstalk\Exception\JobNotFoundException $e) {
				return (true);
			} finally {
				$bean->remove($id);
			}
			return (false);
		});
		check('stats() returns the number of jobs in each state', function() use ($bean) {
			$before = $bean->stats();
			$bean->mWrite(['first', 'second', 'third']);
			$first = $bean->read('');
			$second = $bean->read('');
			$bean->bury($second['id']);
			$stats = $bean->stats();
			$third = $bean->read('');
			$bean->remove($first['id']);
			$bean->remove($second['id']);
			$bean->remove($third['id']);
			return ($before === ['ready' => 0, 'reserved' => 0, 'delayed' => 0, 'buried' => 0] &&
			        $stats === ['ready' => 1, 'reserved' => 1, 'delayed' => 0, 'buried' => 1]);
		});
		check('peek() reads a job without reserving it; peekBuried() reads the first buried job', function() use ($bean) {
			$id = $bean->write('', 'peeked job');
			$peeked = $bean->peek($id);
			$noBuried = $bean->peekBuried();
			$message = $bean->read('');
			$bean->bury($message['id']);
			$buried = $bean->peekBuried();
			$bean->remove($id);
			return ($peeked === ['id' => $id, 'data' => 'peeked job'] && $noBuried === null && $buried === $peeked &&
			        $bean->peek($id) === null);
		});
		/**
		 * Create an Asynk DAO using the Beanstalk data source.
		 * @param	\Temma\Datasources\Beanstalk	$bean		Data source.
		 * @param	?array				$retries	(optional) Delays between attempts.
		 * @param	array				$options	(optional) Other keys of the "x-asynk" configuration.
		 * @return	\Temma\Asynk\AsynkDao	The DAO.
		 */
		function beanstalkAsynkDao(\Temma\Datasources\Beanstalk $bean, ?array $retries=null, array $options=[]) : \Temma\Asynk\AsynkDao {
			$xtra = ['transport' => 'queue'] + (($retries === null) ? [] : ['retries' => $retries]) + $options;
			$config = new class($xtra) {
				/**
				 * Constructor.
				 * @param	array	$_xtra	Content of the "x-asynk" configuration.
				 */
				public function __construct(private array $_xtra) {
				}
				/**
				 * Return a value of the extended configuration.
				 * @param	string	$name		Name of the extended configuration (not used).
				 * @param	?string	$key		Key.
				 * @param	mixed	$default	Default value.
				 * @return	mixed	The value.
				 */
				public function xtra(string $name, ?string $key=null, mixed $default=null) : mixed {
					return ($this->_xtra[$key] ?? $default);
				}
			};
			return (new \Temma\Asynk\AsynkDao(new \Temma\Base\Loader(['config' => $config, 'dataSources' => ['queue' => $bean]])));
		}
		/**
		 * Return the time to run of a job (read with Pheanstalk).
		 * @param	\Temma\Datasources\Beanstalk	$bean	Data source.
		 * @param	string				$id	Job identifier.
		 * @return	int	The time to run.
		 */
		function jobTtr(\Temma\Datasources\Beanstalk $bean, string $id) : int {
			$bean->connect();
			return (property($bean, '_pheanstalk')->statsJob(new \Pheanstalk\Values\JobId($id))->timeToRelease);
		}
		check('Asynk creates a task in the queue (without storage)', function() use ($bean) {
			$asynkDao = beanstalkAsynkDao($bean);
			$asynkDao->createTask('object', 'method', [1, 'a']);
			$task = $asynkDao->getNextTask();
			$asynkDao->removeFetchedTask($task);
			return ($task['target'] === 'object' && $task['action'] === 'method' && $task['data'] === [1, 'a'] &&
			        $bean->read('', null, 0) === null);
		});
		check('Asynk releases the job of a failed task with a delay, then buries it after the last attempt', function() use ($bean) {
			$asynkDao = beanstalkAsynkDao($bean, [0, 2]);
			$bean->set('', ['target' => 'object', 'action' => 'method', 'data' => []]);
			$task = $asynkDao->getNextTask();
			$first = $asynkDao->invalidateFetchedTask($task, 'First failure');
			$task = $asynkDao->getNextTask();
			$second = $asynkDao->invalidateFetchedTask($task, 'Second failure');
			$delayed = $asynkDao->getStats();
			$task = $asynkDao->getNextTask();
			$third = $asynkDao->invalidateFetchedTask($task, 'Third failure');
			// no new attempt for PHP errors
			$bean->set('', ['target' => 'object', 'action' => 'bug', 'data' => []]);
			$noRetry = $asynkDao->invalidateFetchedTask($asynkDao->getNextTask(), 'Error', false);
			$stats = $asynkDao->getStats();
			$purged = $asynkDao->purgeFailedTasks();
			return ($first === 0 && $second === 2 && $delayed === ['waiting' => 0, 'delayed' => 1, 'processing' => 0, 'failed' => 0] &&
			        $third === null && $noRetry === null && $stats === ['waiting' => 0, 'delayed' => 0, 'processing' => 0, 'failed' => 2] &&
			        $purged === 2 && $asynkDao->getStats()['failed'] === 0);
		});
		check('Asynk task management: listTasks(), getTask(), retryTask() (job created again), removeTask()', function() use ($bean, $dsn) {
			// the management uses its own connection (like the AsynkManager command)
			$asynkDao = beanstalkAsynkDao(\Temma\Datasources\Beanstalk::factory($dsn));
			$bean->set('', ['creation' => '2026-01-01T00:00:00+00:00', 'target' => 'object', 'action' => 'method', 'data' => [1]]);
			$id = $bean->get('')['id'];
			$bean->bury($id);
			$list = $asynkDao->listTasks('failed');
			$defaultList = $asynkDao->listTasks();
			$task = $asynkDao->getTask($id);
			$waitingList = $asynkDao->listTasks('waiting');
			$retried = $asynkDao->retryTask($id);
			$notFailed = $asynkDao->retryTask($id);
			$oldTask = $asynkDao->getTask($id);
			// the job was created again: its counters are reset
			$message = $bean->get('', null, 0);
			$newTask = $asynkDao->getTask($message['id']);
			$notRemovable = $asynkDao->removeTask($message['id']);
			$bean->bury($message['id']);
			$removed = $asynkDao->removeTask($message['id']);
			return (count($list) === 1 && $list[0] === $task && $defaultList === $list && $task['id'] === $id && $task['state'] === 'failed' &&
			        $task['target'] === 'object' && $task['data'] === [1] &&
			        $task['dateCreation'] === date('Y-m-d H:i:s', strtotime('2026-01-01T00:00:00+00:00')) &&
			        $task['attempts'] === 1 && $waitingList === null && $retried && !$notFailed && $oldTask === null &&
			        $message['id'] !== $id && $message['data']['data'] === [1] && $newTask['state'] === 'processing' && $newTask['attempts'] === 1 &&
			        !$notRemovable && $removed && !$asynkDao->removeTask($message['id']) && $asynkDao->getTask($message['id']) === null);
		});
		check('write() and set() accept the priority, delay and time to run of the message', function() use ($bean) {
			$id = $bean->write('', 'job', ['priority' => 10, 'ttr' => 120]);
			$delayedId = $bean->set('', ['x' => 1], ['delay' => 100]);
			$stats = $bean->stats($id);
			$delayedStats = $bean->stats($delayedId);
			$bean->remove($id);
			$bean->remove($delayedId);
			return ($stats['state'] === 'ready' && $delayedStats['state'] === 'delayed' && $delayedStats['delay'] === 100 &&
			        $bean->stats('123456789012345678901') === null && $bean->peek('123456789012345678901') === null);
		});
		check('Asynk sends its tasks with a time to run of 15 minutes by default; invalid messages are buried without processing', function() use ($bean) {
			$asynkDao = beanstalkAsynkDao($bean);
			$asynkDao->createTask('object', 'method', []);
			$id = $bean->write('', 'not JSON');
			$bean->set('', ['no' => 'target']);
			$asynkDao->createTask('object', 'valid', []);
			$first = $asynkDao->getNextTask();
			$ttr = jobTtr($bean, $first['id']);
			$asynkDao->removeFetchedTask($first);
			$valid = $asynkDao->getNextTask();
			$asynkDao->removeFetchedTask($valid);
			$buried = $asynkDao->getStats()['failed'];
			$purged = $asynkDao->purgeFailedTasks();
			return ($ttr === 900 && $first['action'] === 'method' && $valid['action'] === 'valid' && $buried === 2 && $purged === 2 &&
			        $bean->read('', null, 0) === null);
		});
		check('Asynk: the copy of a job is removed if the original job was reserved by another process in the meantime', function() use ($bean, $dsn) {
			$asynkDao = beanstalkAsynkDao(\Temma\Datasources\Beanstalk::factory($dsn));
			$bean->set('', ['target' => 'object', 'action' => 'method', 'data' => []]);
			// the job is reserved by another connection
			$id = $bean->get('')['id'];
			$copy = (new \ReflectionMethod($asynkDao, '_recreateBeanstalkJob'))->invoke($asynkDao, (string)$id);
			$stats = $bean->stats();
			$bean->remove($id);
			// the interruption signals are not blocked anymore (if the pcntl extension is available)
			$mask = [];
			if (function_exists('pcntl_sigprocmask'))
				pcntl_sigprocmask(SIG_BLOCK, [], $mask);
			return (($copy === null) && (($stats['ready'] ?? 0) === 0) && (($stats['delayed'] ?? 0) === 0) && !$mask);
		});
		check('Asynk retryFailedTasks() recreates the buried jobs', function() use ($bean, $dsn) {
			$asynkDao = beanstalkAsynkDao(\Temma\Datasources\Beanstalk::factory($dsn));
			$bean->mWrite(['{"target":"a","action":"b","data":[1]}', '{"target":"a","action":"b","data":[2]}']);
			$first = $bean->read('');
			$second = $bean->read('');
			$bean->bury($first['id'])->bury($second['id']);
			$count = $asynkDao->retryFailedTasks();
			$messages = [$bean->get('', null, 0), $bean->get('', null, 0)];
			foreach ($messages as $message)
				$bean->remove($message['id']);
			return ($count === 2 && $asynkDao->getStats()['failed'] === 0 && array_column(array_column($messages, 'data'), 'data') === [[1], [2]] &&
			        $messages[0]['id'] > $second['id']);
		});
		check('Asynk retryTask() of a delayed job: the copy is created delayed, then kicked after the removal of the original job', function() use ($bean, $dsn) {
			$asynkDao = beanstalkAsynkDao(\Temma\Datasources\Beanstalk::factory($dsn), null, ['ttr' => 1800]);
			$bean->write('', '{"target":"a","action":"b","data":[]}');
			$message = $bean->read('');
			$bean->release($message['id'], 3600);
			$retried = $asynkDao->retryTask($message['id']);
			$copy = $bean->read('', null, 0);
			$ttr = $copy ? jobTtr($bean, $copy['id']) : null;
			if ($copy)
				$bean->remove($copy['id']);
			return (($retried === $copy['id']) && ($bean->stats($message['id']) === null) && ($copy['id'] > $message['id']) && ($ttr === 1800));
		});
		check('Asynk: getNextTask() waits 20 seconds at most for a task (the worker can stop), then returns null', function() use ($bean) {
			$asynkDao = beanstalkAsynkDao($bean);
			$start = microtime(true);
			$task = $asynkDao->getNextTask();
			// the fake server accelerates the time (20 seconds last 1 second)
			return (($task === null) && ((microtime(true) - $start) >= 0.8) && $asynkDao->waitsForTasks());
		});
		check('A signal received during a wait doesn\'t interrupt the Beanstalkd command (stream implementation)', function() use ($bean) {
			if (!function_exists('pcntl_async_signals'))
				return (true);
			$received = false;
			pcntl_async_signals(true);
			pcntl_signal(SIGUSR1, function() use (&$received) {
				$received = true;
			});
			$parentPid = getmypid();
			$pid = pcntl_fork();
			if ($pid === 0) {
				usleep(300000);
				posix_kill($parentPid, SIGUSR1);
				// the process ends without calling the shutdown functions of the script
				pcntl_exec('/bin/true');
			}
			try {
				// the fake server accelerates the time (20 seconds last 1 second)
				$message = $bean->get('', null, 20);
			} finally {
				pcntl_waitpid($pid, $status);
				pcntl_signal(SIGUSR1, SIG_DFL);
				pcntl_async_signals(false);
			}
			return ($received && ($message === null));
		});
		check('Asynk executes a task: current task object, touch interval of half the time to run (60 seconds at most)', function() use ($bean) {
			$intervals = [];
			foreach ([10 => 5, 900 => 60] as $ttr => $interval) {
				$asynkDao = beanstalkAsynkDao($bean, null, ['ttr' => $ttr]);
				$asynkDao->createTask('BeanstalkTouchTask', 'run', []);
				$task = $asynkDao->getNextTask();
				if (!$asynkDao->executeTask($task) || (BeanstalkTouchTask::$read !== [$task['id'], $interval]))
					return (false);
				$asynkDao->removeFetchedTask($task);
			}
			return ($bean->read('', null, 0) === null);
		});
		check('Asynk: the configured time to run is used; touchFetchedTask() extends the reservation of the job', function() use ($bean) {
			$asynkDao = beanstalkAsynkDao($bean, null, ['ttr' => 1200]);
			$asynkDao->createTask('object', 'method', []);
			$task = $asynkDao->getNextTask();
			$ttr = jobTtr($bean, $task['id']);
			$touched = $asynkDao->touchFetchedTask($task);
			$asynkDao->removeFetchedTask($task);
			// job which doesn't exist anymore
			$notFound = $asynkDao->touchFetchedTask($task);
			return (($ttr === 1200) && ($touched === true) && ($notFound === false));
		});
		check('isValidId() accepts the identifiers between 1 and 2^64-1; write() limits its options', function() use ($bean) {
			$valid = [\Temma\Datasources\Beanstalk::isValidId('1'), \Temma\Datasources\Beanstalk::isValidId('18446744073709551615'),
			          \Temma\Datasources\Beanstalk::isValidId('006')];
			$invalid = [\Temma\Datasources\Beanstalk::isValidId('0'), \Temma\Datasources\Beanstalk::isValidId('18446744073709551616'),
			            \Temma\Datasources\Beanstalk::isValidId('99999999999999999999'), \Temma\Datasources\Beanstalk::isValidId('12a'),
			            \Temma\Datasources\Beanstalk::isValidId(''), \Temma\Datasources\Beanstalk::isValidId('0018446744073709551615'),
			            \Temma\Datasources\Beanstalk::isValidId(str_repeat('0', 300) . '6')];
			$id = $bean->write('', 'x', ['priority' => 'low', 'delay' => -5, 'ttr' => 0]);
			$stats = $bean->stats($id);
			$ttr = jobTtr($bean, $id);
			$jobStats = property($bean, '_pheanstalk')->statsJob(new \Pheanstalk\Values\JobId($id));
			$bean->remove($id);
			// (a value which is not a number is replaced by the default value)
			if (($jobStats->priority !== 1024) || ($jobStats->delay !== 0))
				return (false);
			// values greater than the limit of Beanstalkd (floats included) are limited
			$bigId = $bean->write('', 'x', ['ttr' => 1e20, 'priority' => '99999999999999999999', 'delay' => '99999999999999999999']);
			$bigStats = property($bean, '_pheanstalk')->statsJob(new \Pheanstalk\Values\JobId($bigId));
			$bean->remove($bigId);
			if (($bigStats->timeToRelease !== 4294967295) || ($bigStats->priority !== 4294967295) || ($bigStats->delay !== 4294967295))
				return (false);
			return (($valid === [true, true, true]) && ($invalid === [false, false, false, false, false, false, false]) &&
			        ($stats['state'] === 'ready') && ($ttr === 1) && ($bean->stats('99999999999999999999') === null));
		});
		check('set() throws an exception if the data can\'t be JSON-encoded', function() use ($bean) {
			try {
				$bean->set('', ['text' => "\xff"]);
				return (false);
			} catch (\Temma\Exceptions\Database $e) {
				return (str_starts_with($e->getMessage(), 'Unable to JSON-encode the message: ') && str_contains($e->getMessage(), 'UTF-8') &&
				        ($e->getCode() === \Temma\Exceptions\Database::QUERY) && ($bean->peekBuried() === null));
			}
		});
		check("mSet() throws the same exception if a value can't be JSON-encoded, without sending anything", function() use ($bean) {
			$before = $bean->count();
			try {
				$bean->mSet(['first', ['text' => "\xff"]]);
				return (false);
			} catch (\Temma\Exceptions\Database $e) {
				return (str_starts_with($e->getMessage(), 'Unable to JSON-encode the message: ') && str_contains($e->getMessage(), 'UTF-8') &&
				        ($e->getCode() === \Temma\Exceptions\Database::QUERY) && ($bean->count() === $before));
			}
		});
		check('mSet() sends falsy values, with the given options', function() use ($bean) {
			$sent = $bean->mSet([0, '0', false, '', [], null], ['ttr' => 33]);
			$values = [];
			$ttrs = [];
			while (($message = $bean->get('', null, 0))) {
				$values[] = $message['data'];
				$ttrs[] = jobTtr($bean, $message['id']);
				$bean->remove($message['id']);
			}
			return (($sent === 5) && ($values === [0, '0', false, '', []]) && ($ttrs === [33, 33, 33, 33, 33]));
		});
		check('copyFrom() writes the reserved message in a file, JSON-encoded without escaping the UTF-8 characters', function() use ($bean) {
			$path = sys_get_temp_dir() . '/temma-beanstalk-test-' . getmypid();
			$id = $bean->write('', 'été 😀');
			try {
				$copied = $bean->copyFrom('', $path);
				$content = file_get_contents($path);
			} finally {
				@unlink($path);
				$bean->remove($id);
			}
			return ($copied && ($content === '{"id":"' . $id . '","data":"été 😀"}'));
		});
		// (the fake server sends the signal when the copy of the job is created; the signals blocked by the test before
		// the operation must stay blocked after it)
		if ($fake && function_exists('pcntl_sigprocmask')) {
			check('Asynk: an interruption signal (SIGINT, SIGTERM, SIGHUP) received while a job is recreated is delivered at the end of the operation', function() use ($bean, $dsn) {
				$asynkDao = beanstalkAsynkDao(\Temma\Datasources\Beanstalk::factory($dsn));
				$results = [];
				pcntl_async_signals(true);
				foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
					$bean->write('', '{"target":"a","action":"b","data":["send-signal:' . $signal . '"]}');
					$message = $bean->read('');
					$bean->bury($message['id']);
					// the state of the queue is read when the signal is delivered
					$states = null;
					pcntl_signal($signal, function() use (&$states, $bean, $message) {
						$states = [$bean->stats($message['id']), $bean->stats()];
					});
					// (SIGUSR1 and one of the other interruption signals are already blocked by the caller: they must stay
					// blocked after the operation)
					$callerBlocked = [SIGUSR1, (($signal == SIGHUP) ? SIGINT : SIGHUP)];
					$mask = [];
					pcntl_sigprocmask(SIG_BLOCK, $callerBlocked);
					try {
						$copyId = $asynkDao->retryTask($message['id']);
					} finally {
						pcntl_sigprocmask(SIG_BLOCK, [], $mask);
						pcntl_sigprocmask(SIG_UNBLOCK, $callerBlocked);
						pcntl_signal($signal, SIG_DFL);
					}
					sort($mask);
					sort($callerBlocked);
					$bean->remove($copyId);
					// the original job was removed, its copy was not delayed anymore, and the previous mask is restored
					$results[] = (is_array($states) && ($states[0] === null) && ($states[1]['ready'] === 1) && ($states[1]['delayed'] === 0) &&
					              ($mask === $callerBlocked));
				}
				return ($results === [true, true, true]);
			});
		}
		// (the fake server answers an error to the first removal of a job put without delay whose data contain
		// "delete-error")
		if ($fake) {
			check('Asynk: if the original job can\'t be removed for an unknown reason, its copy is kept (delayed) and the exception is thrown', function() use ($bean, $dsn) {
				$asynkDao = beanstalkAsynkDao(\Temma\Datasources\Beanstalk::factory($dsn));
				$bean->write('', '{"target":"a","action":"b","data":["delete-error"]}');
				$message = $bean->read('');
				$bean->bury($message['id']);
				$messages = [];
				\Temma\Base\Log::addCallback(function($traceId, $message, $priority) use (&$messages) {
					$messages[] = "$priority $message";
				});
				\Temma\Base\Log::enable();
				try {
					$asynkDao->retryTask($message['id']);
					$exception = null;
				} catch (\Exception $e) {
					$exception = $e;
				} finally {
					\Temma\Base\Log::disable();
				}
				$stats = $bean->stats();
				$mask = [];
				if (function_exists('pcntl_sigprocmask'))
					pcntl_sigprocmask(SIG_BLOCK, [], $mask);
				// cleaning: the original job and its copy (next identifier of the fake server) are removed
				$bean->remove($message['id']);
				$bean->remove((string)((int)$message['id'] + 1));
				return (($exception instanceof \Pheanstalk\Exception\ServerInternalErrorException) && ($stats['buried'] === 1) &&
				        ($stats['delayed'] === 1) && !$mask && (count(preg_grep('/^WARN .*its copy .* is kept/', $messages)) === 1));
			});
		}
		check('Asynk: an expired reservation doesn\'t throw an exception at the removal; invalid jobs are normalized', function() use ($bean) {
			$asynkDao = beanstalkAsynkDao($bean);
			// job removed or reserved by another worker (WARN message, captured by a callback; the logs are disabled
			// again afterwards)
			$messages = [];
			\Temma\Base\Log::addCallback(function($traceId, $message, $priority) use (&$messages) {
				$messages[] = "$priority $message";
			});
			$asynkDao->removeFetchedTask(['id' => '987654321']);
			\Temma\Base\Log::disable();
			$removalWarn = (count($messages) === 1) && str_starts_with($messages[0], 'WARN ') &&
			               str_ends_with($messages[0], "Job '987654321' not found: not reserved by this worker anymore (expired reservation or lost connection), it may have been processed twice.");
			// buried job whose target is not a string
			$id = $bean->write('', '{"target":["x"],"action":"method","data":[]}');
			$job = $bean->get('', null, 0);
			$bean->bury($job['id']);
			$task = $asynkDao->getTask($id);
			$bean->remove($id);
			return ($removalWarn && ($job['id'] === $id) && ($task['target'] === null) && ($task['action'] === 'method') &&
			        ($task['state'] === 'failed'));
		});
		check('Asynk: a job not reserved anymore at the invalidation is logged as such, the task is not invalidated', function() use ($bean) {
			$asynkDao = beanstalkAsynkDao($bean, [5]);
			// (the WARN messages are captured by a callback, the logs are disabled again afterwards)
			$messages = [];
			\Temma\Base\Log::addCallback(function($traceId, $message, $priority) use (&$messages) {
				$messages[] = "$priority $message";
			});
			// job removed or reserved by another worker: new attempt, then put aside
			$results = [$asynkDao->invalidateFetchedTask(['id' => '987654321'], 'error'),
			            $asynkDao->invalidateFetchedTask(['id' => '987654321'], 'error', false)];
			\Temma\Base\Log::disable();
			$expected = "Unable to bury or release the job '987654321': not reserved by this worker anymore (expired reservation or lost connection), it will be delivered again.";
			return (($results === [false, false]) && (count($messages) === 2) && str_starts_with($messages[0], 'WARN ') &&
			        str_ends_with($messages[0], $expected) && str_ends_with($messages[1], $expected));
		});
		check('Asynk ignores the jobs of other tubes and the non-numeric identifiers', function() use ($bean, $dsn) {
			$asynkDao = beanstalkAsynkDao($bean);
			$other = \Temma\Datasources\Beanstalk::factory(preg_replace('/^(beanstalk:\/\/[^\/]+\/).*$/', '${1}temma-other', $dsn));
			$id = $other->write('', '{"target":"object","action":"method","data":[]}');
			$results = [$asynkDao->getTask($id), $asynkDao->retryTask($id), $asynkDao->removeTask($id),
			            $asynkDao->getTask('abc'), $asynkDao->retryTask('abc'), $asynkDao->removeTask('abc'),
			            $bean->stats('abc'), $bean->peek('abc'), $bean->kick('abc')];
			$stillThere = $other->peek($id);
			$otherTube = $bean->stats($id)['tube'];
			$other->remove($id);
			return ($results === [null, null, false, null, null, false, null, null, 0] && $stillThere['id'] === $id &&
			        $otherTube === 'temma-other' && $bean->getTube() === preg_replace('/^beanstalk:\/\/[^\/]+\//', '', $dsn));
		});
		check('Asynk buries without processing the jobs reserved too many times (interrupted processings)', function() use ($bean, $dsn) {
			$asynkDao = beanstalkAsynkDao($bean, [0]);
			$bean->set('', ['target' => 'object', 'action' => 'crash', 'data' => []]);
			// two processings interrupted by a crash (the connection is closed without releasing the job)
			for ($i = 0; $i < 2; $i++) {
				$crashed = \Temma\Datasources\Beanstalk::factory($dsn);
				$crashed->get('');
				$crashed->disconnect();
				unset($crashed);
			}
			// the third reservation exceeds the number of attempts (1 + 1 retry): the job is buried
			$bean->set('', ['target' => 'object', 'action' => 'next', 'data' => []]);
			$task = $asynkDao->getNextTask();
			$asynkDao->removeFetchedTask($task);
			$stats = $bean->stats();
			$buried = $bean->peekBuried();
			$bean->remove($buried['id']);
			return ($task['action'] === 'next' && $task['attempts'] === 1 && $stats['buried'] === 1 &&
			        json_decode($buried['data'], true)['action'] === 'crash');
		});
		check('The datasource can be used after a disconnection', function() use ($bean) {
			$bean->disconnect();
			$bean->set('', 'after');
			$message = $bean->get('');
			$bean->remove($message['id']);
			return ($message['data'] === 'after');
		});
		if ($fake) {
			check("stats() throws a Database exception when Beanstalkd returns a negative time left (expired reservation)", function() use ($bean) {
				$id = $bean->write('', 'negative time left');
				try {
					$bean->stats($id);
					$result = false;
				} catch (\Temma\Exceptions\Database $e) {
					$result = ($e->getPrevious() instanceof \TypeError);
				}
				$bean->remove($id);
				return ($result);
			});
			check("count() returns 0 for a tube which doesn't exist", function() use ($port) {
				return (\Temma\Datasources\Beanstalk::factory("beanstalk://127.0.0.1:$port/temma-unknown")->count() === 0);
			});
			check('read() only reserves jobs of the configured tube', function() use ($bean, $port) {
				$default = \Temma\Datasources\Beanstalk::factory("beanstalk://127.0.0.1:$port/default");
				$default->set('', 'default job');
				$bean->set('', 'test job');
				$message = $bean->get('');
				$bean->remove($message['id']);
				$defaultMessage = $default->get('');
				$default->remove($defaultMessage['id']);
				return ($message['data'] === 'test job' && $defaultMessage['data'] === 'default job');
			});
		}
	} finally {
		if ($fakePid) {
			posix_kill($fakePid, SIGTERM);
			pcntl_waitpid($fakePid, $status);
		}
	}
}

// summary
print("\n");
if ($failed) {
	print(TµAnsi::color('red', "$failed test(s) failed out of $count.") . "\n");
	exit(1);
}
print(TµAnsi::color('green', "All tests passed ($count).") . "\n");

