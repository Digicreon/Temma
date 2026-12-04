#!/usr/bin/php
<?php

/**
 * Validation script for Asynk:
 * - parsing of the "retries" configuration, invalid configurations;
 * - current task object: interval of touch(), getId() and getAttempts(), touch() failure without exception, invalid
 *   "ttr" values;
 * - SQL storage (tested with an SQLite database in memory, and with a MySQL database if its DSN is given in the
 *   TEMMA_TEST_MYSQL environment variable, e.g. "mysql://user:password@localhost/test_db"; the Task table of this
 *   database is dropped, then created again and dropped at the end): task processing, new attempts after a failure (not for PHP errors), failed tasks, management
 *   of the tasks (stats, list, show, retry, remove, purge, recover), tasks recovered and reserved by another worker,
 *   renamed fields, table without the retry fields, reservation by xinetd (getTaskFromId(), isTaskReady(),
 *   reserveTask()), dates (UTC, time zone of the database different from the one of PHP), order of the reservations,
 *   reservations by several processes (the search goes on while waiting tasks are found), removal of a task being
 *   processed refused, deadlocks retried except inside a transaction, warning when a task recovered by another process
 *   is not removed, target fetched from the loader, transaction left open by a task (rolled back), buffered requests
 *   (those waiting before a task executed first, a failure thrown to the caller; those left by a task executed at its
 *   end, removed if it fails; executed by touch()), task executing another task, several worker processes (MySQL);
 * - Redis storage (tested with a temporary Redis server, if the redis-server program and the phpredis extension are
 *   available): list, sorted set and hash methods of the data source, same tests, tasks processed only once even if
 *   their identifier is several times in the queue, repair of the lists by recoverTasks(), delayed tasks fetched too
 *   early, batches of delayed tasks, identifiers independent of the locale, iteration of a hash by batches,
 *   non-encodable data, tasks recovered and reserved by another worker, reservations used as locks by the management
 *   methods, recoverTasks() by batches (invalid and recent tasks), invalid delayed identifiers, listing by batches,
 *   PHP error during an invalidation, reconnection after a server restart, several worker processes, linear cost of
 *   purgeFailedTasks() and retryFailedTasks() (20,000 tasks);
 * - Redis storage with an xinetd transport (fake xinetd server): notification, processing by xinetd or by the crontab,
 *   delayed tasks ignored by xinetd, unreachable xinetd;
 * - error messages with invalid UTF-8 characters (cleaned and truncated), non-encodable parameters, crash recovery
 *   counted as an attempt, dates of next attempt stored in UTC (MySQL), failure of the invalidation;
 * - xinetd script (Redis and SQL storages, reading duration limited to 5 seconds, nothing sent to the client, nothing
 *   read from the client after the identifier, failed task planned again with a "php://stderr" log file and a closed
 *   connection), Asynk worker (log file, stop after a SIGTERM signal, also during a task, invalid "loopDelay") and
 *   AsynkManager command (without terminal control sequences in its output, invalid values, options without value),
 *   log configuration of the command line (log file never created, symbolic link ignored, "php://" streams, invalid
 *   log manager), executed with bin/comma.
 * Beanstalkd and SQS transports are tested by test_datasource_beanstalk.php and test_datasource_sqs.php.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
\Temma\Base\Log::disable();
// dates are compared with the dates of SQLite (UTC)
date_default_timezone_set('UTC');
// PHP warnings and notices are converted to exceptions, so they make the tests fail
set_error_handler(function(int $errno, string $errstr, string $errfile, int $errline) {
	// errors silenced with the @ operator are ignored
	if (!(error_reporting() & $errno))
		return (false);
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
		$error = get_class($t) . ': ' . $t->getMessage() . ' (' . basename($t->getFile()) . ':' . $t->getLine() . ')';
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
 * Create an AsynkDao object.
 * @param	array	$xtra		Content of the "x-asynk" configuration.
 * @param	array	$dataSources	Data sources.
 * @return	\Temma\Asynk\AsynkDao	The object.
 */
function asynkDao(array $xtra, array $dataSources) : \Temma\Asynk\AsynkDao {
	$config = new class($xtra) {
		public function __construct(private array $_xtra) {
		}
		public function xtra(string $name, ?string $key=null, mixed $default=null) : mixed {
			return ($this->_xtra[$key] ?? $default);
		}
	};
	$loader = new \Temma\Base\Loader([
		'config'      => $config,
		'dataSources' => $dataSources,
	]);
	return (new \Temma\Asynk\AsynkDao($loader));
}
/**
 * Call a private method.
 * @param	string|object	$object	Class name or object.
 * @param	string		$method	Method name.
 * @param	array		$params	Parameters.
 * @return	mixed	The returned value.
 */
function callPrivate(string|object $object, string $method, array $params=[]) : mixed {
	$reflection = new \ReflectionMethod($object, $method);
	return ($reflection->invokeArgs(is_object($object) ? $object : null, $params));
}

/** Log messages captured by captureLogs() (null when the logs are not captured). */
$capturedLogs = null;
\Temma\Base\Log::addCallback(function($traceId, $message) {
	global $capturedLogs;
	if (is_array($capturedLogs))
		$capturedLogs[] = $message;
});
\Temma\Base\Log::disable();
/**
 * Execute a function and return the log messages written during its execution.
 * @param	callable	$function	The function.
 * @return	string	The log messages, one per line.
 */
function captureLogs(callable $function) : string {
	global $capturedLogs;
	$capturedLogs = [];
	\Temma\Base\Log::enable();
	try {
		$function();
	} finally {
		\Temma\Base\Log::disable();
	}
	$logs = implode("\n", $capturedLogs);
	$capturedLogs = null;
	return ($logs);
}
/**
 * Process the waiting tasks with several worker processes (pcntl_fork), each one with its own connections.
 * The processes end with exec(), so the shutdown functions of the script (which stop the test servers) are not called.
 * @param	callable	$createDao	Function which returns a new Asynk DAO (with new connections), called in each process.
 * @param	int		$workers	Number of processes.
 * @return	bool	True if all the processes ended successfully.
 */
function runWorkers(callable $createDao, int $workers) : bool {
	$pids = [];
	for ($i = 0; $i < $workers; $i++) {
		$pid = pcntl_fork();
		if ($pid === -1)
			return (false);
		if ($pid === 0) {
			$success = true;
			try {
				$asynk = $createDao();
				while (($task = $asynk->getNextTask())) {
					if ($asynk->executeTask($task))
						$asynk->removeFetchedTask($task);
				}
			} catch (\Throwable $workerError) {
				$success = false;
			}
			pcntl_exec($success ? '/bin/true' : '/bin/false');
		}
		$pids[] = $pid;
	}
	$success = true;
	foreach ($pids as $pid) {
		pcntl_waitpid($pid, $status);
		$success = ($success && pcntl_wifexited($status) && (pcntl_wexitstatus($status) === 0));
	}
	return ($success);
}

/** Object whose methods are called by the tasks. */
class AsynkTestTask implements \Temma\Base\Loadable {
	/** List of calls. */
	static public array $calls = [];
	/** Database used by transaction(). */
	static public ?\Temma\Datasources\Sql $db = null;
	/** Asynk DAO used by nested(). */
	static public ?\Temma\Asynk\AsynkDao $asynkDao = null;
	/** File written by record(). */
	static public ?string $recordFile = null;
	/** Loader. */
	private \Temma\Base\Loader $_loader;

	/**
	 * Constructor.
	 * @param	\Temma\Base\Loader	$loader	Loader.
	 */
	public function __construct(\Temma\Base\Loader $loader) {
		$this->_loader = $loader;
	}
	/**
	 * Task which starts a transaction.
	 * @param	string	$mode	"open" to leave the transaction open, "exception" to throw an exception, "error" to
	 *				raise a PHP error, "commit" to commit the transaction.
	 * @throws	\Exception	If the task must fail.
	 * @throws	\Error		If the task must raise a PHP error.
	 */
	public function transaction(string $mode) : void {
		self::$db->startTransaction();
		self::$db->exec('UPDATE Task SET target = target WHERE id = 0');
		if ($mode == 'exception')
			throw new \Exception('Failure inside a transaction');
		if ($mode == 'error')
			throw new \Error('PHP error inside a transaction');
		if ($mode == 'commit')
			self::$db->commit();
	}
	/**
	 * Task which leaves buffered requests on the connection of the storage (table Mail, whose value 1 already exists).
	 * @param	string	$mode	'success' (valid request), 'duplicate' (failing request, followed by a valid one),
	 *				'exception' (valid request, then exception), 'touch' (failing request, then touch()).
	 * @throws	\Exception	In 'exception' mode.
	 * @throws	\PDOException	In 'touch' mode (failure of the buffered request, thrown by touch()).
	 */
	public function buffered(string $mode) : void {
		if ($mode == 'success') {
			self::$db->exec('INSERT INTO Mail (v) VALUES (2)', true);
			return;
		}
		if ($mode == 'exception') {
			self::$db->exec('INSERT INTO Mail (v) VALUES (3)', true);
			throw new \Exception('Failure after a buffered request');
		}
		self::$db->exec('INSERT INTO Mail (v) VALUES (1)', true);
		self::$db->exec('INSERT INTO Mail (v) VALUES (4)', true);
		if ($mode == 'touch') {
			try {
				$this->_loader->__asynkCurrentTask->touch();
			} catch (\PDOException $e) {
				self::$calls[] = 'touch exception';
				throw $e;
			}
		}
	}
	/**
	 * Task which executes another task, and stores the identifiers of its current task before and after.
	 */
	public function nested() : void {
		$outerId = $this->_loader->__asynkCurrentTask?->getId();
		self::$asynkDao->createTask('AsynkTestTask', 'ok', ['inner']);
		$inner = self::$asynkDao->getNextTask();
		self::$asynkDao->executeTask($inner);
		self::$asynkDao->removeFetchedTask($inner);
		self::$calls[] = [$outerId, $this->_loader->__asynkCurrentTask?->getId()];
	}
	/**
	 * Task which writes a number in a file (used by several processes).
	 * @param	int	$number	The number.
	 */
	public function record(int $number) : void {
		file_put_contents(self::$recordFile, "$number\n", FILE_APPEND | LOCK_EX);
	}
	/**
	 * Task which reads the current task from the loader, and touches it twice (the second call is ignored).
	 */
	public function touching() : void {
		$current = $this->_loader->__asynkCurrentTask;
		self::$calls[] = [get_class($current), $current->getId(), $current->getAttempts()];
		$current->touch();
		$current->touch();
	}
	/**
	 * Successful task.
	 * @param	mixed	...$params	Parameters.
	 */
	public function ok(mixed ...$params) : void {
		self::$calls[] = $params;
	}
	/**
	 * Task throwing an exception.
	 * @throws	\Exception	Always.
	 */
	public function fail() : void {
		throw new \Exception('Temporary failure');
	}
	/** Task with a PHP error. */
	public function bug() : void {
		$value = null;
		$value->method();
	}
}

/**
 * SQL data source which simulates other workers: the tasks found by the searches of the reservation are reserved by
 * "another process" before the current one can reserve them.
 */
class InterferingSql extends \Temma\Datasources\Sql {
	/** Number of searches whose tasks must be reserved by "another process". */
	public int $interferences = 0;

	/**
	 * Constructor.
	 * @param	\Temma\Datasources\Sql	$db	Data source whose connection is used.
	 */
	public function __construct(\Temma\Datasources\Sql $db) {
		foreach (get_object_vars($db) as $name => $value)
			$this->$name = $value;
	}
	/**
	 * Execute a query and return all the rows; the candidates of a reservation are reserved by "another process".
	 * @param	string	$sql		SQL query.
	 * @param	?string	$keyField	(optional) Key field.
	 * @param	?string	$valueField	(optional) Value field.
	 * @param	?array	$parameters	(optional) Parameters.
	 * @return	array	The rows.
	 */
	public function queryAll(string $sql, ?string $keyField=null, ?string $valueField=null, ?array $parameters=null) : array {
		$result = parent::queryAll($sql, $keyField, $valueField, $parameters);
		if (($this->interferences > 0) && $result && preg_match('/AS id\s+FROM/', $sql)) {
			$this->interferences--;
			parent::exec("UPDATE Task SET status = 'processing', token = 'other' WHERE id IN (" . implode(', ', array_map('intval', $result)) . ')');
		}
		return ($result);
	}
}

/* ********** RETRIES CONFIGURATION ********** */
print(TµAnsi::bold("Retries configuration\n"));
check('Delays are given in seconds or with a unit; true gives the default delays', function() {
	return (callPrivate('\Temma\Asynk\AsynkDao', '_parseRetries', [null]) === null &&
	        callPrivate('\Temma\Asynk\AsynkDao', '_parseRetries', [false]) === null &&
	        callPrivate('\Temma\Asynk\AsynkDao', '_parseRetries', [[]]) === [] &&
	        callPrivate('\Temma\Asynk\AsynkDao', '_parseRetries', [[30, '45', '10s', '2m', '4H', '1d']]) === [30, 45, 10, 120, 14400, 86400] &&
	        callPrivate('\Temma\Asynk\AsynkDao', '_parseRetries', [true]) === [60, 120, 900, 3600, 14400, 43200, 86400, 172800]);
});
check('The number of delays is limited (MAX_RETRIES)', function() {
	if (count(callPrivate('\Temma\Asynk\AsynkDao', '_parseRetries', [array_fill(0, \Temma\Asynk\AsynkDao::MAX_RETRIES, 1)])) !== \Temma\Asynk\AsynkDao::MAX_RETRIES)
		return (false);
	try {
		callPrivate('\Temma\Asynk\AsynkDao', '_parseRetries', [array_fill(0, \Temma\Asynk\AsynkDao::MAX_RETRIES + 1, 1)]);
	} catch (\Temma\Exceptions\Framework $e) {
		return (true);
	}
	return (false);
});
check('Invalid or too long delays throw a Framework exception', function() {
	foreach ([3, 'yes', ['1w'], [-5], [1.5], ['m'], ['99999999999d'], ['999999999999999d'], [4294967296], ['50000d']] as $retries) {
		try {
			callPrivate('\Temma\Asynk\AsynkDao', '_parseRetries', [$retries]);
			return (false);
		} catch (\Temma\Exceptions\Framework $e) {
		}
	}
	return (true);
});

print("\n" . TµAnsi::bold("Current task object\n"));
/**
 * Create an Asynk DAO which counts the calls to touchFetchedTask().
 * @param	bool	$fail	(optional) True to throw an exception.
 * @return	\Temma\Asynk\AsynkDao	The object.
 */
function countingDao(bool $fail=false) : \Temma\Asynk\AsynkDao {
	$dao = new class(new \Temma\Base\Loader()) extends \Temma\Asynk\AsynkDao {
		public int $touched = 0;
		public bool $fail = false;
		public bool $refused = false;
		public function __construct(\Temma\Base\Loader $loader) {
		}
		public function touchFetchedTask(array $task) : bool {
			$this->touched++;
			if ($this->fail)
				throw new \Exception('Storage error');
			return (!$this->refused);
		}
	};
	$dao->fail = $fail;
	return ($dao);
}
check('touch() sends the information at most once per interval; getId() and getAttempts()', function() {
	$dao = countingDao();
	$task = new \Temma\Asynk\Task($dao, ['id' => 12, 'attempts' => 3], 60);
	$task->touch();
	$task->touch();
	$task->touch();
	$first = $dao->touched;
	// the interval is elapsed
	(new \ReflectionProperty($task, '_lastTouch'))->setValue($task, hrtime(true) - (61 * 1000000000));
	$task->touch();
	$noAttempts = new \Temma\Asynk\Task($dao, ['id' => 'abc']);
	return (($first === 1) && ($dao->touched === 2) && ($task->getId() === 12) && ($task->getAttempts() === 3) &&
	        ($noAttempts->getAttempts() === 1));
});
check('touch() doesn\'t throw an exception if the information can\'t be sent (WARN log)', function() {
	$dao = countingDao(true);
	$errorLogs = captureLogs(fn() => (new \Temma\Asynk\Task($dao, ['id' => 12]))->touch());
	$refusedDao = countingDao();
	$refusedDao->refused = true;
	$refusedLogs = captureLogs(fn() => (new \Temma\Asynk\Task($refusedDao, ['id' => 13]))->touch());
	return (($dao->touched === 1) && str_contains($errorLogs, "Unable to touch the task '12': Storage error") &&
	        ($refusedDao->touched === 1) && str_contains($refusedLogs, "Unable to touch the task '13' (not reserved by this worker anymore"));
});
check('Invalid "ttr" configurations throw a Framework exception', function() {
	foreach ([0, -5, 'abc', 4294967296, 1.5] as $ttr) {
		try {
			asynkDao(['storage' => 'db', 'ttr' => $ttr], ['db' => \Temma\Datasources\Sql::factory('sqlite::memory:')]);
			return (false);
		} catch (\Temma\Exceptions\Framework $e) {
		}
	}
	return (true);
});

/* ********** SQL STORAGE ********** */
/**
 * Create the database used by the tests, with an empty Task table.
 * @param	string	$backend	"sqlite" (SQLite database in memory) or a MySQL DSN.
 * @param	bool	$retryFields	(optional) True to add the fields used by the retries.
 * @return	\Temma\Datasources\Sql	The database.
 */
function sqlDatabase(string $backend, bool $retryFields=true) : \Temma\Datasources\Sql {
	if ($backend == 'sqlite') {
		$db = \Temma\Datasources\Sql::factory('sqlite::memory:');
		$db->exec('CREATE TABLE Task (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				dateCreation TEXT,
				dateUpdate TEXT,
				status TEXT NOT NULL DEFAULT \'waiting\',
				token TEXT,
				target TEXT NOT NULL,
				action TEXT NOT NULL,
				data TEXT' .
				($retryFields ? ', attempts INTEGER NOT NULL DEFAULT 0, dateNextAttempt TEXT, error TEXT' : '') . '
			)');
		return ($db);
	}
	// MySQL: table of the documentation; the time zone of the session is different from the time zone of PHP (UTC), to
	// check the conversions of dates
	$db = \Temma\Datasources\Sql::factory($backend);
	$db->exec("SET time_zone = '+05:00'");
	$db->exec('DROP TABLE IF EXISTS Task');
	// the table is dropped at the end of the tests (even if they stop with an error)
	static $dropRegistered = false;
	if (!$dropRegistered) {
		$dropRegistered = true;
		register_shutdown_function(function() use ($backend) {
			\Temma\Datasources\Sql::factory($backend)->exec('DROP TABLE IF EXISTS Task');
		});
	}
	$db->exec("CREATE TABLE Task (
			id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
			dateCreation    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			dateUpdate      DATETIME ON UPDATE CURRENT_TIMESTAMP,
			status          ENUM('waiting', 'reserved', 'processing', 'error') NOT NULL DEFAULT 'waiting',
			token           CHAR(16) CHARACTER SET ascii COLLATE ascii_general_ci,
			target          TINYTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
			action          TINYTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL,
			data            MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci," .
			($retryFields ? "
			attempts        TINYINT UNSIGNED NOT NULL DEFAULT 0,
			dateNextAttempt DATETIME,
			error           TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci," : '') . "
			PRIMARY KEY (id),
			INDEX status (status" . ($retryFields ? ', dateNextAttempt' : '') . "),
			INDEX token (token)
		)");
	return ($db);
}
/**
 * Return an SQL expression giving a date in the past (in the time zone used by the database for its own dates).
 * @param	string	$backend	"sqlite" or a MySQL DSN.
 * @param	int	$seconds	Number of seconds before now.
 * @return	string	The SQL expression.
 */
function sqlPast(string $backend, int $seconds) : string {
	if ($backend == 'sqlite')
		return ("'" . gmdate('Y-m-d H:i:s', time() - $seconds) . "'");
	return ("NOW() - INTERVAL $seconds SECOND");
}
$sqlBackends = extension_loaded('pdo_sqlite') ? ['sqlite'] : [];
if (getenv('TEMMA_TEST_MYSQL'))
	$sqlBackends[] = getenv('TEMMA_TEST_MYSQL');
if (!$sqlBackends)
	print(TµAnsi::color('yellow', 'The pdo_sqlite extension is not loaded and TEMMA_TEST_MYSQL is not defined, SQL storage tests skipped.') . "\n");
foreach ($sqlBackends as $backend) {
	print("\n" . TµAnsi::bold('SQL storage (' . (($backend == 'sqlite') ? 'SQLite' : 'MySQL') . ")\n"));
	$db = sqlDatabase($backend);
	$asynk = asynkDao(['storage' => 'db', 'retries' => ['1m', '2m']], ['db' => $db]);
	check('A created task is waiting, then processing when it is fetched', function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		$asynk->createTask('AsynkTestTask', 'ok', [1, 'a']);
		if ($asynk->getStats() !== ['waiting' => 1, 'delayed' => 0, 'processing' => 0, 'failed' => 0])
			return (false);
		$task = $asynk->getNextTask();
		return (($task['target'] === 'AsynkTestTask') && ($task['action'] === 'ok') && ($task['data'] === [1, 'a']) &&
		        ($task['attempts'] === 1) && ($task['status'] === 'processing') &&
		        ($asynk->getStats() === ['waiting' => 0, 'delayed' => 0, 'processing' => 1, 'failed' => 0]) &&
		        ($asynk->getNextTask() === null));
	});
	check("The parameters of a task are stored without escaping the UTF-8 characters", function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		$asynk->createTask('AsynkTestTask', 'ok', ['été 😀']);
		$stored = $db->queryOne('SELECT data FROM Task', 'data');
		$task = $asynk->getNextTask();
		return (($stored === '["été 😀"]') && ($task['data'] === ['été 😀']));
	});
	check('A successful task is executed, then removed', function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		AsynkTestTask::$calls = [];
		$asynk->createTask('AsynkTestTask', 'ok', ['x', ['y' => 2]]);
		$task = $asynk->getNextTask();
		if (!$asynk->executeTask($task))
			return (false);
		$asynk->removeFetchedTask($task);
		return ((AsynkTestTask::$calls === [['x', ['y' => 2]]]) && ($asynk->getStats()['processing'] === 0) &&
		        ($asynk->getTask($task['id']) === null));
	});
	check('A failed task is delayed (error and number of attempts stored), then failed after the last attempt', function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		$asynk->createTask('AsynkTestTask', 'fail', []);
		// first attempt: new attempt in 1 minute
		$task = $asynk->getNextTask();
		$before = time();
		if ($asynk->executeTask($task))
			return (false);
		$stored = $asynk->getTask($task['id']);
		$next = strtotime($stored['dateNextAttempt']);
		if (($stored['state'] !== 'delayed') || ($stored['attempts'] !== 1) || ($stored['error'] !== 'Exception: Temporary failure') ||
		    ($next < $before + 59) || ($next > time() + 61) || ($asynk->getNextTask() !== null) ||
		    ($asynk->getStats() !== ['waiting' => 0, 'delayed' => 1, 'processing' => 0, 'failed' => 0]))
			return (false);
		// second attempt (the date of the next attempt is reached): new attempt in 2 minutes
		$db->exec("UPDATE Task SET dateNextAttempt = '2000-01-01 00:00:00'");
		$task = $asynk->getNextTask();
		if (!$task || ($asynk->invalidateFetchedTask($task, 'Second failure') !== 120))
			return (false);
		// third attempt: failed
		$db->exec("UPDATE Task SET dateNextAttempt = '2000-01-01 00:00:00'");
		$task = $asynk->getNextTask();
		if (!$task || ($asynk->invalidateFetchedTask($task, 'Third failure') !== null))
			return (false);
		$stored = $asynk->getTask($task['id']);
		return (($stored['state'] === 'failed') && ($stored['attempts'] === 3) && ($stored['error'] === 'Third failure') &&
		        ($asynk->getStats() === ['waiting' => 0, 'delayed' => 0, 'processing' => 0, 'failed' => 1]));
	});
	check('A PHP error or an unknown method puts the task aside without new attempt', function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		$asynk->createTask('AsynkTestTask', 'bug', []);
		$asynk->createTask('AsynkTestTask', 'unknownMethod', []);
		$asynk->executeTask($asynk->getNextTask());
		$asynk->executeTask($asynk->getNextTask());
		$tasks = $asynk->listTasks('failed');
		return ((count($tasks) === 2) && ($tasks[0]['action'] === 'bug') && str_starts_with($tasks[0]['error'], 'Error: ') &&
		        ($tasks[1]['error'] === "Exception: No method 'unknownMethod' in object 'AsynkTestTask'."));
	});
	check('Failed and delayed tasks are put back in the queue by retryTask(), with attempts reset', function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		$asynk->createTask('AsynkTestTask', 'bug', []);
		$asynk->createTask('AsynkTestTask', 'fail', []);
		$failed = $asynk->getNextTask();
		$asynk->executeTask($failed);
		$delayed = $asynk->getNextTask();
		$asynk->executeTask($delayed);
		if (($asynk->getTask($delayed['id'])['state'] !== 'delayed') || !$asynk->retryTask($failed['id']) ||
		    $asynk->retryTask($failed['id']) || $asynk->retryTask(999))
			return (false);
		$task = $asynk->getTask($failed['id']);
		return (($task['state'] === 'waiting') && ($task['attempts'] === 0) && ($task['error'] === null) &&
		        $asynk->retryTask($delayed['id']) && ($asynk->getTask($delayed['id'])['state'] === 'waiting'));
	});
	check('retryFailedTasks(), removeTask() and purgeFailedTasks()', function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		for ($i = 0; $i < 4; $i++)
			$asynk->createTask('AsynkTestTask', 'bug', [$i]);
		for ($i = 0; $i < 4; $i++)
			$asynk->executeTask($asynk->getNextTask());
		if (($asynk->getStats()['failed'] !== 4) || ($asynk->retryFailedTasks() !== 4) || ($asynk->getStats()['waiting'] !== 4))
			return (false);
		for ($i = 0; $i < 4; $i++)
			$asynk->executeTask($asynk->getNextTask());
		$tasks = $asynk->listTasks('failed', 2);
		if ((count($tasks) !== 2) || ($tasks[0]['data'] !== [0]) || ($tasks[1]['data'] !== [1]))
			return (false);
		if (!$asynk->removeTask($tasks[0]['id']) || $asynk->removeTask($tasks[0]['id']))
			return (false);
		return (($asynk->purgeFailedTasks() === 3) && ($asynk->getStats() === ['waiting' => 0, 'delayed' => 0, 'processing' => 0, 'failed' => 0]));
	});
	check('recoverTasks(): an interrupted processing counts as an attempt (new attempt planned, or task put aside)', function() use ($asynk, $db, $backend) {
		$db->exec('DELETE FROM Task');
		$asynk->createTask('AsynkTestTask', 'ok', [1]);
		$asynk->createTask('AsynkTestTask', 'ok', [2]);
		$asynk->createTask('AsynkTestTask', 'ok', [3]);
		$first = $asynk->getNextTask();
		$second = $asynk->getNextTask();
		$third = $asynk->getNextTask();
		$db->exec('UPDATE Task SET dateUpdate = ' . sqlPast($backend, 7200) . " WHERE id IN ({$first['id']}, {$third['id']})");
		$db->exec('UPDATE Task SET dateUpdate = ' . sqlPast($backend, 600) . ' WHERE id = ' . $second['id']);
		// the third task has already been started 3 times (more than the number of retries)
		$db->exec('UPDATE Task SET attempts = 3, dateUpdate = ' . sqlPast($backend, 7200) . ' WHERE id = ' . $third['id']);
		if (($first['attempts'] !== 1) || ($asynk->listTasks('processing')[0]['dateStart'] === null))
			return (false);
		if ($asynk->recoverTasks(60) !== 2)
			return (false);
		$recovered = $asynk->getTask($first['id']);
		$failed = $asynk->getTask($third['id']);
		return (($recovered['state'] === 'delayed') && ($recovered['error'] === \Temma\Asynk\AsynkDao::INTERRUPTED_ERROR) &&
		        ($failed['state'] === 'failed') && ($asynk->getTask($second['id'])['state'] === 'processing') &&
		        ($asynk->recoverTasks(5) === 1) && ($asynk->getTask($second['id'])['state'] === 'delayed'));
	});
	check('recoverTasks(): a reserved but not started task is put back in the queue without counting an attempt', function() use ($asynk, $db, $backend) {
		$db->exec('DELETE FROM Task');
		$asynk->createTask('AsynkTestTask', 'fail', []);
		$asynk->executeTask($asynk->getNextTask());
		$id = $db->queryOne('SELECT id FROM Task', 'id');
		$db->exec("UPDATE Task SET status = 'reserved', token = 'abc', dateUpdate = " . sqlPast($backend, 7200));
		$task = ($asynk->recoverTasks(60) === 1) ? $asynk->getTask($id) : null;
		return ((($task['state'] ?? null) === 'waiting') && ($task['dateNextAttempt'] === null) && ($task['attempts'] === 1) &&
		        ($task['error'] === 'Exception: Temporary failure') && ($asynk->getNextTask()['id'] === $id));
	});
	check('A task recovered and reserved by another worker is not modified by the first worker', function() use ($asynk, $db, $backend) {
		$db->exec('DELETE FROM Task');
		$asynk->createTask('AsynkTestTask', 'ok', []);
		$first = $asynk->getNextTask();
		$db->exec('UPDATE Task SET dateUpdate = ' . sqlPast($backend, 7200));
		$asynk->recoverTasks(60);
		$db->exec('UPDATE Task SET dateNextAttempt = NULL');
		$second = $asynk->getNextTask();
		// the first worker ends its processing: the task (reserved by the second worker) is not removed nor modified
		$asynk->removeFetchedTask($first);
		$asynk->invalidateFetchedTask($first, 'Failure');
		$task = $asynk->getTask($second['id']);
		return (($second['id'] === $first['id']) && ($second['attempts'] === 2) && ($task['state'] === 'processing'));
	});
	check('Error messages with invalid UTF-8 characters are cleaned; non-encodable parameters are refused', function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		$asynk->createTask('AsynkTestTask', 'fail', []);
		$task = $asynk->getNextTask();
		$asynk->invalidateFetchedTask($task, "Bad \xff\xfe response");
		$error = $asynk->getTask($task['id'])['error'];
		try {
			$asynk->createTask('AsynkTestTask', 'ok', ["\xff"]);
			return (false);
		} catch (\Temma\Exceptions\Application $e) {
		}
		return (mb_check_encoding($error, 'UTF-8') && str_starts_with($error, 'Bad ') && str_ends_with($error, ' response') &&
		        ($asynk->getStats()['waiting'] === 0));
	});
	check('Dates of next attempt are stored in UTC; dates are returned in the local time zone', function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		date_default_timezone_set('Europe/Paris');
		try {
			$asynk->createTask('AsynkTestTask', 'fail', []);
			$task = $asynk->getNextTask();
			$asynk->invalidateFetchedTask($task, 'Failure');
			$stored = $db->queryOne('SELECT dateNextAttempt FROM Task', 'dateNextAttempt');
			$returned = $asynk->getTask($task['id']);
			$creation = (new \DateTime($returned['dateCreation'], new \DateTimeZone('Europe/Paris')))->getTimestamp();
			$next = (new \DateTime($returned['dateNextAttempt'], new \DateTimeZone('Europe/Paris')))->getTimestamp();
		} finally {
			date_default_timezone_set('UTC');
		}
		return ((abs(strtotime("$stored UTC") - (time() + 60)) <= 2) && (abs($next - (time() + 60)) <= 2) && (abs($creation - time()) <= 2));
	});
	check('Unknown states throw an Application exception', function() use ($asynk) {
		try {
			$asynk->listTasks('unknown');
		} catch (\Temma\Exceptions\Application $e) {
			return (true);
		}
		return (false);
	});
	check('xinetd: getTaskFromId() returns the task whatever its state; reserveTask() refuses a delayed or reserved task', function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		$asynk->createTask('AsynkTestTask', 'fail', []);
		$task = $asynk->getTaskFromId($db->queryOne('SELECT id FROM Task', 'id'));
		if (!$asynk->isTaskReady($task))
			return (false);
		$reserved = $asynk->reserveTask($task);
		if ((($reserved['attempts'] ?? null) !== 1) || ($reserved['status'] !== 'processing') || ($asynk->reserveTask($task) !== null) ||
		    ($asynk->getNextTask() !== null))
			return (false);
		// the task is delayed: it is returned by getTaskFromId(), but it can't be reserved
		$asynk->invalidateFetchedTask($reserved, 'Failure');
		$delayed = $asynk->getTaskFromId($task['id']);
		// the number of attempts is incremented by the database (not computed from a previous reading)
		$db->exec("UPDATE Task SET dateNextAttempt = NULL, attempts = 5");
		$again = $asynk->reserveTask($task);
		return (($delayed['status'] === 'waiting') && !$asynk->isTaskReady($delayed) && ($asynk->reserveTask($delayed) === null) &&
		        ($again['attempts'] === 6) && ($asynk->getTaskFromId(999999) === null) && ($asynk->getTaskFromId('abc') === null) &&
		        ($asynk->getTask('1 OR 1') === null) && ($asynk->retryTask('abc') === null) && ($asynk->removeTask('abc') === false));
	});
	check('Invalid configurations throw a Framework exception', function() use ($db) {
		// a message queue can't be used with a storage
		$bean = \Temma\Datasources\Beanstalk::factory('beanstalk://127.0.0.1:1/tube');
		foreach ([[[], []], [['storage' => 'db', 'transport' => 'bean'], ['db' => $db, 'bean' => $bean]], [['storage' => 'unknown'], []],
		          [['storage' => 'db', 'retries' => 'yes'], ['db' => $db]]] as [$xtra, $dataSources]) {
			try {
				asynkDao($xtra, $dataSources);
				return (false);
			} catch (\Temma\Exceptions\Framework $e) {
			}
		}
		return (true);
	});
	check('A task being processed can\'t be removed; an invalidation which doesn\'t update the task returns false', function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		$asynk->createTask('AsynkTestTask', 'fail', []);
		$task = $asynk->getNextTask();
		if ($asynk->removeTask($task['id']) || ($asynk->getTask($task['id'])['state'] !== 'processing'))
			return (false);
		// the task is removed (simulation of another process): the task is not invalidated
		$db->exec('DELETE FROM Task');
		return ($asynk->invalidateFetchedTask($task, 'Failure') === false);
	});
	check('Tasks are reserved by date of next attempt (retried tasks first); the reservation sets the update date', function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		$asynk->createTask('AsynkTestTask', 'ok', ['first']);
		$asynk->createTask('AsynkTestTask', 'ok', ['second']);
		$asynk->createTask('AsynkTestTask', 'fail', ['failed']);
		$ids = $db->queryAll('SELECT id FROM Task ORDER BY id', null, 'id');
		// the third task is failed then retried; the first one is delayed then due (its date of next attempt is the most recent)
		$db->exec("UPDATE Task SET status = 'error' WHERE id = {$ids[2]}");
		$asynk->retryTask($ids[2]);
		$db->exec("UPDATE Task SET dateNextAttempt = '" . gmdate('Y-m-d H:i:s', time() - 1) . "' WHERE id = {$ids[0]}");
		$db->exec("UPDATE Task SET dateNextAttempt = '" . gmdate('Y-m-d H:i:s', time() - 100) . "' WHERE id = {$ids[1]}");
		$order = [];
		while (($task = $asynk->getNextTask()))
			$order[] = $task['id'];
		$dates = $db->queryAll('SELECT dateUpdate FROM Task', null, 'dateUpdate');
		return (($order == [$ids[2], $ids[1], $ids[0]]) && (count(array_filter($dates)) === 3));
	});
	check('Several processes reserve different tasks (no task reserved twice)', function() use ($asynk, $db, $backend) {
		$db->exec('DELETE FROM Task');
		for ($i = 0; $i < 6; $i++)
			$asynk->createTask('AsynkTestTask', 'ok', [$i]);
		// a second DAO (other connection for MySQL) and the first one reserve the tasks alternately
		$db2 = ($backend == 'sqlite') ? $db : \Temma\Datasources\Sql::factory($backend);
		$asynk2 = asynkDao(['storage' => 'db', 'retries' => ['1m', '2m']], ['db' => $db2]);
		$ids = [];
		for ($i = 0; $i < 3; $i++) {
			$ids[] = $asynk->getNextTask()['id'];
			$ids[] = $asynk2->getNextTask()['id'];
		}
		return ((count(array_unique($ids)) === 6) && ($asynk->getNextTask() === null));
	});
	check('The current task is in the loader during its processing; touch() updates the date (the task is not recovered)', function() use ($asynk, $db, $backend) {
		$db->exec('DELETE FROM Task');
		AsynkTestTask::$calls = [];
		$asynk->createTask('AsynkTestTask', 'touching', []);
		$task = $asynk->getNextTask();
		$db->exec('UPDATE Task SET dateUpdate = ' . sqlPast($backend, 7200));
		$ok = $asynk->executeTask($task);
		$loader = (new \ReflectionProperty($asynk, '_loader'))->getValue($asynk);
		$recovered = $asynk->recoverTasks(60);
		// a task which is not reserved by this process anymore can't be touched
		$other = $asynk->touchFetchedTask(['token' => 'other'] + $task);
		return ($ok && (AsynkTestTask::$calls === [['Temma\Asynk\Task', $task['id'], 1]]) && ($recovered === 0) &&
		        ($loader->__asynkCurrentTask === null) && ($other === false));
	});
	// (the table is created again without the retry fields: this check must be the last one using the table)
	check('Without retries, the table doesn\'t need the retry fields and failed tasks get the "error" status', function() use ($backend) {
		$db = sqlDatabase($backend, false);
		$asynk = asynkDao(['storage' => 'db'], ['db' => $db]);
		$asynk->createTask('AsynkTestTask', 'fail', []);
		$task = $asynk->getNextTask();
		if ($asynk->executeTask($task))
			return (false);
		$stored = $asynk->getTask($task['id']);
		if (($stored['state'] !== 'failed') || ($stored['attempts'] !== null) || ($stored['error'] !== null) ||
		    ($asynk->getStats() !== ['waiting' => 0, 'delayed' => 0, 'processing' => 0, 'failed' => 1]) ||
		    ($asynk->listTasks('delayed') !== []) || ($asynk->retryFailedTasks() !== 1) || ($asynk->getNextTask()['id'] !== $task['id']))
			return (false);
		// recovered tasks are put back in the queue
		$db->exec('UPDATE Task SET dateUpdate = ' . sqlPast($backend, 7200));
		return (($asynk->recoverTasks(60) === 1) && ($asynk->getTask($task['id'])['state'] === 'waiting'));
	});
	if (($backend != 'sqlite') && extension_loaded('pcntl')) {
		check('Several worker processes process each task exactly once (MySQL)', function() use ($backend) {
			// new table (the previous tests may have changed it)
			$db = sqlDatabase($backend);
			$asynk = asynkDao(['storage' => 'db', 'retries' => ['1m']], ['db' => $db]);
			AsynkTestTask::$recordFile = tempnam(sys_get_temp_dir(), 'temma-asynk-record-');
			register_shutdown_function('unlink', AsynkTestTask::$recordFile);
			for ($i = 1; $i <= 400; $i++)
				$asynk->createTask('AsynkTestTask', 'record', [$i]);
			$success = runWorkers(fn() => asynkDao(['storage' => 'db', 'retries' => ['1m']], ['db' => \Temma\Datasources\Sql::factory($backend)]), 6);
			$numbers = array_map('intval', file(AsynkTestTask::$recordFile, FILE_IGNORE_NEW_LINES));
			sort($numbers);
			return ($success && ($numbers === range(1, 400)) && ($db->queryOne('SELECT COUNT(*) AS nb FROM Task', 'nb') == 0));
		});
	}
	check('A transaction left open by a task is rolled back: the task fails (without new attempt if it ended normally)', function() use ($backend) {
		// new table (the previous tests may have changed it)
		$db = sqlDatabase($backend);
		$asynk = asynkDao(['storage' => 'db', 'retries' => ['1m']], ['db' => $db]);
		AsynkTestTask::$db = $db;
		$asynk->createTask('AsynkTestTask', 'transaction', ['open']);
		$asynk->createTask('AsynkTestTask', 'transaction', ['exception']);
		$asynk->createTask('AsynkTestTask', 'transaction', ['error']);
		$first = $asynk->getNextTask();
		$logs = captureLogs(function() use ($asynk, $first, &$firstResult) {
			$firstResult = $asynk->executeTask($first);
		});
		$firstInTransaction = $db->inTransaction();
		$second = $asynk->getNextTask();
		$secondResult = $asynk->executeTask($second);
		$secondInTransaction = $db->inTransaction();
		$third = $asynk->getNextTask();
		$thirdResult = $asynk->executeTask($third);
		return (!$firstResult && !$firstInTransaction && str_contains($logs, 'Transaction left open') &&
		        ($asynk->getTask($first['id'])['state'] === 'failed') && !$secondResult && !$secondInTransaction &&
		        ($asynk->getTask($second['id'])['state'] === 'delayed') && !$thirdResult && !$db->inTransaction() &&
		        ($asynk->getTask($third['id'])['state'] === 'failed'));
	});
	check('Buffered requests left by a task: executed at its end (a failure is a failure of the task), removed if it fails', function() use ($backend) {
		$db = sqlDatabase($backend);
		$db->exec('DROP TABLE IF EXISTS Mail');
		$db->exec('CREATE TABLE Mail (v INTEGER PRIMARY KEY)');
		$db->exec('INSERT INTO Mail (v) VALUES (1)');
		$asynk = asynkDao(['storage' => 'db', 'retries' => ['1m']], ['db' => $db]);
		AsynkTestTask::$db = $db;
		AsynkTestTask::$calls = [];
		$results = [];
		$tasks = [];
		$logs = captureLogs(function() use ($asynk, &$results, &$tasks) {
			foreach (['success', 'duplicate', 'exception', 'touch'] as $mode) {
				$asynk->createTask('AsynkTestTask', 'buffered', [$mode]);
				$tasks[$mode] = $asynk->getNextTask();
				$results[$mode] = $asynk->executeTask($tasks[$mode]);
				if ($results[$mode])
					$asynk->removeFetchedTask($tasks[$mode]);
			}
		});
		$values = array_map('intval', array_column($db->queryAll('SELECT v FROM Mail ORDER BY v'), 'v'));
		$states = array_map(fn($task) => $asynk->getTask($task['id'])['state'] ?? null, $tasks);
		$db->exec('DROP TABLE Mail');
		return (($results === ['success' => true, 'duplicate' => false, 'exception' => false, 'touch' => false]) &&
		        ($values === [1, 2]) && (AsynkTestTask::$calls === ['touch exception']) &&
		        ($states === ['success' => null, 'duplicate' => 'delayed', 'exception' => 'delayed', 'touch' => 'delayed']) &&
		        (substr_count($logs, 'buffered request(s) left by the task removed without execution') === 3));
	});
	check('Buffered requests waiting before a task (e.g. of a task which executes it) are executed first, not removed', function() use ($backend) {
		$db = sqlDatabase($backend);
		$db->exec('DROP TABLE IF EXISTS Mail');
		$db->exec('CREATE TABLE Mail (v INTEGER PRIMARY KEY)');
		$db->exec('INSERT INTO Mail (v) VALUES (1)');
		$asynk = asynkDao(['storage' => 'db', 'retries' => ['1m']], ['db' => $db]);
		AsynkTestTask::$db = $db;
		$asynk->createTask('AsynkTestTask', 'buffered', ['exception']);
		$task = $asynk->getNextTask();
		$db->exec('INSERT INTO Mail (v) VALUES (5)', true);
		$result = $asynk->executeTask($task);
		// failure of a buffered request waiting before the task: the exception is thrown to the caller, the task is not
		// executed
		AsynkTestTask::$calls = [];
		$asynk->createTask('AsynkTestTask', 'ok', ['not executed']);
		$second = $asynk->getNextTask();
		$db->exec('INSERT INTO Mail (v) VALUES (1)', true);
		try {
			$asynk->executeTask($second);
			$thrown = false;
		} catch (\PDOException $e) {
			$thrown = true;
		}
		$values = array_map('intval', array_column($db->queryAll('SELECT v FROM Mail ORDER BY v'), 'v'));
		$db->exec('DROP TABLE Mail');
		return (!$result && ($values === [1, 5]) && $thrown && (AsynkTestTask::$calls === []));
	});
	check('A transaction committed by a task is not rolled back: the task succeeds', function() use ($backend) {
		$db = sqlDatabase($backend);
		$asynk = asynkDao(['storage' => 'db', 'retries' => ['1m']], ['db' => $db]);
		AsynkTestTask::$db = $db;
		$asynk->createTask('AsynkTestTask', 'transaction', ['commit']);
		$task = $asynk->getNextTask();
		$logs = captureLogs(function() use ($asynk, $task, &$result) {
			$result = $asynk->executeTask($task);
		});
		$asynk->removeFetchedTask($task);
		return ($result && !$db->inTransaction() && !str_contains($logs, 'Transaction left open') &&
		        ($asynk->getStats() === ['waiting' => 0, 'delayed' => 0, 'processing' => 0, 'failed' => 0]));
	});
	if ($backend != 'sqlite')
		continue;
	check('If the invalidation fails, the error is logged and executeTask() returns false (no exception)', function() {
		// table without the "error" field, with retries enabled
		$db = sqlDatabase('sqlite', false);
		$db->exec('ALTER TABLE Task ADD attempts INTEGER NOT NULL DEFAULT 0');
		$db->exec('ALTER TABLE Task ADD dateNextAttempt TEXT');
		$asynk = asynkDao(['storage' => 'db', 'retries' => [60]], ['db' => $db]);
		$asynk->createTask('AsynkTestTask', 'fail', []);
		return ($asynk->executeTask($asynk->getNextTask()) === false);
	});
	check('Renamed fields (some or all of them)', function() {
		$db = \Temma\Datasources\Sql::factory('sqlite::memory:');
		$db->exec('CREATE TABLE asynk_tasks (task_id INTEGER PRIMARY KEY AUTOINCREMENT, dateCreation TEXT, dateUpdate TEXT,
				task_status TEXT NOT NULL DEFAULT \'waiting\', token TEXT, target TEXT NOT NULL, action TEXT NOT NULL,
				data TEXT, nb_attempts INTEGER NOT NULL DEFAULT 0, dateNextAttempt TEXT, error TEXT)');
		$asynk = asynkDao([
			'storage'  => 'db',
			'table'    => 'asynk_tasks',
			'id'       => 'task_id',
			'status'   => 'task_status',
			'attempts' => 'nb_attempts',
			'retries'  => [60],
		], ['db' => $db]);
		$asynk->createTask('AsynkTestTask', 'fail', ['p']);
		$task = $asynk->getNextTask();
		$asynk->executeTask($task);
		$stored = $asynk->getTask($task['id']);
		$row = $db->queryOne('SELECT * FROM asynk_tasks');
		return (($task['id'] === 1) && ($task['data'] === ['p']) && ($stored['state'] === 'delayed') && ($stored['attempts'] === 1) &&
		        ($row['task_status'] === 'waiting') && ($row['nb_attempts'] === 1));
	});
	check('A loader key named like a PHP function can be used as target', function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		AsynkTestTask::$calls = [];
		$loader = (new \ReflectionProperty($asynk, '_loader'))->getValue($asynk);
		$loader->set('mail', new AsynkTestTask($loader));
		$asynk->createTask('mail', 'ok', ['sent']);
		return ($asynk->executeTask($asynk->getNextTask()) && (AsynkTestTask::$calls === [['sent']]));
	});
	check('A task executing another task gets back its current task object', function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		AsynkTestTask::$calls = [];
		AsynkTestTask::$asynkDao = $asynk;
		$asynk->createTask('AsynkTestTask', 'nested', []);
		$task = $asynk->getNextTask();
		$result = $asynk->executeTask($task);
		return ($result && (AsynkTestTask::$calls === [['inner'], [$task['id'], $task['id']]]));
	});
	check('The reservation goes on while waiting tasks are found, even if other processes reserve them', function() use ($db) {
		$db->exec('DELETE FROM Task');
		// the data source of the DAO is replaced (the storage must be an \Temma\Datasources\Sql object)
		$interfering = new InterferingSql($db);
		$asynk = asynkDao(['storage' => 'db'], ['db' => $db]);
		$dao = (new \ReflectionProperty($asynk, '_dao'))->getValue($asynk);
		(new \ReflectionProperty($dao, '_db'))->setValue($dao, $interfering);
		for ($i = 0; $i < 150; $i++)
			$asynk->createTask('AsynkTestTask', 'ok', [$i]);
		// the tasks found by the 12 first searches are reserved by "another process"
		$interfering->interferences = 12;
		$task = $asynk->getNextTask();
		return (($task !== null) && ($interfering->interferences === 0) && ($task['data'] === [120]));
	});
	check('Deadlocks are retried, except inside a transaction of the application', function() use ($asynk, $db) {
		$calls = 0;
		$query = function() use (&$calls) {
			if (++$calls === 1)
				throw new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
			return ('done');
		};
		if ((callPrivate($asynk, '_sqlRetry', [$query]) !== 'done') || ($calls !== 2))
			return (false);
		$calls = 0;
		$db->startTransaction();
		try {
			callPrivate($asynk, '_sqlRetry', [$query]);
			return (false);
		} catch (\PDOException $e) {
			return (($calls === 1) && $db->inTransaction());
		} finally {
			$db->rollback();
		}
	});
	check('removeFetchedTask() logs a WARN message when the task was recovered and reserved by another process', function() use ($asynk, $db) {
		$db->exec('DELETE FROM Task');
		$asynk->createTask('AsynkTestTask', 'ok', []);
		$task = $asynk->getNextTask();
		$db->exec("UPDATE Task SET token = 'other' WHERE id = " . (int)$task['id']);
		$logs = captureLogs(fn() => $asynk->removeFetchedTask($task));
		return (str_contains($logs, 'not removed') && ($db->queryOne('SELECT COUNT(*) AS nb FROM Task', 'nb') == 1));
	});
}

/* ********** REDIS STORAGE ********** */
$redisServer = trim((string)shell_exec('command -v redis-server 2>/dev/null'));
if (!extension_loaded('redis') || !$redisServer) {
	print(TµAnsi::color('yellow', 'The redis-server program or the phpredis extension is not available, Redis tests skipped.') . "\n");
} else {
	print("\n" . TµAnsi::bold("Redis storage\n"));
	// remove the directories left by previous executions of the script (killed processes)
	foreach (glob(sys_get_temp_dir() . '/temma-asynk-test-*') as $oldDir) {
		$pid = (int)mb_substr($oldDir, mb_strrpos($oldDir, '-') + 1);
		if ($pid && !file_exists("/proc/$pid"))
			shell_exec('rm -rf ' . escapeshellarg($oldDir));
	}
	// start a temporary Redis server, listening only on a Unix socket
	$tmpDir = sys_get_temp_dir() . '/temma-asynk-test-' . getmypid();
	mkdir($tmpDir);
	$socket = "$tmpDir/redis.sock";
	$process = proc_open([$redisServer, '--port', '0', '--unixsocket', $socket, '--save', '', '--appendonly', 'no', '--dir', $tmpDir],
	                     [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
	register_shutdown_function(function() use (&$process, $tmpDir) {
		proc_terminate($process);
		proc_close($process);
		shell_exec('rm -rf ' . escapeshellarg($tmpDir));
	});
	// wait until the server answers
	for ($i = 0; $i < 250; $i++) {
		try {
			$ping = new \Redis();
			if (file_exists($socket) && $ping->connect($socket) && $ping->ping())
				break;
		} catch (\Exception $e) {
		}
		usleep(20000);
	}
	$redis = \Temma\Datasources\Redis::factory("redis-sock://$socket");
	$asynk = asynkDao(['storage' => 'ndb', 'retries' => ['0s', '1h']], ['ndb' => $redis]);
	/**
	 * Return the identifiers of a Redis list, the oldest first.
	 * @param	string	$list	List name.
	 * @return	array	The identifiers.
	 */
	function redisList(string $list) : array {
		global $redis;
		return (array_reverse($redis->lRange($list)));
	}
	/**
	 * Return the identifiers of the delayed tasks (sorted set).
	 * @return	array	The identifiers, sorted by date of next attempt.
	 */
	function redisDelayed() : array {
		global $redis;
		return ($redis->zRangeByScore('asynk_delayed', '-inf', '+inf'));
	}
	/**
	 * Return a task stored in Redis.
	 * @param	string	$taskId	Task identifier.
	 * @return	mixed	The task data.
	 */
	function redisTask(string $taskId) : mixed {
		global $redis;
		return ($redis->hGet('asynk_tasks', $taskId));
	}
	/**
	 * Remove all the Asynk data from Redis.
	 */
	function redisClear() : void {
		global $redis;
		foreach (['asynk', 'asynk_processing', 'asynk_delayed', 'asynk_failed', 'asynk_tasks', 'asynk_claims'] as $key)
			$redis->remove($key);
	}
	/**
	 * Reset the date of the next check of the delayed tasks.
	 * @param	\Temma\Asynk\AsynkDao	$asynk	Asynk DAO.
	 */
	function resetDelayedCheck(\Temma\Asynk\AsynkDao $asynk) : void {
		(new \ReflectionProperty($asynk, '_nextDelayedCheck'))->setValue($asynk, 0);
	}
	/**
	 * Move a delayed task to the past (its next attempt date is reached).
	 * @param	string	$taskId	Task identifier.
	 */
	function redisMakeDue(string $taskId) : void {
		global $redis;
		$task = redisTask($taskId);
		$task['dateNextAttempt'] = date('c', time() - 10);
		$redis->hSet('asynk_tasks', $taskId, $task);
		$redis->zAdd('asynk_delayed', time() - 10, $taskId);
	}
	check('Redis data source: list, sorted set and hash methods', function() use ($redis) {
		$added = [$redis->zAdd('temma_test_zset', 30, ['c']), $redis->zAdd('temma_test_zset', 10, ['a']), $redis->zAdd('temma_test_zset', 20, 'b'),
		          $redis->zAdd('temma_test_zset', 5, ['a'])];
		$all = $redis->zRangeByScore('temma_test_zset', '-inf', '+inf');
		$range = $redis->zRangeByScore('temma_test_zset', 6, 30, 1, 1);
		$card = $redis->zCard('temma_test_zset');
		$removed = [$redis->zRem('temma_test_zset', 'b'), $redis->zRem('temma_test_zset', 'b')];
		$redis->remove('temma_test_zset');
		if ($added !== [1, 1, 1, 0] || $all !== [['a'], 'b', ['c']] || $range !== [['c']] || $card !== 3 || $removed !== [1, 0])
			return (false);
		$hash = [$redis->hSet('temma_test_hash', 'a', [1]), $redis->hSet('temma_test_hash', 'a', [2]), $redis->hSetNx('temma_test_hash', 'a', 3),
		         $redis->hSetNx('temma_test_hash', 'b', 'x'), $redis->hGet('temma_test_hash', 'a'), $redis->hGet('temma_test_hash', 'z'),
		         $redis->hGetAll('temma_test_hash'), $redis->hDel('temma_test_hash', 'a'), $redis->hDel('temma_test_hash', 'a')];
		$redis->remove('temma_test_hash');
		$redis->lPush('temma_test_list', 'b');
		$redis->rPush('temma_test_list', 'c');
		$redis->lPush('temma_test_list', 'a');
		$list = $redis->lRange('temma_test_list');
		$redis->remove('temma_test_list');
		return ($hash === [1, 0, false, true, [2], null, ['a' => [2], 'b' => 'x'], 1, 0] && $list === ['a', 'b', 'c']);
	});
	check('A created task is stored in the hash with an identifier; a fetched task gets a start date and an attempt, and is removed after its execution', function() use ($asynk, $redis) {
		redisClear();
		AsynkTestTask::$calls = [];
		$asynk->createTask('AsynkTestTask', 'ok', [1, new \stdClass(), ['a' => []]]);
		$waiting = redisList('asynk');
		if (count($waiting) !== 1 || !preg_match('/^\d+\.\d{6}-\w+$/', $waiting[0]) || redisTask($waiting[0])['status'] !== 'waiting')
			return (false);
		$task = $asynk->getNextTask();
		if (($task['id'] ?? null) !== $waiting[0] || $task['attempts'] !== 1 || $task['status'] !== 'processing' || !isset($task['dateStart']) ||
		    redisList('asynk_processing') !== [$task['id']] || redisTask($task['id']) !== array_diff_key($task, ['_claim' => true]) ||
		    $redis->hGet('asynk_claims', $task['id']) !== $task['_claim'])
			return (false);
		if (!$asynk->executeTask($task))
			return (false);
		$asynk->removeFetchedTask($task);
		return (AsynkTestTask::$calls === [[1, [], ['a' => []]]] && redisTask($task['id']) === null && $redis->lLen('asynk_processing') === 0 &&
		        $redis->hGetAll('asynk_claims') === [] && $asynk->getStats() === ['waiting' => 0, 'delayed' => 0, 'processing' => 0, 'failed' => 0]);
	});
	check('A failed task is delayed, put back in the queue when its date is reached, then failed after the last attempt', function() use ($asynk, $redis) {
		redisClear();
		$asynk->createTask('AsynkTestTask', 'fail', ['x']);
		// first failure: new attempt immediately (delay 0), the task is put back in the queue
		$task = $asynk->getNextTask();
		if ($asynk->executeTask($task) || $redis->lLen('asynk_processing') !== 0 || $redis->hGetAll('asynk_claims') !== [])
			return (false);
		$stored = redisTask($task['id']);
		if (redisList('asynk') !== [$task['id']] || redisDelayed() !== [] || $stored['attempts'] !== 1 ||
		    $stored['error'] !== 'Exception: Temporary failure' || $stored['status'] !== 'waiting' || isset($stored['dateNextAttempt']) ||
		    isset($stored['dateStart']))
			return (false);
		$task = $asynk->getNextTask();
		if (($task['id'] ?? null) !== $stored['id'] || $task['attempts'] !== 2 || isset($task['dateNextAttempt']) || $redis->zCard('asynk_delayed') !== 0)
			return (false);
		// second failure: new attempt in 1 hour
		if ($asynk->invalidateFetchedTask($task, 'Second failure') !== 3600)
			return (false);
		resetDelayedCheck($asynk);
		if ($asynk->getNextTask() !== null || $asynk->getStats() !== ['waiting' => 0, 'delayed' => 1, 'processing' => 0, 'failed' => 0] ||
		    $asynk->getTask($task['id'])['state'] !== 'delayed')
			return (false);
		// third failure: failed task
		redisMakeDue($task['id']);
		resetDelayedCheck($asynk);
		$task = $asynk->getNextTask();
		if (!$task || $asynk->invalidateFetchedTask($task, 'Third failure') !== null)
			return (false);
		$stored = redisTask($task['id']);
		return (redisList('asynk_failed') === [$task['id']] && $stored['attempts'] === 3 && $stored['error'] === 'Third failure' &&
		        $stored['status'] === 'error' && isset($stored['dateFailure']) &&
		        $asynk->getStats() === ['waiting' => 0, 'delayed' => 0, 'processing' => 0, 'failed' => 1]);
	});
	check('Without retries, a failed task is put in the failed list', function() use ($redis) {
		redisClear();
		$asynk = asynkDao(['storage' => 'ndb'], ['ndb' => $redis]);
		$asynk->createTask('AsynkTestTask', 'fail', ['no retry']);
		$asynk->executeTask($asynk->getNextTask());
		$failed = redisList('asynk_failed');
		return (count($failed) === 1 && redisTask($failed[0])['data'] === ['no retry'] && redisTask($failed[0])['attempts'] === 1);
	});
	check('A task is processed only once, even if its identifier is several times in the queue', function() use ($asynk, $redis) {
		redisClear();
		AsynkTestTask::$calls = [];
		$asynk->createTask('AsynkTestTask', 'ok', ['once']);
		$taskId = redisList('asynk')[0];
		$redis->lPush('asynk', $taskId);
		$task = $asynk->getNextTask();
		// the second identifier is ignored (the task is reserved)
		$second = $asynk->getNextTask();
		$asynk->executeTask($task);
		$asynk->removeFetchedTask($task);
		// the identifier of a removed task is ignored
		$redis->lPush('asynk', $taskId);
		$third = $asynk->getNextTask();
		return ($second === null && $third === null && AsynkTestTask::$calls === [['once']] && $redis->lLen('asynk') === 0 &&
		        $redis->lLen('asynk_processing') === 0 && $redis->hGetAll('asynk_claims') === []);
	});
	check('listTasks() and getTask() (dates in the local format)', function() use ($asynk) {
		redisClear();
		$asynk->createTask('AsynkTestTask', 'fail', []);
		$asynk->createTask('AsynkTestTask', 'ok', ['w1']);
		$failing = $asynk->getNextTask()['id'];
		$asynk->invalidateFetchedTask($asynk->getTaskFromId($failing), 'Failure', false);
		$asynk->createTask('AsynkTestTask', 'ok', ['w2']);
		$all = $asynk->listTasks();
		$waiting = $asynk->listTasks('waiting', 1);
		$task = $asynk->getTask($failing);
		return (count($all) === 3 && $all[0]['data'] === ['w1'] && $all[0]['state'] === 'waiting' && $all[1]['data'] === ['w2'] &&
		        $all[2]['state'] === 'failed' && $waiting[0]['data'] === ['w1'] &&
		        $task['state'] === 'failed' && $task['attempts'] === 1 && $task['error'] === 'Failure' &&
		        preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $task['dateCreation']) &&
		        $asynk->getTask('1764150000.123456-unknown') === null && $asynk->getTask('bad id') === null);
	});
	check('retryTask() (failed and delayed tasks, processed first), retryFailedTasks(), removeTask() and purgeFailedTasks()', function() use ($asynk, $redis) {
		redisClear();
		for ($i = 0; $i < 3; $i++)
			$asynk->createTask('AsynkTestTask', 'fail', [$i]);
		for ($i = 0; $i < 3; $i++)
			$asynk->invalidateFetchedTask($asynk->getNextTask(), 'Failure', false);
		$asynk->createTask('AsynkTestTask', 'ok', ['other']);
		$failed = redisList('asynk_failed');
		// the retried task is put at the end of the queue (processed first)
		if (!$asynk->retryTask($failed[0]) || $asynk->retryTask($failed[0]) || $asynk->getNextTask()['id'] !== $failed[0])
			return (false);
		$requeued = redisTask($failed[0]);
		if ($requeued['attempts'] !== 1 || isset($requeued['error']) || $redis->lLen('asynk_failed') !== 2)
			return (false);
		$asynk->invalidateFetchedTask($requeued, 'Failure', false);
		if ($asynk->retryFailedTasks() !== 3 || $redis->lLen('asynk_failed') !== 0 || $redis->lLen('asynk') !== 4)
			return (false);
		if (!$asynk->removeTask($failed[1]) || $asynk->removeTask($failed[1]) || $redis->lLen('asynk') !== 3 || redisTask($failed[1]) !== null)
			return (false);
		// delayed task
		$task = $asynk->getNextTask();
		$asynk->invalidateFetchedTask(['attempts' => 2] + $task, 'Failure');
		if ($asynk->getTask($task['id'])['state'] !== 'delayed' || !$asynk->retryTask($task['id']) || $redis->zCard('asynk_delayed') !== 0 ||
		    $asynk->getTask($task['id'])['state'] !== 'waiting')
			return (false);
		// purge
		while (($task = $asynk->getNextTask()))
			$asynk->invalidateFetchedTask($task, 'Failure', false);
		return ($asynk->purgeFailedTasks() === 3 && $redis->hGetAll('asynk_tasks') === [] &&
		        $asynk->getStats() === ['waiting' => 0, 'delayed' => 0, 'processing' => 0, 'failed' => 0]);
	});
	check('purgeFailedTasks() and retryFailedTasks() process 20,000 failed tasks (linear cost of the LREM commands)', function() use ($asynk, $socket) {
		$raw = new \Redis();
		$raw->connect($socket);
		// failed tasks written directly in Redis (pipeline)
		$createFailedTasks = function() use ($raw) {
			redisClear();
			$pipe = $raw->multi(\Redis::PIPELINE);
			for ($i = 0; $i < 20000; $i++) {
				$id = sprintf('%.06F-%s', 1700000000 + $i / 1000, "t$i");
				$pipe->hSet('asynk_tasks', $id, json_encode(['id' => $id, 'creation' => date('c'), 'dateUpdate' => date('c'), 'target' => 'AsynkTestTask',
				                                             'action' => 'ok', 'status' => 'error', 'attempts' => 1, 'data' => [], 'error' => 'Failure']));
				$pipe->lPush('asynk_failed', json_encode($id));
			}
			$pipe->exec();
		};
		// time spent by the Redis server in the LREM commands, in microseconds (independent of the load of the machine)
		$lremTime = function() use ($raw) : int {
			preg_match('/usec=(\d+)/', $raw->info('commandstats')['cmdstat_lrem'] ?? '', $matches);
			return ((int)($matches[1] ?? 0));
		};
		$createFailedTasks();
		$raw->rawCommand('CONFIG', 'RESETSTAT');
		$purged = $asynk->purgeFailedTasks();
		$purgeTime = $lremTime();
		$purgeStats = $asynk->getStats();
		$createFailedTasks();
		$raw->rawCommand('CONFIG', 'RESETSTAT');
		$retried = $asynk->retryFailedTasks();
		$retryTime = $lremTime();
		$retryStats = $asynk->getStats();
		redisClear();
		$raw->close();
		// about 0.03 second for each operation (several seconds when the cost is quadratic)
		return (($purged === 20000) && ($purgeStats['failed'] === 0) && ($retried === 20000) && ($retryStats['failed'] === 0) &&
		        ($retryStats['waiting'] === 20000) && ($purgeTime > 0) && ($purgeTime < 1000000) && ($retryTime > 0) && ($retryTime < 1000000));
	});
	check('Error messages with invalid UTF-8 characters are cleaned, and truncated; non-encodable parameters are refused', function() use ($asynk, $redis) {
		redisClear();
		$asynk->createTask('AsynkTestTask', 'fail', []);
		$asynk->createTask('AsynkTestTask', 'fail', []);
		$first = $asynk->getNextTask();
		$asynk->invalidateFetchedTask($first, "Bad \xff\xfe response", false);
		$second = $asynk->getNextTask();
		$asynk->invalidateFetchedTask($second, str_repeat('é', 6000), false);
		$error = redisTask($first['id'])['error'];
		$long = redisTask($second['id'])['error'];
		try {
			$asynk->createTask('AsynkTestTask', 'ok', ["\xff"]);
			return (false);
		} catch (\Temma\Exceptions\Application $e) {
		}
		return (str_starts_with($error, 'Bad ') && mb_check_encoding($error, 'UTF-8') &&
		        mb_check_encoding($long, 'UTF-8') && (mb_strlen($long, 'ascii') <= 10000) && (mb_strlen($long, 'ascii') >= 9998) && ($redis->lLen('asynk') === 0));
	});
	check('recoverTasks(): an interrupted processing counts as an attempt (new attempt planned, or task put aside)', function() use ($asynk, $redis) {
		redisClear();
		foreach (['first' => [1, 7200], 'second' => [2, 7200], 'last' => [3, 7200], 'recent' => [1, 600]] as $name => [$attempts, $age]) {
			$taskId = sprintf('%.06f-%s', microtime(true), $name);
			$redis->hSet('asynk_tasks', $taskId, ['id' => $taskId, 'target' => 'AsynkTestTask', 'action' => 'ok', 'data' => [$name],
			                                      'status' => 'processing', 'attempts' => $attempts, 'dateStart' => date('c', time() - $age)]);
			$redis->lPush('asynk_processing', $taskId);
			$redis->hSet('asynk_claims', $taskId, time() - $age);
			$ids[$name] = $taskId;
		}
		if ($asynk->recoverTasks(60) !== 3 || $asynk->recoverTasks(60) !== 0)
			return (false);
		// "first" (delay 0) is put back in the queue, "second" is delayed (1 hour), "last" is failed
		return (redisList('asynk') === [$ids['first']] && redisDelayed() === [$ids['second']] && redisList('asynk_failed') === [$ids['last']] &&
		        redisList('asynk_processing') === [$ids['recent']] && redisTask($ids['second'])['error'] === \Temma\Asynk\AsynkDao::INTERRUPTED_ERROR &&
		        array_keys($redis->hGetAll('asynk_claims')) === [$ids['recent']] && $asynk->getNextTask()['id'] === $ids['first']);
	});
	check('Without retries, recoverTasks() puts back in the queue the tasks processed for a long time', function() use ($redis) {
		redisClear();
		$asynk = asynkDao(['storage' => 'ndb'], ['ndb' => $redis]);
		$asynk->createTask('AsynkTestTask', 'ok', []);
		$task = $asynk->getNextTask();
		$redis->hSet('asynk_tasks', $task['id'], ['dateStart' => date('c', time() - 7200), 'dateUpdate' => date('c', time() - 7200), 'attempts' => 5] + array_diff_key($task, ['_claim' => true]));
		return ($asynk->recoverTasks(60) === 1 && redisList('asynk') === [$task['id']] && redisTask($task['id'])['status'] === 'waiting');
	});
	check('If the invalidation fails, the error is logged and executeTask() returns false (no exception)', function() use ($redis) {
		redisClear();
		$asynk = asynkDao(['storage' => 'ndb'], ['ndb' => $redis]);
		$asynk->createTask('AsynkTestTask', 'fail', []);
		$task = $asynk->getNextTask();
		$broken = \Temma\Datasources\Redis::factory('redis-sock:///nonexistent/redis.sock');
		(new \ReflectionProperty($asynk, '_redis'))->setValue($asynk, $broken);
		return ($asynk->executeTask($task) === false);
	});

	check('recoverTasks() repairs the lists after a crash (lost identifiers, old reservations, processing list)', function() use ($asynk, $redis) {
		redisClear();
		$ids = [];
		foreach (['waiting', 'delayed', 'failed', 'claimed', 'stale'] as $name) {
			$taskId = sprintf('%.06F-%s', microtime(true), $name);
			$task = ['id' => $taskId, 'target' => 'AsynkTestTask', 'action' => 'ok', 'data' => [$name], 'status' => 'waiting', 'attempts' => 0];
			if ($name == 'delayed')
				$task['dateNextAttempt'] = date('c', time() + 3600);
			if ($name == 'failed')
				$task['status'] = 'error';
			$redis->hSet('asynk_tasks', $taskId, $task);
			$ids[$name] = $taskId;
		}
		// "claimed": recent reservation (being reserved right now), "stale": old reservation and identifier left in the
		// processing list
		$redis->hSet('asynk_claims', $ids['claimed'], time());
		$redis->hSet('asynk_claims', $ids['stale'], time() - 7200);
		$redis->lPush('asynk_processing', $ids['stale']);
		$count = $asynk->recoverTasks(60);
		$waiting = redisList('asynk');
		sort($waiting);
		$expected = [$ids['waiting'], $ids['stale']];
		sort($expected);
		return (($count === 4) && ($waiting === $expected) && (redisDelayed() === [$ids['delayed']]) &&
		        (redisList('asynk_failed') === [$ids['failed']]) && (redisList('asynk_processing') === []) &&
		        (array_keys($redis->hGetAll('asynk_claims')) === [$ids['claimed']]) && ($asynk->recoverTasks(60) === 0));
	});
	check('A delayed task fetched too early is put back in the sorted set of delayed tasks', function() use ($asynk, $redis) {
		redisClear();
		$asynk->createTask('AsynkTestTask', 'fail', []);
		$task = $asynk->getNextTask();
		$asynk->invalidateFetchedTask(['attempts' => 2] + $task, 'Failure');
		// the identifier is put in the queue by a server whose clock is ahead
		$redis->zRem('asynk_delayed', $task['id']);
		$redis->lPush('asynk', $task['id']);
		return (($asynk->getNextTask() === null) && (redisDelayed() === [$task['id']]) && ($redis->lLen('asynk_processing') === 0));
	});
	check('The delayed tasks are put back in the queue by batches, as long as batches are full', function() use ($asynk, $redis) {
		redisClear();
		for ($i = 0; $i < 250; $i++) {
			$taskId = sprintf('%.06F-due%d', microtime(true), $i);
			$redis->hSet('asynk_tasks', $taskId, ['id' => $taskId, 'target' => 'AsynkTestTask', 'action' => 'ok', 'data' => [],
			                                      'status' => 'waiting', 'attempts' => 1, 'dateNextAttempt' => date('c', time() - 10)]);
			$redis->zAdd('asynk_delayed', time() - 10, $taskId);
		}
		resetDelayedCheck($asynk);
		$task = $asynk->getNextTask();
		return (($task !== null) && ($redis->zCard('asynk_delayed') === 0) && ($redis->lLen('asynk') === 249));
	});
	check('Task identifiers don\'t depend on the locale; a task being processed can\'t be removed', function() use ($asynk, $redis) {
		redisClear();
		$locale = setlocale(LC_NUMERIC, 0);
		setlocale(LC_NUMERIC, 'fr_FR.UTF-8', 'fr_FR', 'de_DE.UTF-8', 'de_DE');
		try {
			$asynk->createTask('AsynkTestTask', 'ok', []);
		} finally {
			setlocale(LC_NUMERIC, $locale);
		}
		$taskId = redisList('asynk')[0];
		$task = $asynk->getNextTask();
		return (str_contains($taskId, '.') && ($asynk->getTask($taskId) !== null) && !$asynk->removeTask($taskId) &&
		        ($asynk->getTask($taskId)['state'] === 'processing'));
	});
	check('Redis data source: hScan() iterates by batches; non-encodable data throw a Database exception', function() use ($redis) {
		$redis->remove('temma_test_hash');
		for ($i = 0; $i < 300; $i++)
			$redis->hSet('temma_test_hash', "f$i", [$i]);
		$fields = [];
		$cursor = null;
		do {
			$fields += $redis->hScan('temma_test_hash', $cursor, 50);
		} while ($cursor);
		$redis->remove('temma_test_hash');
		try {
			$redis->hSet('temma_test_hash', 'bad', "\xff");
			return (false);
		} catch (\Temma\Exceptions\Database $e) {
		}
		return ((count($fields) === 300) && ($fields['f12'] === [12]) && ($cursor === 0) &&
		        ($redis->hScan('temma_test_hash', $cursor) === []));
	});
	check('A task with non-encodable target or action is refused', function() use ($asynk, $redis) {
		redisClear();
		try {
			$asynk->createTask("AsynkTestTask\xff", 'ok', []);
			return (false);
		} catch (\Temma\Exceptions\Application $e) {
		}
		return (($redis->hGetAll('asynk_tasks') === []) && ($redis->lLen('asynk') === 0));
	});
	check('A task recovered and reserved by another worker is not modified by the first worker', function() use ($asynk, $redis) {
		redisClear();
		$asynk->createTask('AsynkTestTask', 'ok', []);
		$first = $asynk->getNextTask();
		// the processing lasts too long: the task is recovered (new attempt immediately), then reserved by another worker
		$redis->hSet('asynk_tasks', $first['id'], ['dateStart' => date('c', time() - 7200), 'dateUpdate' => date('c', time() - 7200)] + array_diff_key($first, ['_claim' => true]));
		$asynk->recoverTasks(60);
		$second = $asynk->getNextTask();
		// the first worker ends its processing: the task is not removed nor modified
		$asynk->invalidateFetchedTask($first, 'Failure');
		$asynk->removeFetchedTask($first);
		$task = redisTask($second['id']);
		return (($second['id'] === $first['id']) && ($second['attempts'] === 2) && ($task['status'] === 'processing') &&
		        ($redis->hGet('asynk_claims', $second['id']) === $second['_claim']));
	});
	check('A task reserved by another process can\'t be removed, retried or purged', function() use ($asynk, $redis) {
		redisClear();
		$asynk->createTask('AsynkTestTask', 'fail', []);
		$task = $asynk->getNextTask();
		$asynk->invalidateFetchedTask($task, 'Failure', false);
		// reservation by another process
		$redis->hSet('asynk_claims', $task['id'], time() . '-other');
		$blocked = [$asynk->removeTask($task['id']), $asynk->retryTask($task['id']), $asynk->purgeFailedTasks()];
		$redis->hDel('asynk_claims', $task['id']);
		return (($blocked === [false, null, 0]) && (redisTask($task['id'])['status'] === 'error') &&
		        ($asynk->removeTask($task['id']) === true) && ($redis->hGetAll('asynk_claims') === []));
	});
	check('recoverTasks() reads the tasks by batches, removes invalid tasks and doesn\'t repair recent tasks', function() use ($asynk, $redis) {
		redisClear();
		for ($i = 0; $i < 1200; $i++) {
			$taskId = sprintf('%.06F-lost%d', microtime(true), $i);
			$redis->hSet('asynk_tasks', $taskId, ['id' => $taskId, 'target' => 'AsynkTestTask', 'action' => 'ok', 'data' => [],
			                                      'status' => 'waiting', 'attempts' => 0, 'dateUpdate' => date('c', time() - 3600)]);
		}
		$redis->hSet('asynk_tasks', 'invalid', 'not a task');
		// recent task, not in the queue (being created by another process)
		$recentId = sprintf('%.06F-recent', microtime(true));
		$redis->hSet('asynk_tasks', $recentId, ['id' => $recentId, 'target' => 'AsynkTestTask', 'action' => 'ok', 'data' => [],
		                                        'status' => 'waiting', 'attempts' => 0, 'dateUpdate' => date('c')]);
		$count = $asynk->recoverTasks(60);
		return (($count === 1200) && ($redis->lLen('asynk') === 1200) && (redisTask('invalid') === null) &&
		        !in_array($recentId, redisList('asynk')) && ($asynk->recoverTasks(60) === 0));
	});
	check('The promotion of the delayed tasks stops if their identifiers can\'t be removed (invalid JSON)', function() use ($asynk, $redis, $socket) {
		redisClear();
		$raw = new \Redis();
		$raw->connect($socket);
		for ($i = 0; $i < 150; $i++)
			$raw->zAdd('asynk_delayed', time() - 10, "raw$i");
		$raw->close();
		resetDelayedCheck($asynk);
		$start = microtime(true);
		$task = $asynk->getNextTask();
		$redis->remove('asynk_delayed');
		return (($task === null) && ((microtime(true) - $start) < 2));
	});
	check('listTasks() returns the requested number of tasks, even if the end of a list contains other tasks', function() use ($asynk, $redis) {
		redisClear();
		for ($i = 0; $i < 5; $i++) {
			$asynk->createTask('AsynkTestTask', 'fail', [$i]);
			$asynk->invalidateFetchedTask($asynk->getNextTask(), 'Failure', false);
		}
		// identifiers of tasks which don't exist anymore, at the end of the failed list (the most recent ones)
		for ($i = 0; $i < 150; $i++)
			$redis->lPush('asynk_failed', sprintf('%.06F-gone%d', microtime(true), $i));
		$tasks = $asynk->listTasks('failed', 3);
		return ((count($tasks) === 3) && ($tasks[0]['data'] === [0]) && ($tasks[2]['data'] === [2]));
	});
	check('getStats(), listTasks() and getTask() put back in the queue the delayed tasks whose date is reached', function() use ($asynk, $redis) {
		redisClear();
		$asynk->createTask('AsynkTestTask', 'fail', []);
		$task = $asynk->getNextTask();
		$asynk->invalidateFetchedTask(['attempts' => 2] + $task, 'Failure');
		redisMakeDue($task['id']);
		$stats = $asynk->getStats();
		return (($stats === ['waiting' => 1, 'delayed' => 0, 'processing' => 0, 'failed' => 0]) &&
		        ($asynk->listTasks('waiting')[0]['id'] === $task['id']) && ($asynk->getTask($task['id'])['state'] === 'waiting') &&
		        ($asynk->retryTask($task['id']) === null));
	});
	check('A PHP error during the invalidation is logged, executeTask() returns false (no exception)', function() use ($redis) {
		redisClear();
		$asynk = asynkDao(['storage' => 'ndb', 'retries' => [60]], ['ndb' => $redis]);
		// invalid delay (float): TypeError in the invalidation
		(new \ReflectionProperty($asynk, '_retries'))->setValue($asynk, [1.0e20]);
		$asynk->createTask('AsynkTestTask', 'fail', []);
		return ($asynk->executeTask($asynk->getNextTask()) === false);
	});
	check('Redis: touch() updates the date of the task (it is not recovered); a task recovered by another process is not touched', function() use ($asynk, $redis) {
		redisClear();
		AsynkTestTask::$calls = [];
		$asynk->createTask('AsynkTestTask', 'touching', []);
		$task = $asynk->getNextTask();
		$old = date('c', time() - 7200);
		$redis->hSet('asynk_tasks', $task['id'], ['dateStart' => $old, 'dateUpdate' => $old] + array_diff_key($task, ['_claim' => true]));
		$ok = $asynk->executeTask($task);
		$recovered = $asynk->recoverTasks(60);
		$stored = redisTask($task['id']);
		// recovered task, reserved by another process
		$redis->hSet('asynk_claims', $task['id'], time() . '-other');
		$other = $asynk->touchFetchedTask($task);
		return ($ok && (AsynkTestTask::$calls === [['Temma\Asynk\Task', $task['id'], 1]]) && ($recovered === 0) &&
		        ($stored['dateStart'] === $old) && (strtotime($stored['dateUpdate']) >= (time() - 5)) && ($other === false) &&
		        (redisList('asynk_processing') === [$task['id']]));
	});
	check('reconnect(): the connection is opened again after a restart of the Redis server', function() use ($asynk, &$process, $redisServer, $socket, $tmpDir) {
		redisClear();
		$asynk->createTask('AsynkTestTask', 'ok', []);
		// the server is stopped: the commands fail
		proc_terminate($process);
		proc_close($process);
		for ($i = 0; ($i < 250) && file_exists($socket); $i++)
			usleep(20000);
		try {
			$asynk->getStats();
			return (false);
		} catch (\Exception $e) {
		}
		// the server is restarted: the connection is opened again by reconnect()
		$process = proc_open([$redisServer, '--port', '0', '--unixsocket', $socket, '--save', '', '--appendonly', 'no', '--dir', $tmpDir],
		                     [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
		for ($i = 0; $i < 250; $i++) {
			try {
				$ping = new \Redis();
				if (file_exists($socket) && $ping->connect($socket) && $ping->ping())
					break;
			} catch (\Exception $e) {
			}
			usleep(20000);
		}
		$asynk->reconnect();
		return ($asynk->getStats() === ['waiting' => 0, 'delayed' => 0, 'processing' => 0, 'failed' => 0]);
	});

	/* ********** REDIS STORAGE WITH XINETD ********** */
	print("\n" . TµAnsi::bold("Redis storage with xinetd transport\n"));
	// fake xinetd: Unix socket server which receives the task identifiers
	$xinetdPath = "$tmpDir/xinetd.sock";
	$xinetd = stream_socket_server("unix://$xinetdPath");
	/**
	 * Return the task identifiers received by the fake xinetd server.
	 * @return	array	List of identifiers.
	 */
	function xinetdIds() : array {
		global $xinetd;
		$ids = [];
		while (true) {
			$read = [$xinetd];
			$write = $except = null;
			if (!stream_select($read, $write, $except, 0, 200000))
				return ($ids);
			$conn = stream_socket_accept($xinetd);
			$ids[] = trim(stream_get_contents($conn));
			fclose($conn);
		}
	}
	$sock = \Temma\Datasources\Socket::factory("unix://$xinetdPath");
	$asynkXinetd = asynkDao(['storage' => 'ndb', 'transport' => 'sock', 'retries' => ['1h']], ['ndb' => $redis, 'sock' => $sock]);
	check('The identifier is sent to xinetd, which gets the task, reserves it and processes it', function() use ($asynkXinetd, $redis) {
		redisClear();
		$asynkXinetd->createTask('AsynkTestTask', 'ok', ['xinetd']);
		$ids = xinetdIds();
		$task = $asynkXinetd->getTaskFromId($ids[0] ?? '');
		if (count($ids) !== 1 || ($task['data'] ?? null) !== ['xinetd'] || !$asynkXinetd->isTaskReady($task))
			return (false);
		$reserved = $asynkXinetd->reserveTask($task);
		$again = $asynkXinetd->reserveTask($task);
		// a worker ignores the reserved task
		$fromWorker = $asynkXinetd->getNextTask();
		if ($reserved['attempts'] !== 1 || $again !== null || $fromWorker !== null || !$asynkXinetd->executeTask($reserved))
			return (false);
		$asynkXinetd->removeFetchedTask($reserved);
		return ($redis->lLen('asynk') === 0 && $redis->lLen('asynk_processing') === 0 && $redis->hGetAll('asynk_tasks') === [] &&
		        $redis->hGetAll('asynk_claims') === [] && $asynkXinetd->getTaskFromId('bad id') === null);
	});
	check('The crontab processes the tasks not processed by xinetd, and the delayed tasks; xinetd ignores a delayed task', function() use ($asynkXinetd, $redis) {
		redisClear();
		$asynkXinetd->createTask('AsynkTestTask', 'fail', []);
		$id = xinetdIds()[0];
		// xinetd didn't process the task: the crontab fetches it, then xinetd can't reserve it
		$task = $asynkXinetd->getNextTask();
		if (($task['id'] ?? null) !== $id || $asynkXinetd->reserveTask($asynkXinetd->getTaskFromId($id)) !== null)
			return (false);
		// failure: new attempt in 1 hour; xinetd ignores the delayed task
		$asynkXinetd->executeTask($task);
		if ($asynkXinetd->isTaskReady($asynkXinetd->getTaskFromId($id)) || $asynkXinetd->reserveTask($asynkXinetd->getTaskFromId($id)) !== null)
			return (false);
		// the crontab processes the delayed task when its date is reached
		redisMakeDue($id);
		resetDelayedCheck($asynkXinetd);
		$task = $asynkXinetd->getNextTask();
		$asynkXinetd->invalidateFetchedTask($task, 'Failure');
		$stats = $asynkXinetd->getStats();
		// retryTask() notifies xinetd
		$retried = $asynkXinetd->retryTask($id);
		$ids = xinetdIds();
		return (($task['id'] ?? null) === $id && $task['attempts'] === 2 && $stats === ['waiting' => 0, 'delayed' => 0, 'processing' => 0, 'failed' => 1] &&
		        $retried && $ids === [$id]);
	});
	check('createTask() and retryTask() succeed even if xinetd is not reachable (the task will be processed by the crontab)', function() use ($redis) {
		redisClear();
		$sock = \Temma\Datasources\Socket::factory('unix:///nonexistent/xinetd.sock');
		$asynk = asynkDao(['storage' => 'ndb', 'transport' => 'sock'], ['ndb' => $redis, 'sock' => $sock]);
		$asynk->createTask('AsynkTestTask', 'fail', []);
		if ($redis->lLen('asynk') !== 1)
			return (false);
		$asynk->executeTask($asynk->getNextTask());
		$failedId = redisList('asynk_failed')[0];
		return (($asynk->retryTask($failedId) === $failedId) && ($redis->lLen('asynk') === 1));
	});
	check('A task reserved by xinetd is listed and counted only once, in the "processing" state', function() use ($asynkXinetd, $redis) {
		redisClear();
		$asynkXinetd->createTask('AsynkTestTask', 'ok', []);
		$id = xinetdIds()[0];
		$reserved = $asynkXinetd->reserveTask($asynkXinetd->getTaskFromId($id));
		$all = $asynkXinetd->listTasks();
		$waiting = $asynkXinetd->listTasks('waiting');
		$stats = $asynkXinetd->getStats();
		$asynkXinetd->removeFetchedTask($reserved);
		return ((count($all) === 1) && ($all[0]['state'] === 'processing') && ($waiting === []) && ($redis->lLen('asynk') === 0) &&
		        ($stats === ['waiting' => 0, 'delayed' => 0, 'processing' => 1, 'failed' => 0]));
	});

	if (extension_loaded('pcntl')) {
		check('Several worker processes process each task exactly once (Redis)', function() use ($asynk, $socket, $tmpDir) {
			redisClear();
			AsynkTestTask::$recordFile = "$tmpDir/record.txt";
			touch(AsynkTestTask::$recordFile);
			for ($i = 1; $i <= 400; $i++)
				$asynk->createTask('AsynkTestTask', 'record', [$i]);
			$success = runWorkers(fn() => asynkDao(['storage' => 'ndb', 'retries' => ['1m']], ['ndb' => \Temma\Datasources\Redis::factory("redis-sock://$socket")]), 6);
			$numbers = array_map('intval', file(AsynkTestTask::$recordFile, FILE_IGNORE_NEW_LINES));
			sort($numbers);
			return ($success && ($numbers === range(1, 400)) && ($asynk->getStats() === ['waiting' => 0, 'delayed' => 0, 'processing' => 0, 'failed' => 0]));
		});
	}

	/* ********** COMMANDS ********** */
	print("\n" . TµAnsi::bold("Asynk xinetd script, worker and AsynkManager command (bin/comma)\n"));
	$commandConfig = [
		'application' => [
			'dataSources' => [
				'ndb'  => "redis-sock://$socket",
				'sock' => "unix://$xinetdPath",
			],
			'logFile'     => "$tmpDir/temma.log",
		],
		'loglevels' => 'INFO',
		'x-asynk'   => [
			'storage' => 'ndb',
			'retries' => ['1h'],
		],
	];
	file_put_contents("$tmpDir/temma.php", '<?php return ' . var_export($commandConfig, true) . ';');
	// the log file must exist (it is never created by the command line)
	touch("$tmpDir/temma.log");
	$commandConfig['x-asynk']['transport'] = 'sock';
	file_put_contents("$tmpDir/temma-xinetd.php", '<?php return ' . var_export($commandConfig, true) . ';');
	mkdir("$tmpDir/inc");
	file_put_contents("$tmpDir/inc/AsynkCommandTask.php", '<?php
		class AsynkCommandTask {
			public function write(string $text) { file_put_contents(' . var_export("$tmpDir/output.txt", true) . ', $text, FILE_APPEND); }
			public function fail() { throw new \Exception("Command failure \e]0;title\x07 \e[1A"); }
			public function noisy() {
				// the standard input is not the network connection anymore (the client sends data after the identifier)
				sleep(1);
				file_put_contents(' . var_export("$tmpDir/input.txt", true) . ', file_get_contents("php://stdin"));
				print("task output");
				trigger_error("Task warning", E_USER_WARNING);
				file_put_contents("php://stderr", "error output");
				error_log("error log");
				passthru("echo command output; echo command error >&2");
			}
			public function slow(string $text) {
				file_put_contents(' . var_export("$tmpDir/output.txt", true) . ', "start-$text ", FILE_APPEND);
				sleep(2);
				file_put_contents(' . var_export("$tmpDir/output.txt", true) . ', "end-$text ", FILE_APPEND);
			}
		}
	');
	/**
	 * Execute a command with bin/comma.
	 * @param	string	...$args	Arguments.
	 * @return	string	The output of the command, without ANSI color sequences.
	 */
	function comma(string ...$args) : string {
		global $tmpDir;
		$command = escapeshellarg(__DIR__ . '/../bin/comma') . ' nostderr ' . escapeshellarg("conf=$tmpDir/temma.php") . ' ' .
		           escapeshellarg("inc=$tmpDir/inc") . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
		return (preg_replace('/\e\[[0-9;]*m/', '', (string)shell_exec($command)));
	}
	/**
	 * Execute a command with bin/comma, with a given configuration.
	 * @param	array	$config		Configuration.
	 * @param	string	...$args	Arguments.
	 * @return	array	The output of the command (standard and error outputs) and its exit code.
	 */
	function commaWithConfig(array $config, string ...$args) : array {
		global $tmpDir;
		file_put_contents("$tmpDir/temma-custom.php", '<?php return ' . var_export($config, true) . ';');
		// all the PHP errors are displayed (deprecations included)
		$command = array_merge(['php', '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', __DIR__ . '/../bin/comma', 'nostderr',
		                        "conf=$tmpDir/temma-custom.php", "inc=$tmpDir/inc"], $args);
		$process = proc_open($command, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
		$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		return ([$output, proc_close($process)]);
	}
	/**
	 * Execute the xinetd script with bin/comma.
	 * @param	string	$input		Data sent on the standard input.
	 * @param	string	$configFile	(optional) Name of the configuration file.
	 * @return	int	The exit code.
	 */
	function inetd(string $input, string $configFile='temma-xinetd.php') : int {
		global $tmpDir;
		$command = escapeshellarg(__DIR__ . '/../bin/comma') . ' nostderr ' . escapeshellarg("conf=$tmpDir/$configFile") . ' ' .
		           escapeshellarg("inc=$tmpDir/inc") . " 'Asynk\Inetd' > /dev/null 2>&1";
		$process = proc_open($command, [['pipe', 'r']], $pipes);
		fwrite($pipes[0], $input);
		fclose($pipes[0]);
		return (proc_close($process));
	}
	check('The xinetd script processes a waiting task, and ignores unknown, invalid or delayed tasks', function() use ($asynkXinetd, $tmpDir) {
		redisClear();
		@unlink("$tmpDir/output.txt");
		$asynkXinetd->createTask('AsynkCommandTask', 'write', ['xinetd']);
		$id = xinetdIds()[0];
		$codes = [inetd("$id\r\n"), inetd("$id\n"), inetd("1764150000.123456-unknown\n"), inetd("bad id\n"), inetd('')];
		// delayed task
		$asynkXinetd->createTask('AsynkCommandTask', 'fail', []);
		$failId = xinetdIds()[0];
		$codes[] = inetd($failId);
		$codes[] = inetd($failId);
		return ($codes === [0, 0, 0, 0, 0, 1, 0] && file_get_contents("$tmpDir/output.txt") === 'xinetd' &&
		        $asynkXinetd->getTask($failId)['state'] === 'delayed' && $asynkXinetd->getTask($failId)['attempts'] === 1 &&
		        $asynkXinetd->getStats() === ['waiting' => 0, 'delayed' => 1, 'processing' => 0, 'failed' => 0]);
	});
	check('The xinetd script processes the tasks of an SQL storage', function() use ($tmpDir, $xinetdPath) {
		if (!extension_loaded('pdo_sqlite')) {
			print(TµAnsi::color('yellow', '   pdo_sqlite extension not loaded, skipped.') . "\n");
			return (true);
		}
		@unlink("$tmpDir/output.txt");
		// SQLite database in a file, shared with the xinetd script
		$dbFile = "$tmpDir/tasks.sq3";
		$db = \Temma\Datasources\Sql::factory("sqlite:$dbFile");
		$db->exec('CREATE TABLE Task (id INTEGER PRIMARY KEY AUTOINCREMENT, dateCreation TEXT, dateUpdate TEXT, status TEXT NOT NULL DEFAULT \'waiting\',
				token TEXT, target TEXT NOT NULL, action TEXT NOT NULL, data TEXT, attempts INTEGER NOT NULL DEFAULT 0,
				dateNextAttempt TEXT, error TEXT)');
		file_put_contents("$tmpDir/temma-sql.php", '<?php return ' . var_export([
			'application' => [
				'dataSources' => [
					'db'   => "sqlite:$dbFile",
					'sock' => "unix://$xinetdPath",
				],
				'logFile'     => "$tmpDir/temma.log",
			],
			'loglevels' => 'ERROR',
			'x-asynk'   => [
				'storage'   => 'db',
				'transport' => 'sock',
				'retries'   => ['1h'],
			],
		], true) . ';');
		$sock = \Temma\Datasources\Socket::factory("unix://$xinetdPath");
		$asynk = asynkDao(['storage' => 'db', 'transport' => 'sock', 'retries' => ['1h']], ['db' => $db, 'sock' => $sock]);
		$asynk->createTask('AsynkCommandTask', 'write', ['sql']);
		$asynk->createTask('AsynkCommandTask', 'fail', []);
		$ids = xinetdIds();
		$codes = [inetd("{$ids[0]}\n", 'temma-sql.php'), inetd("{$ids[0]}\n", 'temma-sql.php'), inetd("{$ids[1]}\n", 'temma-sql.php'),
		          inetd("{$ids[1]}\n", 'temma-sql.php'), inetd("abc\n", 'temma-sql.php')];
		$failed = $asynk->getTask($ids[1]);
		return (($codes === [0, 0, 1, 0, 0]) && (file_get_contents("$tmpDir/output.txt") === 'sql') && ($asynk->getTask($ids[0]) === null) &&
		        ($failed['state'] === 'delayed') && ($failed['attempts'] === 1));
	});
	check('AsynkManager/stats and AsynkManager/list', function() use ($asynk, $tmpDir) {
		redisClear();
		@unlink("$tmpDir/output.txt");
		$asynk->createTask('AsynkCommandTask', 'write', ['first']);
		$asynk->createTask('AsynkCommandTask', 'fail', []);
		$asynk->createTask('AsynkCommandTask', 'write', ['second']);
		$stats = comma('AsynkManager/stats');
		$list = comma('AsynkManager/list');
		return (preg_match('/waiting\s+3\n/', $stats) && preg_match('/failed\s+0\n/', $stats) &&
		        substr_count($list, 'AsynkCommandTask::') === 3 && str_contains($list, ' waiting '));
	});
	check('The worker (crontab mode) processes the tasks; the failed task is delayed; the messages are written in the log file', function() use ($tmpDir) {
		comma('Asynk\Worker/crontab');
		$stats = comma('AsynkManager/stats');
		$list = comma('AsynkManager/list', 'delayed');
		// the messages are written in the log file, without terminal control sequences
		$log = (string)@file_get_contents("$tmpDir/temma.log");
		return (file_get_contents("$tmpDir/output.txt") === 'firstsecond' && preg_match('/delayed\s+1\n/', $stats) &&
		        str_contains($list, 'AsynkCommandTask::fail() attempts: 1 next attempt: ') &&
		        str_contains($log, "Task 'AsynkCommandTask::fail()' failed. Exception: Command failure ") && !str_contains($log, "\e"));
	});
	check('AsynkManager/show (without terminal control sequences), retry, remove, purge and recover', function() use ($asynk) {
		$id = $asynk->listTasks('delayed')[0]['id'];
		$show = comma('AsynkManager/show', $id);
		if (!str_contains($show, "Identifier        $id") || !str_contains($show, "Last error        Exception: Command failure\n") ||
		    str_contains($show, "\e") || str_contains($show, "\x07") || !str_contains($show, 'Next attempt') || !str_contains($show, 'Attempts          1'))
			return (false);
		if (comma('AsynkManager/retry', $id) !== "Task put back in the queue.\n" || comma('AsynkManager/retry', $id) !== "Task '$id' not found, or neither failed nor delayed.\n")
			return (false);
		if (comma('AsynkManager/remove', $id) !== "Task removed.\n" || comma('AsynkManager/show', $id) !== "Unknown task '$id'.\n" ||
		    comma('AsynkManager/show', "bad\e[2J\x07id") !== "Unknown task 'bad?id'.\n")
			return (false);
		$asynk->createTask('AsynkCommandTask', 'fail', []);
		$asynk->invalidateFetchedTask($asynk->getNextTask(), 'Failure', false);
		return (comma('AsynkManager/retry', 'all') === "1 task(s) put back in the queue.\n" &&
		        comma('AsynkManager/purge') === "0 failed task(s) removed.\n" &&
		        comma('AsynkManager/recover') === "0 task(s) recovered.\n" &&
		        comma('AsynkManager/list', 'unknown') === "Unknown task state 'unknown'.\n");
	});
	check('AsynkManager: invalid values are refused; a task being processed can\'t be removed; multi-line errors are indented', function() use ($asynk, $redis) {
		redisClear();
		$asynk->createTask('AsynkCommandTask', 'fail', []);
		$asynk->invalidateFetchedTask($asynk->getNextTask(), "First line\nState             waiting\n\u{061C}\u{00AD}end", false);
		$failedId = redisList('asynk_failed')[0];
		$show = comma('AsynkManager/show', $failedId);
		$asynk->createTask('AsynkCommandTask', 'write', ['x']);
		$task = $asynk->getNextTask();
		return ((comma('AsynkManager/recover', '--minutes=0') === "The number of minutes must be an integer greater than 0.\n") &&
		        (comma('AsynkManager/recover', '--minutes=abc') === "The number of minutes must be an integer greater than 0.\n") &&
		        (comma('AsynkManager/list', '--limit=0') === "The limit must be an integer greater than 0.\n") &&
		        (comma('AsynkManager/list', '--limit=2.5') === "The limit must be an integer greater than 0.\n") &&
		        (comma('AsynkManager/recover', '--minutes') === "The number of minutes must be an integer greater than 0.\n") &&
		        (comma('AsynkManager/show', '--id') === "A task identifier is required.\n") &&
		        (comma('AsynkManager/show') === "A task identifier is required.\n") &&
		        (comma('AsynkManager/remove') === "A task identifier is required.\n") &&
		        (comma('AsynkManager/retry', '--id') === "A task identifier is required.\n") &&
		        (comma('AsynkManager/remove', '--id') === "A task identifier is required.\n") &&
		        (comma('AsynkManager/list', '--state') === "A task state is required.\n") &&
		        (comma('AsynkManager/remove', $task['id']) === "Unknown task '{$task['id']}', or task being processed.\n") &&
		        str_contains($show, "Last error        First line\n                  State             waiting\n                  ??end\n"));
	});
	check('The xinetd script stops reading the identifier after 5 seconds, even if the client sends data slowly', function() use ($tmpDir) {
		$command = [__DIR__ . '/../bin/comma', 'nostderr', "conf=$tmpDir/temma-xinetd.php", "inc=$tmpDir/inc", 'Asynk\Inetd'];
		$process = proc_open($command, [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
		$start = microtime(true);
		while ((microtime(true) - $start) < 9) {
			if (!proc_get_status($process)['running'])
				break;
			@fwrite($pipes[0], '1');
			usleep(500000);
		}
		$duration = microtime(true) - $start;
		@fclose($pipes[0]);
		proc_close($process);
		return (($duration > 4) && ($duration < 8));
	});
	check('The worker (daemon mode) stops after a SIGTERM signal', function() use ($asynk, $tmpDir) {
		if (!extension_loaded('pcntl')) {
			print(TµAnsi::color('yellow', '   pcntl extension not loaded, skipped.') . "\n");
			return (true);
		}
		redisClear();
		@unlink("$tmpDir/output.txt");
		// a task tells when the worker is in its loop (its signal handlers are installed)
		$asynk->createTask('AsynkCommandTask', 'write', ['ready']);
		$command = [__DIR__ . '/../bin/comma', 'nostderr', "conf=$tmpDir/temma.php", "inc=$tmpDir/inc", 'Asynk\Worker'];
		$process = proc_open($command, [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
		$start = microtime(true);
		while (((string)@file_get_contents("$tmpDir/output.txt") !== 'ready') && ((microtime(true) - $start) < 10))
			usleep(50000);
		usleep(200000);
		proc_terminate($process, 15);
		$start = microtime(true);
		while (proc_get_status($process)['running'] && ((microtime(true) - $start) < 5))
			usleep(100000);
		$running = proc_get_status($process)['running'];
		if ($running)
			proc_terminate($process, 9);
		proc_close($process);
		return (!$running && str_contains((string)file_get_contents("$tmpDir/temma.log"), 'Asynk worker stopped by a signal.'));
	});
	check('A SIGTERM signal received during a task: the task ends and is removed, the next task is not processed', function() use ($asynk, $redis, $tmpDir) {
		if (!extension_loaded('pcntl')) {
			print(TµAnsi::color('yellow', '   pcntl extension not loaded, skipped.') . "\n");
			return (true);
		}
		redisClear();
		@unlink("$tmpDir/output.txt");
		$asynk->createTask('AsynkCommandTask', 'slow', ['a']);
		$asynk->createTask('AsynkCommandTask', 'slow', ['b']);
		$command = [__DIR__ . '/../bin/comma', 'nostderr', "conf=$tmpDir/temma.php", "inc=$tmpDir/inc", 'Asynk\Worker'];
		$process = proc_open($command, [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
		// wait for the start of the first task
		$start = microtime(true);
		while (!str_contains((string)@file_get_contents("$tmpDir/output.txt"), 'start-a') && ((microtime(true) - $start) < 10))
			usleep(50000);
		proc_terminate($process, 15);
		while (proc_get_status($process)['running'] && ((microtime(true) - $start) < 15))
			usleep(100000);
		$running = proc_get_status($process)['running'];
		if ($running)
			proc_terminate($process, 9);
		proc_close($process);
		return (!$running && ((string)@file_get_contents("$tmpDir/output.txt") === 'start-a end-a ') &&
		        ($redis->lLen('asynk') === 1) && ($redis->lLen('asynk_processing') === 0) && (count($asynk->listTasks('waiting')) === 1));
	});
	check('The xinetd script sends nothing to the network client (output of the task, PHP warnings, error output, external commands) and the task can\'t read from it', function() use ($asynkXinetd, $tmpDir) {
		redisClear();
		$asynkXinetd->createTask('AsynkCommandTask', 'noisy', []);
		$id = xinetdIds()[0];
		// PHP errors displayed by the PHP configuration: the script disables their display
		$command = ['php', '-d', 'display_errors=stderr', '-d', 'log_errors=1', __DIR__ . '/../bin/comma', 'nostderr',
		            "conf=$tmpDir/temma-xinetd.php", "inc=$tmpDir/inc", 'Asynk\Inetd'];
		$process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
		fwrite($pipes[0], "$id\n");
		usleep(300000);
		// (the write may fail: the script has closed its standard input)
		@fwrite($pipes[0], 'data sent after the identifier');
		fclose($pipes[0]);
		$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$code = proc_close($process);
		return (($output === '') && ($code === 0) && !xinetdIds() && (@file_get_contents("$tmpDir/input.txt") === ''));
	});
	check('The xinetd script with a "php://stderr" log file and a closed connection: the failed task is planned again', function() use ($asynkXinetd, $commandConfig, $tmpDir) {
		redisClear();
		$config = $commandConfig;
		$config['application']['logFile'] = 'php://stderr';
		file_put_contents("$tmpDir/temma-xinetd-stderr.php", '<?php return ' . var_export($config, true) . ';');
		$asynkXinetd->createTask('AsynkCommandTask', 'fail', []);
		$id = xinetdIds()[0];
		$command = [__DIR__ . '/../bin/comma', 'nostderr', "conf=$tmpDir/temma-xinetd-stderr.php", "inc=$tmpDir/inc", 'Asynk\Inetd'];
		$process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
		// the client sends the identifier and closes the connection
		fclose($pipes[1]);
		fclose($pipes[2]);
		fwrite($pipes[0], "$id\n");
		fclose($pipes[0]);
		proc_close($process);
		return (!$asynkXinetd->listTasks('processing') && (count($asynkXinetd->listTasks('delayed')) === 1));
	});
	check('The command line never creates the log file, and never writes into a symbolic link', function() use ($commandConfig, $tmpDir) {
		$config = $commandConfig;
		$config['loglevels'] = 'DEBUG';
		// missing file: not created
		$config['application']['logFile'] = "$tmpDir/missing.log";
		commaWithConfig($config, 'AsynkManager/stats');
		if (file_exists("$tmpDir/missing.log"))
			return (false);
		// symbolic link: not used
		file_put_contents("$tmpDir/target.log", '');
		symlink("$tmpDir/target.log", "$tmpDir/link.log");
		$config['application']['logFile'] = "$tmpDir/link.log";
		commaWithConfig($config, 'AsynkManager/stats');
		if (file_get_contents("$tmpDir/target.log") !== '')
			return (false);
		// existing file: used
		$config['application']['logFile'] = "$tmpDir/target.log";
		commaWithConfig($config, 'AsynkManager/stats');
		return (file_get_contents("$tmpDir/target.log") !== '');
	});
	check('A "php://" log file is not prefixed with the path of the application; php://stderr is not used twice', function() use ($commandConfig, $tmpDir) {
		$config = $commandConfig;
		$config['loglevels'] = 'DEBUG';
		$config['application']['logFile'] = 'php://stdout';
		[$output, $code] = commaWithConfig($config, 'AsynkManager/stats');
		if (($code !== 0) || !str_contains($output, 'DEBUG -Temma/') || str_contains($output, 'Deprecated'))
			return (false);
		$config['application']['logFile'] = 'php://stderr';
		[$output, $code] = commaWithConfig($config, 'AsynkManager/stats');
		if (($code !== 0) || !str_contains($output, 'DEBUG -Temma/') || str_contains($output, 'Deprecated'))
			return (false);
		// without "nostderr", the messages are already written on the error output: php://stderr is not used a second time
		file_put_contents("$tmpDir/temma-custom.php", '<?php return ' . var_export($config, true) . ';');
		$process = proc_open([__DIR__ . '/../bin/comma', "conf=$tmpDir/temma-custom.php", "inc=$tmpDir/inc", 'AsynkManager/stats'],
		                     [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['pipe', 'w']], $pipes);
		$errorOutput = stream_get_contents($pipes[2]);
		fclose($pipes[2]);
		proc_close($process);
		$lines = array_filter(explode("\n", $errorOutput), fn($line) => str_contains($line, ' DEBUG '));
		return ($lines && (count($lines) === count(array_unique(array_map(fn($line) => preg_replace('/^\S+ \[\w+\] /', '', $line), $lines)))));
	});
	check('An invalid log manager or "loopDelay" configuration makes the command fail with an error message', function() use ($commandConfig, $tmpDir) {
		$config = $commandConfig;
		$config['application']['logManager'] = 'UnknownLogManager';
		[$output, $code] = commaWithConfig($config, 'AsynkManager/stats');
		if (($code !== 1) || !str_contains($output, "Log manager 'UnknownLogManager' doesn't exist.") || str_contains($output, 'Fatal error') ||
		    !str_contains((string)file_get_contents("$tmpDir/temma.log"), "Log manager 'UnknownLogManager' doesn't exist."))
			return (false);
		// class which exists but is not a log manager
		$config['application']['logManager'] = 'AsynkCommandTask';
		[$output, $code] = commaWithConfig($config, 'AsynkManager/stats');
		if (($code !== 1) || str_contains($output, 'Fatal error') ||
		    !str_contains((string)file_get_contents("$tmpDir/temma.log"), "Log manager 'AsynkCommandTask' doesn't implement the \\Temma\\Web\\LogManager interface."))
			return (false);
		$config = $commandConfig;
		$config['x-asynk']['loopDelay'] = '5m';
		[$output, $code] = commaWithConfig($config, 'Asynk\Worker', 'crontab');
		return (($code !== 0) && str_contains((string)file_get_contents("$tmpDir/temma.log"), "Invalid Asynk 'loopDelay' configuration."));
	});
}

// summary
print("\n");
if ($failed) {
	print(TµAnsi::color('red', "$failed test(s) failed out of $count.") . "\n");
	exit(1);
}
print(TµAnsi::color('green', "All tests passed ($count).") . "\n");

