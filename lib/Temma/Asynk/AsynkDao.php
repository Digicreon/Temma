<?php

/**
 * AsynkDao
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2023-2026, Amaury Bouchard
 */

namespace Temma\Asynk;

use \Temma\Base\Log as TµLog;
use \Temma\Exceptions\Framework as TµFrameworkException;
use \Temma\Exceptions\Application as TµApplicationException;

/**
 * DAO for asynchronous processings.
 *
 * The task processing methods (creation, fetching, execution, invalidation) are used by the Asynk objects and
 * scripts. The task management methods (getStats(), listTasks(), getTask(), retryTask(), retryFailedTasks(),
 * removeTask(), purgeFailedTasks(), recoverTasks()) can be used by the application, and are used by the
 * AsynkManager command.
 *
 * Tasks have four possible states:
 * - "waiting": the task is waiting to be processed;
 * - "delayed": the processing of the task has failed, a new attempt is planned (see the "retries" configuration);
 * - "processing": the task is being processed;
 * - "failed": the processing of the task has failed, and no new attempt is planned.
 *
 * During its processing, a task can tell that it is still running, so it is not given to another worker: a
 * \Temma\Asynk\Task object is available in the loader under the "__asynkCurrentTask" key (see
 * \Temma\Asynk\Task::touch()). The "ttr" key of the "x-asynk" configuration sets the time to run of the Beanstalkd
 * jobs, and the duration during which an SQS message is hidden after a touch (DEFAULT_TTR seconds by default, from 1 to
 * MAX_TTR; an invalid value throws a \Temma\Exceptions\Framework exception).
 *
 * When retries are enabled, the number of attempts of a task is incremented each time its processing starts. So the
 * processings interrupted by a crash of the worker are counted as attempts.
 *
 * With a Redis storage (with or without xinetd transport), the tasks are stored in the "asynk_tasks" hash (task
 * identifier => task data), and their identifiers are stored in the "asynk" list (waiting tasks), the
 * "asynk_processing" list (tasks being processed), the "asynk_delayed" sorted set (delayed tasks, sorted by date of
 * next attempt) and the "asynk_failed" list (failed tasks). A task is reserved by a worker by creating its field in the
 * "asynk_claims" hash (atomic operation), so a task can't be processed twice even if its identifier is in a list
 * several times.
 */
class AsynkDao implements \Temma\Base\Loadable {
	/** Constant: Name of the Redis hash containing the tasks. */
	const REDIS_TASKS_HASH = 'asynk_tasks';
	/** Constant: Name of the Redis hash containing the reservations of the tasks. */
	const REDIS_CLAIMS_HASH = 'asynk_claims';
	/** Constant: Name of the Redis list of waiting tasks. */
	const REDIS_QUEUE_NAME = 'asynk';
	/** Constant: Name of the Redis list of tasks being processed. */
	const REDIS_PROCESSING_QUEUE_NAME = 'asynk_processing';
	/** Constant: Name of the Redis sorted set of delayed tasks (waiting for a new attempt), sorted by date of next attempt. */
	const REDIS_DELAYED_QUEUE_NAME = 'asynk_delayed';
	/** Constant: Name of the Redis list of failed tasks. */
	const REDIS_FAILED_QUEUE_NAME = 'asynk_failed';
	/** Constant: Minimal duration between two checks of the Redis delayed tasks, in seconds. */
	const REDIS_DELAYED_CHECK_INTERVAL = 10;
	/** Constant: Size of the batches of Redis delayed tasks put back in the queue (all the ready tasks are put back). */
	const REDIS_DELAYED_CHECK_LIMIT = 100;
	/** Constant: Number of Redis tasks read at once by recoverTasks(). */
	const REDIS_RECOVER_BATCH_SIZE = 500;
	/** Constant: Minimal age of the Redis tasks whose lists are repaired by recoverTasks(), in seconds (a more recent task may be in transition). */
	const REDIS_RECOVER_MIN_AGE = 60;
	/** Constant: Default time to run of the Beanstalkd jobs (duration of a reservation) and duration of the visibility extensions of the SQS messages, in seconds. */
	const DEFAULT_TTR = 900;
	/** Constant: Maximum time to run, in seconds (limit of Beanstalkd). */
	const MAX_TTR = 4294967295;
	/** Constant: Delay of the copy of a Beanstalkd job created by retryTask() and retryFailedTasks(), before the removal of the original job, in seconds. */
	const BEANSTALK_RECREATE_DELAY = 3600;
	/** Constant: Default delays between attempts (used when the "retries" configuration is true). */
	const DEFAULT_RETRIES = ['1m', '2m', '15m', '1h', '4h', '12h', '1d', '2d'];
	/** Constant: Number of executions of an SQL query interrupted by a deadlock. */
	const SQL_DEADLOCK_ATTEMPTS = 3;
	/** Constant: Number of SQL tasks searched at once by a reservation. */
	const SQL_RESERVATION_CANDIDATES = 10;
	/** Constant: Maximum delay between two attempts, in seconds (limit of Beanstalkd). */
	const MAX_RETRY_DELAY = 4294967295;
	/** Constant: Maximum number of delays in the "retries" configuration (the number of attempts is stored in a TINYINT column). */
	const MAX_RETRIES = 100;
	/** Constant: Maximum size of the stored error messages, in bytes. */
	const MAX_ERROR_SIZE = 10000;
	/** Constant: Maximum size of the error messages written in the log, in characters. */
	const MAX_LOG_ERROR_SIZE = 1000;
	/** Constant: Error message of the tasks whose processing was interrupted. */
	const INTERRUPTED_ERROR = 'Processing interrupted (crashed worker?).';
	/** Constant: Task states. */
	const STATES = ['waiting', 'delayed', 'processing', 'failed'];
	/** Constant: transports using task notification. */
	const TRANSPORT_NOTIFY = [
		'Temma\Datasources\Socket',
	];
	/** Constant: message queue transport objects. */
	const TRANSPORT_QUEUES = [
		'Temma\Datasources\Sqs',
		'Temma\Datasources\Beanstalk',
	];
	/** Constant: storage allowed without transport. */
	const STORAGE_NO_TRANSPORT = [
		'Temma\Datasources\Sql',
		'Temma\Datasources\Redis',
	];
	/** Constant: storage allowed with "notified" transports. */
	const STORAGE_NOTIFIED_TRANSPORT = [
		'Temma\Datasources\Sql',
		'Temma\Datasources\Redis',
	];
	/** Constant: names of the fields of the SQL table (they can be renamed in the configuration). */
	const SQL_FIELDS = ['dateCreation', 'dateUpdate', 'status', 'token', 'target', 'action', 'data'];
	/** Constant: names of the fields of the SQL table used when retries are enabled. */
	const SQL_RETRY_FIELDS = ['attempts', 'dateNextAttempt', 'error'];
	/** Transport data source. */
	protected ?\Temma\Base\Datasource $_transport = null;
	/** Redis storage. */
	protected ?\Temma\Datasources\Redis $_redis = null;
	/** Transport class name. */
	protected ?string $_transportClass = null;
	/** Storage class name. */
	protected ?string $_storageClass = null;
	/** Loader. */
	protected \Temma\Base\Loader $_loader;
	/** SQL DAO. */
	protected ?\Temma\Dao\Dao $_dao = null;
	/** Delays between attempts, in seconds (null if retries are not enabled). */
	protected ?array $_retries = null;
	/** Time to run of the Beanstalkd jobs and duration of the visibility extensions of the SQS messages, in seconds. */
	protected int $_ttr = self::DEFAULT_TTR;
	/** Timestamp of the next check of the Redis delayed tasks. */
	protected int $_nextDelayedCheck = 0;

	/**
	 * Constructor.
	 * @param	\Temma\Base\Loader	$loader	Loader.
	 * @throws	\Temma\Exceptions\Framework	If the configuration is not valid.
	 */
	public function __construct(\Temma\Base\Loader $loader) {
		$this->_loader = $loader;
		// read configuration
		$storage = $loader->config->xtra('asynk', 'storage');
		$transport = $loader->config->xtra('asynk', 'transport');
		$storageObject = ($storage && isset($loader->dataSources[$storage])) ? $loader->dataSources[$storage] : null;
		$transportObject = ($transport && isset($loader->dataSources[$transport])) ? $loader->dataSources[$transport] : null;
		$storageClass = $storageObject ? get_class($storageObject) : null;
		$transportClass = $transportObject ? get_class($transportObject) : null;
		// checks
		if ((!$transport && in_array($storageClass, self::STORAGE_NO_TRANSPORT)) ||
		    (in_array($transportClass, self::TRANSPORT_NOTIFY) && in_array($storageClass, self::STORAGE_NOTIFIED_TRANSPORT)) ||
		    (in_array($transportClass, self::TRANSPORT_QUEUES) && !$storage)) {
			$this->_redis = ($storageObject instanceof \Temma\Datasources\Redis) ? $storageObject : null;
			$this->_transport = $transportObject;
			$this->_storageClass = $storageClass;
			$this->_transportClass = $transportClass;
		} else {
			throw new TµFrameworkException("Invalid storage '$storage' with '$transport' transport.", TµFrameworkException::CONFIG);
		}
		// delays between attempts
		$this->_retries = self::_parseRetries($loader->config->xtra('asynk', 'retries'));
		// time to run (Beanstalkd) and duration of the visibility extensions (SQS)
		$ttr = $loader->config->xtra('asynk', 'ttr', self::DEFAULT_TTR);
		if (is_string($ttr) && ctype_digit($ttr) && (mb_strlen($ttr, 'ascii') <= 10))
			$ttr = (int)$ttr;
		if (!is_int($ttr) || ($ttr < 1) || ($ttr > self::MAX_TTR))
			throw new TµFrameworkException("Invalid Asynk 'ttr' configuration.", TµFrameworkException::CONFIG);
		$this->_ttr = $ttr;
		// SQL DAO
		if ($storageClass == 'Temma\Datasources\Sql') {
			$daoClass = $loader->config->xtra('asynk', 'dao', '\Temma\Dao\Dao');
			$dbName = $loader->config->xtra('asynk', 'base');
			$tableName = $loader->config->xtra('asynk', 'table', 'Task');
			$idField = $loader->config->xtra('asynk', 'id', 'id');
			// list of fields: given only if some of them are renamed (otherwise, all the fields of the table are read)
			$fieldNames = ($this->_retries === null) ? self::SQL_FIELDS : array_merge(self::SQL_FIELDS, self::SQL_RETRY_FIELDS);
			$renamed = ($idField != 'id');
			$fields = [($renamed ? $idField : 0) => 'id'];
			foreach ($fieldNames as $fieldName) {
				$column = $loader->config->xtra('asynk', $fieldName);
				if ($column && ($column != $fieldName)) {
					$renamed = true;
					$fields[$column] = $fieldName;
				} else {
					$fields[] = $fieldName;
				}
			}
			$this->_dao = new $daoClass($storageObject, null, $tableName, $idField, $dbName, ($renamed ? $fields : null));
		}
	}

	/* ********** TASK CREATION AND PROCESSING ********** */
	/**
	 * Create a task.
	 * With an xinetd transport, if xinetd can't be reached, a WARN message is logged (the task will be processed by the
	 * crontab). If the task is created inside an SQL transaction, it should be created after the commit: otherwise,
	 * xinetd may not see it yet (it is then processed by the crontab).
	 * @param	string	$target	Name of the object to execute.
	 * @param	string	$action	Name of the method to execute.
	 * @param	array	$params	Parameters list.
	 * @throws	\Temma\Exceptions\Framework	If the configuration is incorrect.
	 * @throws	\Temma\Exceptions\Application	If the task can't be JSON-encoded (invalid UTF-8 characters, too deep parameters).
	 * @throws	\Exception	If the storage or the message queue can't be updated.
	 */
	public function createTask(string $target, string $action, array $params) : void {
		// check the task data (with a margin of depth, for the task data containing the parameters)
		if (json_encode([$target, $action, $params], JSON_UNESCAPED_UNICODE, 500) === false)
			throw new TµApplicationException("The Asynk task '" . mb_scrub("$target::$action()", 'UTF-8') . "' can't be JSON-encoded.", TµApplicationException::BAD_PARAM);
		// storage
		$taskId = null;
		if ($this->_dao) {
			// MySQL storage (with or without transport)
			$taskId = $this->_storeTaskSql($target, $action, $params);
		} else if ($this->_redis) {
			// Redis storage (with or without transport)
			$taskId = $this->_storeTaskRedis($target, $action, $params);
		} else if (!in_array($this->_transportClass, self::TRANSPORT_QUEUES)) {
			throw new TµFrameworkException("Unknown Asynk storage '{$this->_storageClass}'.", TµFrameworkException::CONFIG);
		}
		// transport
		if (!$this->_transport) {
			// crontab or workers
			return;
		}
		if (in_array($this->_transportClass, self::TRANSPORT_NOTIFY)) {
			// (x)inetd (if xinetd can't be reached, the task will be processed by the crontab)
			$this->_notifyTask($taskId);
		} else if (in_array($this->_transportClass, self::TRANSPORT_QUEUES)) {
			// SQS or Beanstalk
			$this->_transportQueue($target, $action, $params);
		} else {
			throw new TµFrameworkException("Unknown Asynk transport '{$this->_transportClass}'.", TµFrameworkException::CONFIG);
		}
	}
	/**
	 * Return a task from its identifier, whatever its state (MySQL and Redis storages).
	 * Used with an xinetd transport: the task must then be reserved with reserveTask() before being processed.
	 * @param	int|string	$taskId	Task identifier.
	 * @return	?array	Associative array (with decoded parameters in the "data" key), or null if the task doesn't exist.
	 * @throws	\Exception	If the storage can't be read.
	 */
	public function getTaskFromId(int|string $taskId) : ?array {
		if (!$this->_isValidTaskId($taskId))
			return (null);
		// MySQL storage
		if ($this->_dao) {
			$task = $this->_dao->get($taskId);
			if (!$task)
				return (null);
			if (is_string($task['data'] ?? null))
				$task['data'] = json_decode($task['data'], true);
			return ($task);
		}
		// Redis storage
		if (!$this->_redis)
			return (null);
		$task = $this->_redis->hGet(self::REDIS_TASKS_HASH, (string)$taskId);
		return (is_array($task) ? $task : null);
	}
	/**
	 * Tell if a task (returned by getTaskFromId()) can be processed now: it is waiting, and the date of its next attempt
	 * (if any) is reached.
	 * @param	array	$task	Task data.
	 * @return	bool	True if the task can be processed.
	 */
	public function isTaskReady(array $task) : bool {
		if (($task['status'] ?? null) != 'waiting')
			return (false);
		$dateNextAttempt = $task['dateNextAttempt'] ?? null;
		if (!$dateNextAttempt)
			return (true);
		// MySQL storage: dates of next attempt are stored in UTC, and are not used if retries are disabled
		if ($this->_dao)
			return (($this->_retries === null) || ($dateNextAttempt <= gmdate('Y-m-d H:i:s')));
		return (strtotime($dateNextAttempt) <= time());
	}
	/**
	 * Reserve a task returned by getTaskFromId(), and start its processing (atomic operation: a task can be reserved
	 * only once). The task must be ready (see isTaskReady()).
	 * @param	array	$task	Task data.
	 * @return	?array	The updated task data, or null if the task was not ready or was reserved by another process.
	 * @throws	\Exception	If the storage can't be read or updated.
	 */
	public function reserveTask(array $task) : ?array {
		if (!isset($task['id']))
			return (null);
		// MySQL storage
		if ($this->_dao)
			return ($this->_reserveSqlTask($task['id']));
		// Redis storage: the identifier is added to the processing list before the reservation, so the task can't be
		// lost; then it is removed from the waiting list (a worker which fetched it in the meantime sees that the
		// task is reserved)
		if (!$this->_redis)
			return (null);
		$taskId = (string)$task['id'];
		$this->_redis->lPush(self::REDIS_PROCESSING_QUEUE_NAME, $taskId);
		$task = $this->_reserveRedisTask($taskId);
		if (!$task) {
			$this->_redis->lRem(self::REDIS_PROCESSING_QUEUE_NAME, 1, $taskId);
			return (null);
		}
		$this->_redis->lRem(self::REDIS_QUEUE_NAME, 1, $taskId);
		return ($task);
	}
	/**
	 * Returns the next task to process.
	 * For a Beanstalkd transport, the function waits for a message for 20 seconds at most (the task is returned as soon
	 * as it is available); for an SQS transport, it waits for the long polling duration defined in the DSN (20 seconds
	 * at most).
	 * With message queues and retries enabled, the messages received too many times (because their processing was
	 * interrupted by a crash of the worker, or because an SQS message comes back after its last failure) are put aside
	 * without being processed (an ERROR message is logged the first time, an INFO message afterwards).
	 * Invalid messages are put aside too.
	 * @return	?array	Associative array or null.
	 * @throws	\Exception	If the storage or the message queue can't be read.
	 */
	public function getNextTask() : ?array {
		// Beanstalkd or SQS transport
		if (in_array($this->_transportClass, self::TRANSPORT_QUEUES))
			return ($this->_getNextQueueTask());
		// MySQL storage
		if ($this->_dao)
			return ($this->_reserveSqlTask());
		// Redis storage
		if (!$this->_redis)
			return (null);
		// put back in the queue the delayed tasks whose new attempt date is reached
		$this->_promoteRedisDelayedTasks();
		// fetch the identifiers until a task can be reserved
		while (true) {
			$taskId = $this->_redis->rPopLPush(self::REDIS_QUEUE_NAME, self::REDIS_PROCESSING_QUEUE_NAME);
			if ($taskId === null)
				return (null);
			if (!is_string($taskId)) {
				// invalid element (not a task identifier): removed from the processing list
				TµLog::log('Temma/Asynk', 'WARN', 'Invalid element in the Redis queue, removed: ' . json_encode($taskId, JSON_UNESCAPED_UNICODE));
				$this->_redis->lRem(self::REDIS_PROCESSING_QUEUE_NAME, 1, $taskId);
				continue;
			}
			$task = $this->_reserveRedisTask($taskId);
			if ($task)
				return ($task);
			// the task was reserved by another process (xinetd), is delayed or doesn't exist anymore
			$this->_redis->lRem(self::REDIS_PROCESSING_QUEUE_NAME, 1, $taskId);
		}
	}
	/**
	 * Execute a task fetched with getNextTask() or reserveTask().
	 * If the processing fails, an ERROR message is logged and the task is invalidated (see invalidateFetchedTask()).
	 * New attempts are not planned if the failure comes from a PHP error (\Error) or if the target object or method
	 * doesn't exist. The task is not removed when the processing is successful.
	 * If the invalidation throws an exception, an ERROR message is logged.
	 * The target is fetched from the loader, and its method is called with the parameters of the task: being able to
	 * write tasks in the storage or in the message queue means being able to execute code, so their access must be
	 * secured. The target and the action of a task must never come from user data (only its parameters may contain
	 * some).
	 * The code of the task must end its transactions (commit or rollback). Only the connection of the SQL storage of
	 * Asynk is checked: a transaction left open on it by the task (started and neither committed nor rolled back) is
	 * rolled back and an ERROR message is logged, whether the task ended normally or threw an exception. If the task
	 * ended normally, it fails without new attempt; if it threw an exception, the usual retry rules apply. A transaction
	 * left open on another connection (e.g. a data source dedicated to Asynk and another one used by the task) is not
	 * detected.
	 * The buffered requests (see \Temma\Datasources\Sql::exec()) left by the task on the connection of the SQL storage
	 * (outside of a transaction) are executed at the end of the task: if one of them fails, the task fails. If the task
	 * fails, its buffered requests still waiting are removed without execution (WARN log). The buffered requests
	 * waiting on this connection before the processing (e.g. those of a task which executes another task) are executed
	 * first.
	 * During the processing, a \Temma\Asynk\Task object representing the task is available in the loader, under the
	 * "__asynkCurrentTask" key (see \Temma\Asynk\Task::touch()).
	 * @param	array	$task	Task data.
	 * @return	bool	True if the processing was successful.
	 * @throws	\Exception	If a buffered request waiting before the processing fails (the task is not executed).
	 */
	public function executeTask(array $task) : bool {
		$retry = true;
		// SQL storage: transaction state before the processing (the connection may be shared with the task)
		$db = $this->_dao?->getDataBase();
		$inTransaction = $db?->inTransaction() ?? false;
		// the buffered requests waiting before the processing (e.g. those of a task which executes another task) are
		// executed first, so the buffered requests waiting at the end of the processing are those of the task
		if ($db && !$inTransaction)
			$db->execBufferedRequests();
		try {
			$object = $this->_loader[$task['target']];
			if (!$object) {
				$retry = false;
				throw new \Exception("Unable to instantiate object '{$task['target']}'.");
			}
			if (!method_exists($object, $task['action'])) {
				$retry = false;
				throw new \Exception("No method '{$task['action']}' in object '{$task['target']}'.");
			}
			$method = $task['action'];
			// the task object is available in the loader during the processing; the previous value is restored at the
			// end (a task may itself execute another task)
			$touchInterval = in_array($this->_transportClass, self::TRANSPORT_QUEUES) ?
			                 min(\Temma\Asynk\Task::TOUCH_INTERVAL, intdiv($this->_ttr, 2)) : \Temma\Asynk\Task::TOUCH_INTERVAL;
			$previousTask = $this->_loader->get('__asynkCurrentTask');
			$this->_loader->set('__asynkCurrentTask', new \Temma\Asynk\Task($this, $task, $touchInterval));
			$openTransaction = false;
			try {
				$object->$method(...($task['data'] ?? []));
			} finally {
				$this->_loader->set('__asynkCurrentTask', $previousTask);
				// a transaction left open by the task is rolled back (otherwise, the reservations and updates of the
				// tasks would be done inside this transaction, and the other workers would wait for its locks)
				if ($db && !$inTransaction && $db->inTransaction()) {
					$db->rollback();
					$openTransaction = true;
					TµLog::log('Temma/Asynk', 'ERROR', "Transaction left open by the task '" . self::cleanLogText($task['target'] . '::' . $task['action'] . '()') . "', rolled back.");
				}
			}
			if ($openTransaction) {
				$retry = false;
				throw new \Exception('Transaction left open by the task (rolled back).');
			}
			// the buffered requests left by the task on the connection of the storage are executed now, as part of the
			// task (their failure is a failure of the task), and not by the next request of Asynk
			if ($db && !$inTransaction)
				$db->execBufferedRequests();
		} catch (\Throwable $throwable) {
			// PHP errors are not retried (they come from bugs)
			if ($throwable instanceof \Error)
				$retry = false;
			// the error is logged before the invalidation (which could fail); the logged values are cleaned, because
			// they may contain user data
			$error = mb_scrub(get_class($throwable) . ': ' . $throwable->getMessage(), 'UTF-8');
			$taskName = self::cleanLogText(($task['target'] ?? '') . '::' . ($task['action'] ?? '') . '()');
			TµLog::log('Temma/Asynk', 'ERROR', "Task '$taskName' failed. " . self::cleanLogText($error));
			// the buffered requests left by the failed task on the connection of the storage are removed: they are not
			// executed by the invalidation of the task (a new attempt of the task creates them again)
			if ($db && !$inTransaction && !$db->inTransaction() && ($count = $db->clearBufferedRequests()))
				TµLog::log('Temma/Asynk', 'WARN', "Task '$taskName': $count buffered request(s) left by the task removed without execution.");
			try {
				$delay = $this->invalidateFetchedTask($task, $error, $retry);
			} catch (\Throwable $invalidationError) {
				TµLog::log('Temma/Asynk', 'ERROR', "Unable to invalidate the task '$taskName': " . self::cleanLogText(get_class($invalidationError) . ': ' . $invalidationError->getMessage()));
				return (false);
			}
			// the task was not invalidated (a WARN message was logged by invalidateFetchedTask())
			if ($delay === false)
				return (false);
			if ($delay !== null)
				TµLog::log('Temma/Asynk', 'WARN', "Task '$taskName': new attempt in $delay seconds.");
			else if (($this->_transport instanceof \Temma\Datasources\Sqs) && ($this->_retries === null))
				TµLog::log('Temma/Asynk', 'WARN', "Task '$taskName': the message will be delivered again after its visibility timeout.");
			else if ($this->_transport instanceof \Temma\Datasources\Sqs)
				TµLog::log('Temma/Asynk', 'WARN', "Task '$taskName': no new attempt planned, the message is put aside (it goes to the dead-letter queue, if any).");
			else
				TµLog::log('Temma/Asynk', 'WARN', "Task '$taskName': no new attempt planned.");
			return (false);
		}
		return (true);
	}
	/**
	 * Execute the buffered requests waiting on the connection of the SQL storage (no effect with the other storages).
	 * Used by \Temma\Asynk\Task::touch(), so the buffered requests of the task are executed as part of the task (and
	 * not by the request which updates the task).
	 * @throws	\Exception	If a buffered request fails.
	 */
	public function execStorageBufferedRequests() : void {
		$this->_dao?->getDataBase()->execBufferedRequests();
	}
	/**
	 * Remove a task fetched with getNextTask() or reserveTask(), after a successful processing.
	 * A WARN message is logged if the task was not removed because it is not reserved by this process anymore (the task
	 * may have been processed twice): Beanstalkd job whose reservation has expired (processing longer than the time to
	 * run) or was lost with the connection, and which is still reserved by another worker at the time of the removal,
	 * or which was already removed (otherwise, it is removed normally, even if it was reserved by another worker then
	 * released or buried), SQS message whose receipt handle is not valid anymore (SQS doesn't always report it: the
	 * deletion with an expired receipt handle may succeed without deleting the message), MySQL or Redis task recovered
	 * by recoverTasks().
	 * If the connection to Beanstalkd was lost (beanstalkd restarted, network failure) and no command was sent since
	 * then (a call to Task::touch() ignored because of its minimal interval sends nothing), the removal throws an
	 * exception, and the job, put back in the queue by Beanstalkd, is processed again.
	 * @param	array	$task	Task informations.
	 * @throws	\Exception	If the storage or the message queue can't be updated.
	 */
	public function removeFetchedTask(array $task) : void {
		// Beanstalkd or SQS transport
		if (in_array($this->_transportClass, self::TRANSPORT_QUEUES)) {
			if (!isset($task['id']))
				return;
			if ($this->_transport instanceof \Temma\Datasources\Sqs) {
				try {
					$this->_transport->remove($task['id']);
				} catch (\Aws\Exception\AwsException $e) {
					// receipt handle not valid anymore (the visibility timeout has expired, the message may have been
					// received by another worker)
					if (!in_array($e->getAwsErrorCode(), ['ReceiptHandleIsInvalid', 'InvalidParameterValue']))
						throw $e;
					TµLog::log('Temma/Asynk', 'WARN', "Message '" . self::getLogId($task['id']) . "' not removed: its receipt handle is not valid anymore, it may have been processed twice.");
				}
				return;
			}
			if (!($this->_transport instanceof \Temma\Datasources\Beanstalk))
				return;
			try {
				$this->_transport->remove($task['id']);
			} catch (\Pheanstalk\Exception\JobNotFoundException $e) {
				// the Beanstalkd job is not reserved by this worker anymore (reservation expired because the processing lasted
				// longer than the time to run, or lost with the connection), and it is reserved by another worker (or was
				// already removed): it may have been processed twice
				TµLog::log('Temma/Asynk', 'WARN', "Job '{$task['id']}' not found: not reserved by this worker anymore (expired reservation or lost connection), it may have been processed twice.");
			}
			return;
		}
		if (!isset($task['id']))
			return;
		// MySQL storage (the task is removed only if it is still reserved by this process)
		if ($this->_dao) {
			if (!$this->_sqlRetry(fn() => $this->_dao->remove($this->_getSqlTaskCriteria($task))))
				TµLog::log('Temma/Asynk', 'WARN', "Task '{$task['id']}' not removed (recovered by another process): it may have been processed twice.");
			return;
		}
		// Redis storage (the task is removed only if it is still reserved by this process)
		if (!$this->_redis)
			return;
		if (!$this->_isRedisTaskOwner($task))
			return;
		// the task is removed before its reservation, so a copy of its identifier can't be processed
		$this->_redis->hDel(self::REDIS_TASKS_HASH, (string)$task['id']);
		$this->_endRedisProcessing($task);
	}
	/**
	 * Tell that the processing of a task fetched with getNextTask() or reserveTask() is still running, so the task is not
	 * given to another worker. Used by \Temma\Asynk\Task::touch(), which limits the number of calls.
	 * - Beanstalkd transport: the reservation of the job is extended (its time to run starts again);
	 * - SQS transport: the visibility timeout of the message is set to the "ttr" duration from now (12 hours minus one
	 *   minute after the reception at most);
	 * - MySQL and Redis storages: the update date of the task is set (the task is not recovered by recoverTasks()), if
	 *   the task is still reserved by this process.
	 * @param	array	$task	Task data.
	 * @return	bool	True if the task was touched, false if it is not reserved anymore (Beanstalkd, MySQL, Redis) or if the
	 *			SQS message was received more than 12 hours minus one minute ago.
	 * @throws	\Exception	If the storage or the message queue can't be updated (with SQS, also if the visibility timeout
	 *				of the message has already expired).
	 */
	public function touchFetchedTask(array $task) : bool {
		if (!isset($task['id']))
			return (false);
		// Beanstalkd transport
		if ($this->_transport instanceof \Temma\Datasources\Beanstalk) {
			try {
				$this->_transport->touch($task['id']);
			} catch (\Pheanstalk\Exception\JobNotFoundException $e) {
				return (false);
			}
			return (true);
		}
		// SQS transport
		if ($this->_transport instanceof \Temma\Datasources\Sqs)
			return ($this->_transport->changeVisibility($task['id'], $this->_ttr) !== null);
		// MySQL storage
		if ($this->_dao) {
			$db = $this->_dao->getDataBase();
			$criteria = $this->_getSqlTaskCriteria($task)->equal('status', 'processing');
			$sql = 'UPDATE ' . $this->_dao->getQuotedTableName() . '
			        SET ' . $this->_quoteSqlField('dateUpdate') . ' = CURRENT_TIMESTAMP
			        WHERE ' . $criteria->generate();
			$this->_sqlRetry(fn() => $db->exec($sql));
			// the number of updated rows can be zero if the date didn't change: the task is read again
			return ((bool)$this->_dao->count($criteria));
		}
		// Redis storage
		if (!$this->_redis || !$this->_isRedisTaskOwner($task, false))
			return (false);
		$taskId = (string)$task['id'];
		$stored = $this->_redis->hGet(self::REDIS_TASKS_HASH, $taskId);
		if (($stored['status'] ?? null) != 'processing')
			return (false);
		$stored['dateUpdate'] = date('c');
		$this->_redis->hSet(self::REDIS_TASKS_HASH, $taskId, $stored);
		return (true);
	}
	/**
	 * Invalidate a task, after a processing failure (task fetched with getNextTask() or reserveTask()).
	 *
	 * If retries are enabled (see the "retries" configuration) and if the maximum number of attempts is not reached,
	 * a new attempt is planned:
	 * - MySQL storage: the task gets back the "waiting" status, with the date of the next attempt;
	 * - Redis storage: the task is added to the sorted set of delayed tasks (or put back in the queue if the delay is 0);
	 * - Beanstalkd transport: the job is released with a delay;
	 * - SQS transport: the visibility timeout of the message is changed (SQS limits it to 12 hours after the reception
	 *   of the message).
	 *
	 * Otherwise, the task is put aside:
	 * - MySQL storage: the task gets the "error" status;
	 * - Redis storage: the task is added to the list of failed tasks;
	 * - Beanstalkd transport: the job is buried (it is not delivered anymore, but it can be put back in the queue);
	 * - SQS transport: if retries are enabled, the message is hidden until about 12 hours after its reception
	 *   (configure a dead-letter queue to put aside the failed messages); if the message must not be retried (PHP
	 *   error, unknown object or method), it is replaced by a copy marked as failed, which will never be processed.
	 *   A redrive of the dead-letter queue doesn't replay these copies (they are put aside again); to replay them,
	 *   read the dead-letter queue and create the tasks again with createTask(). Without retries, nothing is done and
	 *   the message is delivered again after its visibility timeout.
	 *   The tasks waiting for a new attempt, the messages put aside and the copies marked as failed stay "in flight"
	 *   in the queue. SQS limits a standard queue to about 120,000 messages in flight; beyond that, the reception
	 *   fails (OverLimit error) or doesn't return any message, so no task is processed. Configure a dead-letter
	 *   queue, monitor the number of messages in flight ("processing" value of getStats()), and prefer Beanstalkd for
	 *   high volumes.
	 *
	 * If the task can't be invalidated, a WARN message is logged and false is returned: MySQL or Redis task not reserved
	 * by this process anymore (it was recovered by recoverTasks() because its processing lasted too long), Beanstalkd
	 * job not reserved by this process anymore (expired reservation, or reservation lost with the connection), SQS
	 * message whose visibility timeout can't be changed (received more than 12 hours ago, or invalid receipt handle),
	 * Beanstalkd or SQS error. The task or the message will then be processed again.
	 * @param	array	$task	Task data.
	 * @param	?string	$error	(optional) Error message, stored with the task (MySQL storage with retries enabled, Redis storage).
	 * @param	bool	$retry	(optional) False to put aside the task without new attempt (true by default).
	 * @return	null|false|int	Number of seconds before the next attempt, null if no new attempt is planned, or false if
	 *				the task was not invalidated.
	 * @throws	\Exception	If the storage can't be updated (MySQL and Redis storages).
	 */
	public function invalidateFetchedTask(array $task, ?string $error=null, bool $retry=true) : null|false|int {
		// the error message is cleaned (it may contain invalid UTF-8 characters) and truncated
		if ($error !== null)
			$error = mb_strcut(mb_scrub($error, 'UTF-8'), 0, self::MAX_ERROR_SIZE, 'UTF-8');
		$attempts = (int)($task['attempts'] ?? 1);
		$delay = ($retry && $this->_retries) ? $this->_getRetryDelay($attempts) : null;
		// Beanstalkd transport
		if ($this->_transport instanceof \Temma\Datasources\Beanstalk) {
			if (!isset($task['id']))
				return (null);
			try {
				// new attempt: the job is released with a delay
				if ($delay !== null) {
					$this->_transport->release($task['id'], $delay);
					return ($delay);
				}
				// the job is buried (kept by Beanstalkd, but not delivered anymore until it is kicked)
				$this->_transport->bury($task['id']);
			} catch (\Pheanstalk\Exception\JobNotFoundException $e) {
				// the job is not reserved by this worker anymore (reservation expired because the processing lasted longer than
				// the time to run, or lost with the connection): it will be delivered again (or it already was)
				TµLog::log('Temma/Asynk', 'WARN', "Unable to bury or release the job '{$task['id']}': not reserved by this worker anymore (expired reservation or lost connection), it will be delivered again.");
				return (false);
			} catch (\Exception $e) {
				// the job will be delivered again at the end of its reservation
				TµLog::log('Temma/Asynk', 'WARN', "Unable to bury or release the job '{$task['id']}' (it will be delivered again): " . self::cleanLogText($e->getMessage()));
				return (false);
			}
			return (null);
		}
		// SQS transport
		if ($this->_transport instanceof \Temma\Datasources\Sqs) {
			if (!isset($task['id']))
				return (null);
			// no new attempt: if retries are enabled, the message is hidden during 12 hours (it is not processed again
			// before; a dead-letter queue can be configured to keep the failed messages), or replaced by a copy marked
			// as failed if it must not be retried; otherwise, the message is delivered again after its visibility
			// timeout, until the end of the retention period of the queue
			if ($delay === null) {
				if (($this->_retries !== null) && !$retry)
					return ($this->_replaceFailedQueueMessage($task, $error) ? null : false);
				if ($this->_retries !== null)
					return ($this->_putAsideQueueMessage($task['id']) ? null : false);
				return (null);
			}
			try {
				// the delay may be reduced (SQS limits the visibility timeout to 12 hours after the reception)
				$newDelay = $this->_transport->changeVisibility($task['id'], $delay);
			} catch (\Exception $e) {
				TµLog::log('Temma/Asynk', 'WARN', "Unable to change the visibility timeout of the message '" . self::getLogId($task['id']) . "' (it will be delivered again at the end of its current visibility timeout): " . self::cleanLogText($e->getMessage()));
				return (false);
			}
			// message received more than 12 hours ago: its visibility timeout can't be changed anymore
			if ($newDelay === null) {
				TµLog::log('Temma/Asynk', 'WARN', "Unable to change the visibility timeout of the message '" . self::getLogId($task['id']) . "', received more than 12 hours ago (it will be delivered again at the end of its current visibility timeout).");
				return (false);
			}
			return ($newDelay);
		}
		// MySQL storage (the task is updated only if it is still reserved by this process)
		if ($this->_dao) {
			if (!isset($task['id']))
				return (null);
			$data = $this->_getSqlFailedData($delay, $error);
			if (!$this->_sqlRetry(fn() => $this->_dao->update($this->_getSqlTaskCriteria($task), $data))) {
				TµLog::log('Temma/Asynk', 'WARN', "Task '{$task['id']}' not updated: not reserved by this process anymore (recovered by another process, or removed), it may have been processed twice.");
				return (false);
			}
			return ($delay);
		}
		// Redis storage (the task is updated only if it is still reserved by this process): the task is updated, its
		// reservation is removed, then its identifier is added to its new list and removed from the processing list
		// (a crash between these operations is repaired by recoverTasks())
		if (!$this->_redis || !isset($task['id']) || !$this->_isRedisTaskOwner($task))
			return (false);
		$taskId = (string)$task['id'];
		$newTask = $this->_buildRedisFailedTask($task, $delay, $error);
		$this->_redis->hSet(self::REDIS_TASKS_HASH, $taskId, $newTask);
		$this->_redis->hDel(self::REDIS_CLAIMS_HASH, $taskId);
		$this->_pushRedisFailedTask($taskId, $delay);
		$this->_endRedisProcessing($task);
		return ($delay);
	}
	/**
	 * Tell if getNextTask() waits for new tasks (Beanstalkd transport, SQS transport with a long polling duration
	 * greater than 0 in the DSN): the tasks are returned as soon as they are available, so a worker doesn't need to
	 * wait between two calls.
	 * @return	bool	True if getNextTask() waits for new tasks.
	 */
	public function waitsForTasks() : bool {
		if ($this->_transport instanceof \Temma\Datasources\Sqs)
			return ($this->_transport->getWaitPolling() > 0);
		return ($this->_transport instanceof \Temma\Datasources\Beanstalk);
	}
	/**
	 * Close the connections to the storage and to the transport; they are opened again automatically when they are
	 * needed. Used by the workers after an error of the storage or of the message queue (restarted server, network
	 * failure).
	 */
	public function reconnect() : void {
		foreach ([$this->_dao?->getDataBase(), $this->_redis, $this->_transport] as $dataSource) {
			if ($dataSource && method_exists($dataSource, 'disconnect'))
				$dataSource->disconnect();
		}
	}

	/* ********** TASK MANAGEMENT ********** */
	/**
	 * Return the number of tasks in each state.
	 * With SQS, the numbers are approximate, the tasks waiting for a new attempt and the put aside messages (failed
	 * tasks, and their copies marked as failed) are counted as "processing" (their visibility timeout is not reached),
	 * and the number of failed tasks is not available.
	 * With Redis, the numbers are the lengths of the lists: they may be slightly wrong after a crash or a concurrent
	 * operation, until the lists are repaired by recoverTasks().
	 * @return	array	Associative array whose keys are the states ("waiting", "delayed", "processing", "failed") and the values
	 *			are the numbers of tasks (null if the number is not available).
	 * @throws	\Exception	If the storage or the message queue can't be read.
	 */
	public function getStats() : array {
		// Beanstalkd transport
		if ($this->_transport instanceof \Temma\Datasources\Beanstalk) {
			$stats = $this->_transport->stats();
			return ([
				'waiting'    => $stats['ready'] ?? 0,
				'delayed'    => $stats['delayed'] ?? 0,
				'processing' => $stats['reserved'] ?? 0,
				'failed'     => $stats['buried'] ?? 0,
			]);
		}
		// SQS transport
		if ($this->_transport instanceof \Temma\Datasources\Sqs) {
			$stats = $this->_transport->stats();
			return ([
				'waiting'    => $stats['waiting'] ?? 0,
				'delayed'    => $stats['delayed'] ?? 0,
				'processing' => $stats['inFlight'] ?? 0,
				'failed'     => null,
			]);
		}
		// MySQL storage
		if ($this->_dao) {
			$stats = [];
			foreach (self::STATES as $state) {
				$criteria = $this->_getSqlStateCriteria($state);
				$stats[$state] = $criteria ? $this->_dao->count($criteria) : 0;
			}
			return ($stats);
		}
		// Redis storage (the delayed tasks whose new attempt date is reached are put back in the queue first)
		$this->_promoteRedisDelayedTasks(true);
		return ([
			'waiting'    => $this->_redis->lLen(self::REDIS_QUEUE_NAME),
			'delayed'    => $this->_redis->zCard(self::REDIS_DELAYED_QUEUE_NAME),
			'processing' => $this->_redis->lLen(self::REDIS_PROCESSING_QUEUE_NAME),
			'failed'     => $this->_redis->lLen(self::REDIS_FAILED_QUEUE_NAME),
		]);
	}
	/**
	 * Return a list of tasks. MySQL storage: sorted by identifier. Redis storage: waiting tasks in the order in which they
	 * will be processed, delayed tasks sorted by date of next attempt, the other tasks in the order in which they entered
	 * their state.
	 * With a Beanstalkd transport, only the first failed task can be returned (it is returned if no state is given).
	 * @param	?string	$state	(optional) State of the tasks ("waiting", "delayed", "processing" or "failed"). All tasks if null.
	 * @param	int	$limit	(optional) Maximum number of tasks (for each state if no state is given). 20 by default.
	 * @return	?array	List of tasks (see getTask() for their content), or null if the configuration doesn't allow
	 *			to list the tasks (SQS transport, Beanstalkd transport with a state other than "failed").
	 * @throws	\Temma\Exceptions\Application	If the state is not valid.
	 * @throws	\Exception	If the storage or the message queue can't be read.
	 */
	public function listTasks(?string $state=null, int $limit=20) : ?array {
		$this->_checkState($state);
		$limit = max(1, $limit);
		// Beanstalkd transport: only the first buried job
		if ($this->_transport instanceof \Temma\Datasources\Beanstalk) {
			if (($state !== null) && ($state != 'failed'))
				return (null);
			$job = $this->_transport->peekBuried();
			$stats = $job ? $this->_transport->stats($job['id']) : null;
			return ($stats ? [$this->_normalizeBeanstalkTask($job, $stats)] : []);
		}
		// SQS transport
		if ($this->_transport instanceof \Temma\Datasources\Sqs)
			return (null);
		$states = $state ? [$state] : self::STATES;
		$tasks = [];
		// MySQL storage
		if ($this->_dao) {
			foreach ($states as $currentState) {
				$criteria = $this->_getSqlStateCriteria($currentState);
				if (!$criteria)
					continue;
				foreach ($this->_searchSqlTasks($criteria, $limit) as $task)
					$tasks[] = $this->_normalizeSqlTask($task);
			}
			return ($tasks);
		}
		// Redis storage (the newest identifiers are at the beginning of the lists, which are read by batches from
		// their end; a task is listed only once, in its real state, even if its identifier is in several lists)
		$this->_promoteRedisDelayedTasks(true);
		$batchSize = max($limit, 100);
		$listed = [];
		foreach ($states as $currentState) {
			$found = 0;
			for ($offset = 0; $found < $limit; $offset += $batchSize) {
				if ($currentState == 'delayed')
					$taskIds = $this->_redis->zRangeByScore(self::REDIS_DELAYED_QUEUE_NAME, '-inf', '+inf', $offset, $batchSize);
				else
					$taskIds = array_reverse($this->_redis->lRange(self::_getRedisListName($currentState), -($offset + $batchSize), -($offset + 1)));
				foreach ($taskIds as $taskId) {
					if (!is_string($taskId) || isset($listed[$taskId]))
						continue;
					$task = $this->_redis->hGet(self::REDIS_TASKS_HASH, $taskId);
					$task = is_array($task) ? $this->_normalizeRedisTask($task) : null;
					if (($task['state'] ?? null) != $currentState)
						continue;
					$listed[$taskId] = true;
					$tasks[] = $task;
					$found++;
					if ($found >= $limit)
						break;
				}
				if (count($taskIds) < $batchSize)
					break;
			}
		}
		return ($tasks);
	}
	/**
	 * Return a task.
	 * @param	int|string	$taskId	Task identifier.
	 * @return	?array	Associative array with the keys "id", "state" ("waiting", "delayed", "processing" or "failed"),
	 *			"dateCreation", "dateStart" (processing start date; with MySQL, date of the last call to
	 *			\Temma\Asynk\Task::touch()), "target", "action", "data" (parameters),
	 *			"attempts" (number of started attempts), "dateNextAttempt" and "error" (last error message).
	 *			Dates are in the "YYYY-MM-DD HH:MM:SS" format, in the local time zone. Unknown values are null.
	 *			Returns null if the task doesn't exist.
	 * @throws	\Temma\Exceptions\Application	If the configuration doesn't allow to fetch a task (SQS transport).
	 * @throws	\Exception	If the storage or the message queue can't be read.
	 */
	public function getTask(int|string $taskId) : ?array {
		if (!$this->_isValidTaskId($taskId))
			return (null);
		// Beanstalkd transport
		if ($this->_transport instanceof \Temma\Datasources\Beanstalk) {
			$stats = $this->_getBeanstalkJobStats($taskId);
			$job = $stats ? $this->_transport->peek((string)$taskId) : null;
			return ($job ? $this->_normalizeBeanstalkTask($job, $stats) : null);
		}
		$this->_checkTaskManagement();
		// MySQL storage
		if ($this->_dao) {
			$task = current($this->_searchSqlTasks($this->_dao->criteria()->equal('id', $taskId), 1));
			return ($task ? $this->_normalizeSqlTask($task) : null);
		}
		// Redis storage (the delayed tasks whose new attempt date is reached are put back in the queue first)
		$this->_promoteRedisDelayedTasks(true);
		$task = $this->_redis->hGet(self::REDIS_TASKS_HASH, (string)$taskId);
		return (is_array($task) ? $this->_normalizeRedisTask($task) : null);
	}
	/**
	 * Put back in the queue a failed or delayed task, to process it as soon as possible.
	 * The number of attempts is reset (with a Beanstalkd transport, the job is created again, with a new identifier; if
	 * Beanstalkd doesn't answer to the removal of the old job, the new job is kept delayed one hour, a WARN message is
	 * logged and the exception is thrown: the task may then be processed twice).
	 * With an xinetd transport, the task is notified to xinetd (if xinetd is not reachable, a WARN message is logged,
	 * and the task will be processed by the crontab).
	 * @param	int|string	$taskId	Task identifier.
	 * @return	?string	The identifier of the task put back in the queue (with a Beanstalkd transport, the identifier of
	 *			the new job), or null if the task doesn't exist or is neither failed nor delayed.
	 * @throws	\Temma\Exceptions\Application	If the configuration doesn't allow to retry a task (SQS transport).
	 * @throws	\Exception	If the storage or the message queue can't be updated.
	 */
	public function retryTask(int|string $taskId) : ?string {
		if (!$this->_isValidTaskId($taskId))
			return (null);
		// Beanstalkd transport
		if ($this->_transport instanceof \Temma\Datasources\Beanstalk) {
			$stats = $this->_getBeanstalkJobStats($taskId);
			if (!in_array(($stats['state'] ?? null), ['buried', 'delayed']))
				return (null);
			return ($this->_recreateBeanstalkJob((string)$taskId));
		}
		$this->_checkTaskManagement();
		// MySQL storage
		if ($this->_dao) {
			$stateCriteria = $this->_dao->criteria('or')->or($this->_getSqlStateCriteria('failed'));
			if (($delayedCriteria = $this->_getSqlStateCriteria('delayed')))
				$stateCriteria->or($delayedCriteria);
			$criteria = $this->_dao->criteria()->equal('id', $taskId)->and($stateCriteria);
			if (!$this->_dao->update($criteria, $this->_getSqlRetryData()))
				return (null);
			$this->_notifyTask($taskId);
			return ((string)$taskId);
		}
		// Redis storage (the delayed tasks whose new attempt date is reached are put back in the queue first)
		$this->_promoteRedisDelayedTasks(true);
		if (!$this->_requeueRedisTask((string)$taskId, true))
			return (null);
		$this->_notifyTask($taskId);
		return ((string)$taskId);
	}
	/**
	 * Put back in the queue all the failed tasks. Their number of attempts is reset (with a Beanstalkd transport,
	 * the jobs are created again, with new identifiers; see retryTask() if Beanstalkd doesn't answer). With an xinetd
	 * transport, the tasks are not notified to xinetd (they are processed by the crontab).
	 * @return	int	The number of tasks put back in the queue.
	 * @throws	\Temma\Exceptions\Application	If the configuration doesn't allow to retry tasks (SQS transport).
	 * @throws	\Exception	If the storage or the message queue can't be updated.
	 */
	public function retryFailedTasks() : int {
		// Beanstalkd transport (the number of jobs is limited to the number of buried jobs at the beginning, because
		// a recreated job may be buried again by a worker during the loop)
		if ($this->_transport instanceof \Temma\Datasources\Beanstalk) {
			$count = 0;
			$max = $this->_transport->stats()['buried'] ?? 0;
			for ($i = 0; $i < $max; $i++) {
				$job = $this->_transport->peekBuried();
				if (!$job)
					break;
				if ($this->_recreateBeanstalkJob($job['id']) !== null)
					$count++;
			}
			return ($count);
		}
		$this->_checkTaskManagement();
		// MySQL storage
		if ($this->_dao)
			return ($this->_dao->update($this->_getSqlStateCriteria('failed'), $this->_getSqlRetryData()));
		// Redis storage (the oldest tasks first, they are at the end of the list)
		$count = 0;
		$taskIds = array_unique(array_reverse($this->_redis->lRange(self::REDIS_FAILED_QUEUE_NAME)));
		foreach (array_filter($taskIds, 'is_string') as $taskId) {
			if ($this->_requeueRedisTask($taskId, false))
				$count++;
		}
		return ($count);
	}
	/**
	 * Remove a task. A task being processed can't be removed.
	 * @param	int|string	$taskId	Task identifier.
	 * @return	bool	True if the task was removed, false if it doesn't exist or is being processed.
	 * @throws	\Temma\Exceptions\Application	If the configuration doesn't allow to remove a task (SQS transport).
	 * @throws	\Exception	If the storage or the message queue can't be updated.
	 */
	public function removeTask(int|string $taskId) : bool {
		if (!$this->_isValidTaskId($taskId))
			return (false);
		// Beanstalkd transport
		if ($this->_transport instanceof \Temma\Datasources\Beanstalk) {
			if (!$this->_getBeanstalkJobStats($taskId))
				return (false);
			try {
				$this->_transport->remove((string)$taskId);
			} catch (\Pheanstalk\Exception\JobNotFoundException $e) {
				// job removed by another process, or reserved by a worker
				return (false);
			}
			return (true);
		}
		$this->_checkTaskManagement();
		// MySQL storage (a task being processed can't be removed)
		if ($this->_dao) {
			$criteria = $this->_dao->criteria()->equal('id', $taskId)->different('status', ['reserved', 'processing']);
			return ($this->_sqlRetry(fn() => $this->_dao->remove($criteria)) > 0);
		}
		// Redis storage: the task is reserved during its removal, so it can't be processed at the same time (a task
		// being processed is already reserved)
		$taskId = (string)$taskId;
		if (!($claim = $this->_claimRedisTask($taskId)))
			return (false);
		$task = $this->_redis->hGet(self::REDIS_TASKS_HASH, $taskId);
		if (!is_array($task) || (($task['status'] ?? null) == 'processing')) {
			$this->_releaseRedisClaim($taskId, $claim);
			return (false);
		}
		$this->_redis->hDel(self::REDIS_TASKS_HASH, $taskId);
		$this->_redis->zRem(self::REDIS_DELAYED_QUEUE_NAME, $taskId);
		foreach ([self::REDIS_QUEUE_NAME, self::REDIS_FAILED_QUEUE_NAME] as $listName)
			$this->_redis->lRem($listName, 0, $taskId);
		$this->_redis->hDel(self::REDIS_CLAIMS_HASH, $taskId);
		return (true);
	}
	/**
	 * Remove all the failed tasks.
	 * @return	int	The number of removed tasks.
	 * @throws	\Temma\Exceptions\Application	If the configuration doesn't allow to remove the failed tasks (SQS transport).
	 * @throws	\Exception	If the storage or the message queue can't be updated.
	 */
	public function purgeFailedTasks() : int {
		// Beanstalkd transport (limited to the number of buried jobs at the beginning)
		if ($this->_transport instanceof \Temma\Datasources\Beanstalk) {
			$count = 0;
			$max = $this->_transport->stats()['buried'] ?? 0;
			for ($i = 0; $i < $max; $i++) {
				$job = $this->_transport->peekBuried();
				if (!$job)
					break;
				try {
					$this->_transport->remove($job['id']);
					$count++;
				} catch (\Pheanstalk\Exception\JobNotFoundException $e) {
					// already removed by another process
				}
			}
			return ($count);
		}
		$this->_checkTaskManagement();
		// MySQL storage
		if ($this->_dao)
			return ($this->_dao->remove($this->_getSqlStateCriteria('failed')));
		// Redis storage
		$count = 0;
		// the oldest identifiers are at the end of the list
		foreach (array_unique(array_reverse($this->_redis->lRange(self::REDIS_FAILED_QUEUE_NAME))) as $taskId) {
			// the task is reserved during its removal (it is skipped if it is reserved by another process)
			if (!is_string($taskId) || !($claim = $this->_claimRedisTask($taskId)))
				continue;
			// the task is removed only if it is still failed (it may have been retried); its identifier is removed from
			// the list in any case
			$task = $this->_redis->hGet(self::REDIS_TASKS_HASH, $taskId);
			if (($task['status'] ?? null) == 'error') {
				$this->_redis->hDel(self::REDIS_TASKS_HASH, $taskId);
				$count++;
			}
			// one occurrence, searched from the end of the list (the oldest identifiers, processed first): a complete scan
			// of the list for each task would be very slow with many failed tasks
			$this->_redis->lRem(self::REDIS_FAILED_QUEUE_NAME, -1, $taskId);
			$this->_releaseRedisClaim($taskId, $claim);
		}
		return ($count);
	}
	/**
	 * Recover the tasks whose processing has started for a long time (their worker has probably crashed), and which have
	 * not been touched since (see \Temma\Asynk\Task::touch()).
	 * If retries are enabled, the interrupted processing counts as an attempt: a new attempt is planned (with the
	 * configured delay), or the task is put aside if the maximum number of attempts is reached (the error message is
	 * INTERRUPTED_ERROR). Otherwise, the tasks are put back in the queue. With a MySQL storage, the tasks with the
	 * "reserved" status (reserved, but whose processing didn't start) are put back in the queue without counting an
	 * attempt.
	 * With a Redis storage, the lists are also repaired after a crash during a transition (identifiers added to the
	 * list matching the state of their task, old reservations removed); the tasks are read by batches (the lists and
	 * the reservations are read at once). The tasks modified less than REDIS_RECOVER_MIN_AGE seconds ago are not
	 * repaired (they may be in transition). With Redis, recoverTasks() must be executed regularly, on one server only.
	 * With Beanstalkd and SQS transports, this method is not available: tasks are automatically delivered again after
	 * their reservation or visibility timeout.
	 * @param	int	$minutes	Number of minutes since the processing start or the last touch (1 at least). It
	 *					must be greater than the maximum processing duration of a task, or than the
	 *					maximum duration between two touches (2 minutes at least, as touches are sent
	 *					once per minute at most), otherwise a task could be processed twice.
	 * @return	int	The number of recovered (or repaired) tasks.
	 * @throws	\Temma\Exceptions\Application	If the configuration doesn't allow to recover tasks (Beanstalkd and SQS transports).
	 * @throws	\Exception	If the storage can't be updated.
	 */
	public function recoverTasks(int $minutes) : int {
		if (in_array($this->_transportClass, self::TRANSPORT_QUEUES))
			throw new TµApplicationException('Tasks are automatically recovered by the message queue.', TµApplicationException::API);
		$minutes = max(1, $minutes);
		// MySQL storage
		if ($this->_dao)
			return ($this->_recoverSqlTasks($minutes));
		// Redis storage
		return ($this->_recoverRedisTasks($minutes));
	}

	/* ********** LOG HELPERS ********** */
	/**
	 * Prepare a text (e.g. an error message) to be written in the log: it is put on a single line (the line feeds and
	 * the other control and formatting characters are replaced by spaces, the invalid UTF-8 sequences are replaced)
	 * and truncated (see MAX_LOG_ERROR_SIZE), so a long or multi-line message takes a single short log line. The
	 * cleaning of the control characters is also done by \Temma\Base\Log for any message. Used by the Asynk objects.
	 * @param	string	$text	The text.
	 * @return	string	The cleaned text.
	 */
	static public function cleanLogText(string $text) : string {
		$text = (string)preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', mb_scrub($text, 'UTF-8'));
		return (mb_substr($text, 0, self::MAX_LOG_ERROR_SIZE, 'UTF-8'));
	}
	/**
	 * Return the identifier of a task or of a message, as written in the log. The identifiers of SQS messages contain
	 * a long receipt handle: only the message identifier is returned. Used by the Asynk objects.
	 * @param	mixed	$id	Task or message identifier.
	 * @return	string	The identifier to write in the log.
	 */
	static public function getLogId(mixed $id) : string {
		if (is_string($id) && str_starts_with($id, '[')) {
			$idParts = json_decode($id, true);
			if (is_string($idParts[0] ?? null))
				$id = $idParts[0];
		}
		return (self::cleanLogText(is_scalar($id) ? (string)$id : json_encode($id, JSON_UNESCAPED_UNICODE)));
	}

	/* ********** PRIVATE METHODS ********** */
	/**
	 * Return the delay before the next attempt, after a failure.
	 * @param	int	$attempts	Number of started attempts (the failed attempt included).
	 * @return	?int	Number of seconds, or null if no new attempt must be done.
	 */
	private function _getRetryDelay(int $attempts) : ?int {
		return ($this->_retries[$attempts - 1] ?? null);
	}
	/**
	 * Return the delay before the next attempt, after an interrupted processing.
	 * @param	int	$attempts	Number of started attempts (the interrupted attempt included). Zero if the
	 *					attempts were not counted.
	 * @return	?int	Number of seconds (0 to process the task immediately), or null if no new attempt must be done.
	 */
	private function _getRecoveryDelay(int $attempts) : ?int {
		if ($attempts < 1)
			return (0);
		return ($this->_getRetryDelay($attempts));
	}
	/**
	 * Send a task identifier to the notification transport (xinetd), if there is one.
	 * If xinetd can't be reached, a WARN message is logged (the task will be processed by the crontab).
	 * @param	null|int|string	$taskId	Task identifier.
	 */
	private function _notifyTask(null|int|string $taskId) : void {
		if (!in_array($this->_transportClass, self::TRANSPORT_NOTIFY))
			return;
		try {
			$this->_transport->set('', $taskId);
		} catch (\Exception $e) {
			TµLog::log('Temma/Asynk', 'WARN', "Unable to notify the task '$taskId' to xinetd (it will be processed by the crontab): " . self::cleanLogText($e->getMessage()));
		}
		// the connection is closed (also after an error, so it is not reused)
		if (method_exists($this->_transport, 'disconnect'))
			$this->_transport->disconnect();
	}
	/**
	 * Check that the configuration allows to manage tasks.
	 * @throws	\Temma\Exceptions\Application	If the tasks can't be managed (SQS transport).
	 */
	private function _checkTaskManagement() : void {
		if ($this->_transport instanceof \Temma\Datasources\Sqs)
			throw new TµApplicationException("SQS messages can't be managed by Asynk.", TµApplicationException::API);
	}
	/**
	 * Check a task state.
	 * @param	?string	$state	The state to check (null is accepted).
	 * @throws	\Temma\Exceptions\Application	If the state is not valid.
	 */
	private function _checkState(?string $state) : void {
		if (($state !== null) && !in_array($state, self::STATES))
			throw new TµApplicationException("Unknown task state '$state'.", TµApplicationException::BAD_PARAM);
	}
	/**
	 * Check the format of a task identifier.
	 * @param	int|string	$taskId	Task identifier.
	 * @return	bool	True if the identifier has a valid format for the configuration.
	 */
	private function _isValidTaskId(int|string $taskId) : bool {
		$taskId = (string)$taskId;
		if ($this->_transport instanceof \Temma\Datasources\Beanstalk)
			return (\Temma\Datasources\Beanstalk::isValidId($taskId));
		if ($this->_dao)
			return (ctype_digit($taskId) && (mb_strlen($taskId, 'ascii') <= 20));
		if ($this->_redis)
			return ((bool)preg_match('/^\d+\.\d{6}-[0-9A-Za-z]+$/D', $taskId));
		return (true);
	}
	/**
	 * Fetch the next message of a queue (Beanstalkd or SQS transport).
	 * Invalid messages, messages marked as failed (SQS) and messages received too many times when retries are enabled
	 * are put aside: Beanstalkd jobs are buried; SQS messages are hidden for about 12 hours (the dead-letter queue, if
	 * any, gets them after their maximum number of receptions).
	 * @return	?array	Task data, or null.
	 * @throws	\Exception	If the message queue can't be read.
	 */
	private function _getNextQueueTask() : ?array {
		while (true) {
			// Beanstalkd: the waiting duration is limited, so the worker can check if it must stop
			if ($this->_transport instanceof \Temma\Datasources\Beanstalk)
				$message = $this->_transport->get('', null, \Temma\Datasources\Beanstalk::MAX_RESERVE_TIMEOUT);
			else
				$message = $this->_transport[''];
			if (!($message['id'] ?? null))
				return (null);
			$task = $message['data'] ?? null;
			if (!is_array($task) || !is_string($task['target'] ?? null) || !is_string($task['action'] ?? null)) {
				TµLog::log('Temma/Asynk', 'WARN', "Invalid message '" . self::getLogId($message['id']) . "', put aside without processing.");
				$this->_putAsideQueueMessage($message['id']);
				continue;
			}
			// copy of a failed message (SQS): never processed
			if (($task['status'] ?? null) == 'error') {
				TµLog::log('Temma/Asynk', 'INFO', "Failed message '" . self::getLogId($message['id']) . "' put aside without processing.");
				$this->_putAsideQueueMessage($message['id']);
				continue;
			}
			$task['id'] = $message['id'];
			// number of attempts: number of receptions (SQS) or of reservations (Beanstalkd)
			if ($this->_transport instanceof \Temma\Datasources\Sqs)
				$task['attempts'] = $message['receiveCount'] ?? 1;
			else if ($this->_retries !== null)
				$task['attempts'] = $this->_getBeanstalkJobStats($message['id'])['reserves'] ?? 1;
			if (($this->_retries === null) || ($task['attempts'] <= (count($this->_retries) + 1)))
				return ($task);
			// too many attempts (the previous processings were interrupted, or the SQS message comes back after its
			// last failure): the message is put aside without processing; without dead-letter queue, an SQS message
			// comes back every 12 hours until the end of its retention period: only its first return is logged at the
			// ERROR level
			$logLevel = ($task['attempts'] == (count($this->_retries) + 2)) ? 'ERROR' : 'INFO';
			TµLog::log('Temma/Asynk', $logLevel, "Message '" . self::getLogId($message['id']) . "' received {$task['attempts']} times, put aside without processing.");
			$this->_putAsideQueueMessage($message['id']);
		}
	}
	/**
	 * Put aside a message received from a queue, without processing it: a Beanstalkd job is buried, an SQS message is
	 * hidden until about 12 hours after its reception. A WARN message is logged if the message can't be put aside.
	 * @param	string	$messageId	Message identifier.
	 * @return	bool	True if the message was put aside.
	 */
	private function _putAsideQueueMessage(string $messageId) : bool {
		try {
			if ($this->_transport instanceof \Temma\Datasources\Beanstalk) {
				$this->_transport->bury($messageId);
				return (true);
			}
			// SQS: null if the message was received more than 12 hours ago
			if (!($this->_transport instanceof \Temma\Datasources\Sqs) ||
			    ($this->_transport->changeVisibility($messageId, \Temma\Datasources\Sqs::MAX_VISIBILITY_TIMEOUT) !== null))
				return (true);
			TµLog::log('Temma/Asynk', 'WARN', "Unable to put aside the message '" . self::getLogId($messageId) . "', received more than 12 hours ago (it will be delivered again at the end of its current visibility timeout).");
		} catch (\Exception $e) {
			TµLog::log('Temma/Asynk', 'WARN', "Unable to put aside the message '" . self::getLogId($messageId) . "': " . self::cleanLogText($e->getMessage()));
		}
		return (false);
	}
	/**
	 * Replace an SQS message by a copy marked as failed, which will never be processed (it is put aside at each
	 * reception, until it goes to the dead-letter queue or until the end of the retention period of the queue).
	 * A redrive of the dead-letter queue doesn't replay these copies (they are put aside again); to replay them, read
	 * the dead-letter queue and create the tasks again with createTask().
	 * If the copy can't be sent, the original message is put aside (it will be processed again 12 hours after its
	 * reception). A WARN message is logged if the message can't be replaced nor put aside.
	 * @param	array	$task	Task data.
	 * @param	?string	$error	Error message.
	 * @return	bool	True if the message was replaced or put aside.
	 */
	private function _replaceFailedQueueMessage(array $task, ?string $error) : bool {
		try {
			$this->_transport->set('', [
				'creation' => $task['creation'] ?? date('c'),
				'target'   => $task['target'] ?? null,
				'action'   => $task['action'] ?? null,
				'status'   => 'error',
				'error'    => $error,
				'data'     => $task['data'] ?? [],
			]);
		} catch (\Exception $e) {
			TµLog::log('Temma/Asynk', 'WARN', "Unable to send a failed copy of the message '" . self::getLogId($task['id']) . "': " . self::cleanLogText($e->getMessage()));
			return ($this->_putAsideQueueMessage($task['id']));
		}
		try {
			$this->_transport->remove($task['id']);
		} catch (\Exception $e) {
			TµLog::log('Temma/Asynk', 'WARN', "Unable to remove the failed message '" . self::getLogId($task['id']) . "' (it will be processed again): " . self::cleanLogText($e->getMessage()));
			return (false);
		}
		return (true);
	}
	/**
	 * Recover the tasks of the MySQL storage whose processing has started (or which were touched) a long time ago (see
	 * recoverTasks()).
	 * With MySQL, the duration is computed from Unix timestamps (the update date is set by the database server, in the
	 * time zone of the session). With a named time zone ("Europe/Paris"...), a date of the repeated hour of the change
	 * to winter time is ambiguous: use the "SYSTEM" (default) or UTC time zone.
	 * @param	int	$minutes	Number of minutes since the processing start or the last touch.
	 * @return	int	The number of recovered tasks.
	 * @throws	\Exception	If the database can't be read or updated.
	 */
	private function _recoverSqlTasks(int $minutes) : int {
		$db = $this->_dao->getDataBase();
		$criteria = $this->_getSqlStateCriteria('processing');
		if ($db->getType() == 'mysql') {
			$dateUpdateField = $this->_quoteSqlField('dateUpdate');
			$sql = 'SELECT ' . $this->_quoteSqlField('id') . ' AS id, ' .
			       $this->_quoteSqlField('status') . ' AS status, ' .
			       (($this->_retries !== null) ? ($this->_quoteSqlField('attempts') . ' AS attempts, ') : '') .
			       "$dateUpdateField AS dateUpdate
			        FROM " . $this->_dao->getQuotedTableName() . '
			        WHERE ' . $criteria->generate() . "
			          AND UNIX_TIMESTAMP($dateUpdateField) < (UNIX_TIMESTAMP() - " . ($minutes * 60) . ')';
			$tasks = $db->queryAll($sql);
		} else {
			// other databases (used for tests): the date of the database server is used
			$now = $db->queryOne('SELECT CURRENT_TIMESTAMP AS now', 'now');
			$limitDate = gmdate('Y-m-d H:i:s', strtotime("$now UTC") - ($minutes * 60));
			$tasks = $this->_dao->search($criteria->lessThan('dateUpdate', $limitDate));
		}
		$count = 0;
		foreach ($tasks as $task) {
			// without retries, the task is put back in the queue; tasks with the "reserved" status (reserved but not
			// started) are put back in the queue without counting an attempt; otherwise, a new attempt is planned or the
			// task is put aside
			$reserved = (($task['status'] ?? null) == 'reserved');
			$delay = (($this->_retries === null) || $reserved) ? 0 : $this->_getRecoveryDelay((int)($task['attempts'] ?? 0));
			$data = $this->_getSqlFailedData($delay, self::INTERRUPTED_ERROR);
			if ($reserved)
				unset($data['error']);
			// the task is updated only if it was not modified by another process
			$taskCriteria = $this->_getSqlStateCriteria('processing')->equal('id', $task['id'])->equal('dateUpdate', $task['dateUpdate']);
			$count += $this->_sqlRetry(fn() => $this->_dao->update($taskCriteria, $data));
		}
		return ($count);
	}
	/**
	 * Reserve a waiting task of the MySQL storage, and start its processing (status, reservation token, processing start
	 * date and number of attempts).
	 * The first waiting tasks are searched without lock, then the first one is reserved by an update which fails if
	 * another process reserved it in the meantime (the other ones are then tried in a random order). If all of them were
	 * reserved by other processes, the search starts again, until a task is reserved or no task is waiting (each failed
	 * search means that other processes have reserved tasks, so the loop ends). Workers don't wait for locks held during
	 * a long time, and can't block each other (no deadlock).
	 * With retries enabled, the tasks are processed by date of next attempt (set at creation; the tasks put back in the
	 * queue by retryTask() have no date and are processed first); otherwise, by identifier.
	 * @param	null|int|string	$taskId	(optional) Identifier of the task to reserve. The first waiting task by default.
	 * @return	?array	The task data (with decoded parameters), or null if no task was reserved.
	 * @throws	\Exception	If the database can't be read or updated.
	 */
	private function _reserveSqlTask(null|int|string $taskId=null) : ?array {
		$db = $this->_dao->getDataBase();
		$table = $this->_dao->getQuotedTableName();
		$token = bin2hex(random_bytes(8));
		$sql = "UPDATE $table
		        SET " . $this->_quoteSqlField('token') . ' = ' . $db->quote($token) . ', ' .
		            $this->_quoteSqlField('status') . " = 'processing', " .
		            $this->_quoteSqlField('dateUpdate') . ' = CURRENT_TIMESTAMP';
		if ($this->_retries !== null) {
			$attemptsField = $this->_quoteSqlField('attempts');
			$sql .= ", $attemptsField = $attemptsField + 1";
		}
		while (true) {
			// search the first waiting tasks (the first one is tried first; if it was reserved by another process, the
			// other ones are tried in a random order, so workers don't all try to reserve the same task)
			$ids = [$taskId];
			if ($taskId === null) {
				$ids = $db->queryAll('SELECT ' . $this->_quoteSqlField('id') . " AS id
				                      FROM $table
				                      WHERE " . $this->_getSqlStateCriteria('waiting')->generate() . '
				                      ORDER BY ' . (($this->_retries !== null) ? ($this->_quoteSqlField('dateNextAttempt') . ', ') : '') .
				                                  $this->_quoteSqlField('id') . '
				                      LIMIT ' . self::SQL_RESERVATION_CANDIDATES, null, 'id');
				if (!$ids)
					return (null);
				$first = array_shift($ids);
				shuffle($ids);
				array_unshift($ids, $first);
			}
			// reserve a task, if it is still waiting (the status is enough: a waiting task never has a reservation token)
			foreach ($ids as $id) {
				$criteria = $this->_getSqlStateCriteria('waiting')->equal('id', $id);
				if ($this->_sqlRetry(fn() => $db->exec("$sql WHERE " . $criteria->generate())))
					break 2;
			}
			// the task was reserved by another process
			if ($taskId !== null)
				return (null);
		}
		// get the task
		$result = $this->_dao->search($this->_dao->criteria()->equal('token', $token), limitOffset: 0, limit: 1);
		$task = $result ? current($result) : null;
		if (!($task['id'] ?? null))
			return (null);
		if (is_string($task['data'] ?? null))
			$task['data'] = json_decode($task['data'], true);
		return ($task);
	}
	/**
	 * Return the criteria matching a task of the MySQL storage, if it is still reserved by the current process.
	 * @param	array	$task	Task data.
	 * @return	\Temma\Dao\Criteria	The criteria.
	 */
	private function _getSqlTaskCriteria(array $task) : \Temma\Dao\Criteria {
		$criteria = $this->_dao->criteria()->equal('id', $task['id']);
		if (isset($task['token']))
			$criteria->equal('token', $task['token']);
		return ($criteria);
	}
	/**
	 * Return the data of a task of the MySQL storage after a failed or interrupted processing.
	 * @param	?int	$delay	Number of seconds before the next attempt (0 to put back the task in the queue), or null
	 *				to put aside the task.
	 * @param	?string	$error	Error message (stored only if retries are enabled).
	 * @return	array	Associative array.
	 */
	private function _getSqlFailedData(?int $delay, ?string $error) : array {
		$data = [
			'token'  => null,
			'status' => ($delay === null) ? 'error' : 'waiting',
		];
		if ($this->_retries !== null) {
			$data['error'] = $error;
			if ($delay !== null)
				$data['dateNextAttempt'] = gmdate('Y-m-d H:i:s', time() + $delay);
		}
		return ($data);
	}
	/**
	 * Search tasks in the MySQL storage, sorted by identifier.
	 * With MySQL, the creation and update dates are returned as Unix timestamps (converted by the database server from
	 * the time zone of the session).
	 * @param	\Temma\Dao\Criteria	$criteria	Search criteria.
	 * @param	int			$limit		Maximum number of tasks.
	 * @return	array	List of tasks.
	 * @throws	\Exception	If the database can't be read.
	 */
	private function _searchSqlTasks(\Temma\Dao\Criteria $criteria, int $limit) : array {
		$db = $this->_dao->getDataBase();
		if ($db->getType() != 'mysql')
			return ($this->_dao->search($criteria, sort: 'id', limitOffset: 0, limit: $limit));
		$fields = array_merge(['id'], self::SQL_FIELDS, (($this->_retries === null) ? [] : self::SQL_RETRY_FIELDS));
		$columns = [];
		foreach ($fields as $field) {
			$column = $this->_quoteSqlField($field);
			if (in_array($field, ['dateCreation', 'dateUpdate']))
				$column = "UNIX_TIMESTAMP($column)";
			$columns[] = "$column AS " . $this->_dao->quoteIdentifier($field);
		}
		$sql = 'SELECT ' . implode(', ', $columns) . '
		        FROM ' . $this->_dao->getQuotedTableName() . '
		        WHERE ' . $criteria->generate() . '
		        ORDER BY ' . $this->_quoteSqlField('id') . '
		        LIMIT ' . $limit;
		return ($db->queryAll($sql));
	}
	/**
	 * Return the quoted name of a field of the MySQL table (it may be renamed in the configuration).
	 * @param	string	$field	Name of the field ("id", "status", "token"...).
	 * @return	string	The quoted name of the column.
	 */
	private function _quoteSqlField(string $field) : string {
		return ($this->_dao->quoteIdentifier($this->_dao->getFieldName($field)));
	}
	/**
	 * Execute an SQL query, and execute it again if it was interrupted by a deadlock.
	 * The query is not executed again if it was executed inside a transaction of the application: a deadlock rolls back
	 * the whole transaction, so the application must handle the error.
	 * @param	callable	$query	Function which executes the query.
	 * @return	mixed	The value returned by the function.
	 * @throws	\Exception	If the query failed for another reason, too many times, or inside a transaction.
	 */
	private function _sqlRetry(callable $query) : mixed {
		// the transaction state is read before the query (after a deadlock, the transaction doesn't exist anymore)
		$inTransaction = $this->_dao->getDataBase()->inTransaction();
		$attempt = 1;
		while (true) {
			try {
				return ($query());
			} catch (\Exception $e) {
				// deadlock: SQLSTATE 40001, MySQL error 1213
				$message = $e->getMessage();
				$deadlock = (str_contains($message, 'SQLSTATE[40001]') || str_contains($message, '1213 Deadlock'));
				if (!$deadlock || $inTransaction || ($attempt >= self::SQL_DEADLOCK_ATTEMPTS))
					throw $e;
			}
			$attempt++;
			usleep(random_int(10000, 50000));
		}
	}
	/**
	 * Reserve a task of the Redis storage (atomic operation), and start its processing: its status, processing start
	 * date and number of attempts are updated.
	 * @param	string	$taskId	Task identifier.
	 * @return	?array	The task data (with the "_claim" key, containing the reservation value), or null if the task was
	 *			already reserved, doesn't exist or is not ready.
	 */
	private function _reserveRedisTask(string $taskId) : ?array {
		if (!($claim = $this->_claimRedisTask($taskId)))
			return (null);
		$task = $this->_redis->hGet(self::REDIS_TASKS_HASH, $taskId);
		if (!is_array($task) || !$this->isTaskReady($task)) {
			// delayed task (put back in the queue too early, by a server whose clock is ahead): its identifier is put
			// back in the sorted set of delayed tasks (it may already be there)
			if ((($task['status'] ?? null) == 'waiting') && ($task['dateNextAttempt'] ?? null))
				$this->_redis->zAdd(self::REDIS_DELAYED_QUEUE_NAME, (int)strtotime($task['dateNextAttempt']), $taskId);
			$this->_releaseRedisClaim($taskId, $claim);
			return (null);
		}
		unset($task['dateNextAttempt']);
		$task['status'] = 'processing';
		$task['dateStart'] = date('c');
		$task['dateUpdate'] = $task['dateStart'];
		$task['attempts'] = (int)($task['attempts'] ?? 0) + 1;
		$this->_redis->hSet(self::REDIS_TASKS_HASH, $taskId, $task);
		$task['_claim'] = $claim;
		return ($task);
	}
	/**
	 * Create the reservation of a Redis task (atomic operation). A task is reserved during its processing, and during
	 * its modifications by the management methods.
	 * @param	string	$taskId	Task identifier.
	 * @return	?string	The reservation value (timestamp and random string), or null if the task is already reserved.
	 */
	private function _claimRedisTask(string $taskId) : ?string {
		$claim = time() . '-' . bin2hex(random_bytes(4));
		return ($this->_redis->hSetNx(self::REDIS_CLAIMS_HASH, $taskId, $claim) ? $claim : null);
	}
	/**
	 * Remove the reservation of a Redis task, if it was not replaced.
	 * @param	string	$taskId	Task identifier.
	 * @param	mixed	$claim	Reservation value.
	 */
	private function _releaseRedisClaim(string $taskId, mixed $claim) : void {
		if ($this->_redis->hGet(self::REDIS_CLAIMS_HASH, $taskId) === $claim)
			$this->_redis->hDel(self::REDIS_CLAIMS_HASH, $taskId);
	}
	/**
	 * Tell if a Redis task fetched by this process is still reserved by it (it may have been recovered by
	 * recoverTasks(), and reserved by another process). If not, and if the processing ends, a WARN message is logged and
	 * the identifier of the task is removed from the processing list.
	 * @param	array	$task		Task data.
	 * @param	bool	$endProcessing	(optional) False if the processing doesn't end (true by default).
	 * @return	bool	True if the task is still reserved by this process.
	 */
	private function _isRedisTaskOwner(array $task, bool $endProcessing=true) : bool {
		$taskId = (string)$task['id'];
		if (!isset($task['_claim']) || ($this->_redis->hGet(self::REDIS_CLAIMS_HASH, $taskId) === $task['_claim']))
			return (true);
		if (!$endProcessing)
			return (false);
		TµLog::log('Temma/Asynk', 'WARN', "Task '$taskId' not reserved by this process anymore (recovered by another process, or removed): it may have been processed twice.");
		$this->_redis->lRem(self::REDIS_PROCESSING_QUEUE_NAME, 1, $taskId);
		return (false);
	}
	/**
	 * End the processing of a Redis task: its identifier is removed from the processing list, and its reservation is
	 * removed (if it was not replaced).
	 * @param	array	$task	Task data.
	 */
	private function _endRedisProcessing(array $task) : void {
		$taskId = (string)$task['id'];
		$this->_redis->lRem(self::REDIS_PROCESSING_QUEUE_NAME, 1, $taskId);
		if (isset($task['_claim']))
			$this->_releaseRedisClaim($taskId, $task['_claim']);
	}
	/**
	 * Return the data of a Redis task after a failed or interrupted processing.
	 * @param	array	$task	Task data.
	 * @param	?int	$delay	Number of seconds before the next attempt (0 to put back the task in the queue), or null
	 *				to put aside the task.
	 * @param	?string	$error	Error message.
	 * @return	array	The new task data.
	 */
	private function _buildRedisFailedTask(array $task, ?int $delay, ?string $error) : array {
		unset($task['dateStart'], $task['dateNextAttempt'], $task['_claim']);
		$task['error'] = $error;
		$task['dateUpdate'] = date('c');
		if ($delay === null) {
			$task['status'] = 'error';
			$task['dateFailure'] = $task['dateUpdate'];
		} else {
			$task['status'] = 'waiting';
			if ($delay)
				$task['dateNextAttempt'] = date('c', time() + $delay);
		}
		return ($task);
	}
	/**
	 * Add the identifier of a Redis task to its list, after a failed or interrupted processing.
	 * @param	string	$taskId	Task identifier.
	 * @param	?int	$delay	Number of seconds before the next attempt (0 to put back the task in the queue), or null
	 *				if the task is put aside.
	 */
	private function _pushRedisFailedTask(string $taskId, ?int $delay) : void {
		if ($delay === null)
			$this->_redis->lPush(self::REDIS_FAILED_QUEUE_NAME, $taskId);
		else if ($delay)
			$this->_redis->zAdd(self::REDIS_DELAYED_QUEUE_NAME, time() + $delay, $taskId);
		else
			$this->_redis->lPush(self::REDIS_QUEUE_NAME, $taskId);
	}
	/**
	 * Put back a failed or delayed Redis task in the queue (at the end of the list, to be processed as soon as possible).
	 * The number of attempts is reset. The task is reserved during the operation.
	 * @param	string	$taskId		Task identifier.
	 * @param	bool	$acceptDelayed	True to accept delayed tasks (only failed tasks otherwise).
	 * @return	bool	True if the task was put back in the queue.
	 */
	private function _requeueRedisTask(string $taskId, bool $acceptDelayed) : bool {
		if (!($claim = $this->_claimRedisTask($taskId)))
			return (false);
		$task = $this->_redis->hGet(self::REDIS_TASKS_HASH, $taskId);
		$status = $task['status'] ?? null;
		if ($status == 'error') {
			// one occurrence, searched from the end of the list (see purgeFailedTasks())
			$this->_redis->lRem(self::REDIS_FAILED_QUEUE_NAME, -1, $taskId);
		} else if (($status != 'waiting') || !$acceptDelayed || !$this->_redis->zRem(self::REDIS_DELAYED_QUEUE_NAME, $taskId)) {
			// neither failed nor delayed: the identifier is removed from the failed list (the task was retried, or
			// doesn't exist)
			$this->_redis->lRem(self::REDIS_FAILED_QUEUE_NAME, -1, $taskId);
			$this->_releaseRedisClaim($taskId, $claim);
			return (false);
		}
		unset($task['dateNextAttempt'], $task['dateFailure'], $task['error']);
		$task['status'] = 'waiting';
		$task['attempts'] = 0;
		$task['dateUpdate'] = date('c');
		$this->_redis->hSet(self::REDIS_TASKS_HASH, $taskId, $task);
		// the reservation is removed before the addition to the queue, so a worker can reserve the task
		$this->_releaseRedisClaim($taskId, $claim);
		$this->_redis->rPush(self::REDIS_QUEUE_NAME, $taskId);
		return (true);
	}
	/**
	 * Put back in the Redis queue the delayed tasks whose new attempt date is reached.
	 * The delayed tasks are checked at most every REDIS_DELAYED_CHECK_INTERVAL seconds (unless the check is forced),
	 * by batches of REDIS_DELAYED_CHECK_LIMIT tasks. An identifier lost by a crash between the removal and the addition
	 * is repaired by recoverTasks().
	 * @param	bool	$force	(optional) True to check the delayed tasks even if the last check is recent.
	 */
	private function _promoteRedisDelayedTasks(bool $force=false) : void {
		$now = time();
		if (!$force && ($now < $this->_nextDelayedCheck))
			return;
		$this->_nextDelayedCheck = $now + self::REDIS_DELAYED_CHECK_INTERVAL;
		// the tasks are processed by batches, as long as batches are full (the loop stops if no identifier of a batch
		// was removed: they were removed by another process, or they are invalid)
		do {
			$removed = 0;
			$taskIds = $this->_redis->zRangeByScore(self::REDIS_DELAYED_QUEUE_NAME, '-inf', $now, 0, self::REDIS_DELAYED_CHECK_LIMIT);
			foreach ($taskIds as $taskId) {
				// the identifier is removed from the sorted set first: if another process did it, nothing is done
				if (!$this->_redis->zRem(self::REDIS_DELAYED_QUEUE_NAME, $taskId))
					continue;
				$removed++;
				$this->_redis->lPush(self::REDIS_QUEUE_NAME, $taskId);
			}
		} while ($removed && (count($taskIds) >= self::REDIS_DELAYED_CHECK_LIMIT));
	}
	/**
	 * Recover the tasks of the Redis storage whose processing has started (or which were touched) a long time ago, and
	 * repair the lists (see recoverTasks()). The lists are read first, then the tasks are read by batches; a task is
	 * read again before being modified.
	 * @param	int	$minutes	Number of minutes since the processing start or the last touch.
	 * @return	int	The number of recovered or repaired tasks.
	 * @throws	\Exception	If the storage can't be read or updated.
	 */
	private function _recoverRedisTasks(int $minutes) : int {
		$limitTime = time() - ($minutes * 60);
		$count = 0;
		// identifiers of the sorted set and of the lists (read before the tasks: a task modified after the reading of
		// the lists is too recent to be repaired)
		$delayedIds = array_flip(array_filter($this->_redis->zRangeByScore(self::REDIS_DELAYED_QUEUE_NAME, '-inf', '+inf'), 'is_string'));
		$lists = [];
		foreach ([self::REDIS_QUEUE_NAME, self::REDIS_FAILED_QUEUE_NAME, self::REDIS_PROCESSING_QUEUE_NAME] as $listName) {
			$lists[$listName] = [];
			foreach ($this->_redis->lRange($listName) as $element) {
				if (is_string($element)) {
					$lists[$listName][$element] = true;
					continue;
				}
				// invalid element (not a task identifier)
				TµLog::log('Temma/Asynk', 'WARN', "Invalid element in the Redis list '$listName', removed: " . json_encode($element, JSON_UNESCAPED_UNICODE));
				$this->_redis->lRem($listName, 0, $element);
			}
		}
		// old reservations of tasks which are not being processed (crash during a transition)
		foreach ($this->_redis->hGetAll(self::REDIS_CLAIMS_HASH) as $taskId => $claim) {
			$taskId = (string)$taskId;
			if ((int)$claim >= $limitTime)
				continue;
			$task = $this->_redis->hGet(self::REDIS_TASKS_HASH, $taskId);
			if (($task['status'] ?? null) != 'processing')
				$this->_releaseRedisClaim($taskId, $claim);
		}
		// tasks, read by batches
		$cursor = null;
		do {
			$tasks = $this->_redis->hScan(self::REDIS_TASKS_HASH, $cursor, self::REDIS_RECOVER_BATCH_SIZE);
			foreach ($tasks as $taskId => $task) {
				$taskId = (string)$taskId;
				if (!is_array($task)) {
					TµLog::log('Temma/Asynk', 'WARN', "Invalid Redis task '" . self::getLogId($taskId) . "', removed.");
					$this->_redis->hDel(self::REDIS_TASKS_HASH, $taskId);
					continue;
				}
				if ($this->_recoverRedisTask($taskId, $task, $limitTime, $delayedIds, $lists))
					$count++;
			}
		} while ($cursor);
		// identifiers of the processing list whose task is not being processed anymore
		foreach ($lists[self::REDIS_PROCESSING_QUEUE_NAME] as $taskId => $dummy) {
			$taskId = (string)$taskId;
			$task = $this->_redis->hGet(self::REDIS_TASKS_HASH, $taskId);
			if ((($task['status'] ?? null) != 'processing') && ($this->_redis->hGet(self::REDIS_CLAIMS_HASH, $taskId) === null))
				$this->_redis->lRem(self::REDIS_PROCESSING_QUEUE_NAME, 0, $taskId);
		}
		return ($count);
	}
	/**
	 * Recover a task of the Redis storage if its processing has started (or if it was touched) a long time ago, or add
	 * its identifier to the list matching its state if it was lost (see recoverTasks()).
	 * @param	string	$taskId		Task identifier.
	 * @param	array	$task		Task data.
	 * @param	int	$limitTime	Timestamp before which a processing is considered as interrupted.
	 * @param	array	$delayedIds	Identifiers of the sorted set of delayed tasks (as keys).
	 * @param	array	$lists		Identifiers of the waiting, failed and processing lists (list name => identifiers as keys).
	 * @return	bool	True if the task was recovered or repaired.
	 */
	private function _recoverRedisTask(string $taskId, array $task, int $limitTime, array $delayedIds, array $lists) : bool {
		// task being processed for a long time (crashed worker; the update date is set by the reservation and by
		// touchFetchedTask()): put back in the queue (without retries), new attempt planned, or task put aside; the
		// reservation of the worker is removed (if it is still running, it won't update the task)
		$isInterrupted = function($task) use ($limitTime) {
			$date = $task['dateUpdate'] ?? ($task['dateStart'] ?? null);
			return ((($task['status'] ?? null) == 'processing') && (!$date || (strtotime($date) < $limitTime)));
		};
		if (($task['status'] ?? null) == 'processing') {
			if (!$isInterrupted($task))
				return (false);
			$task = $this->_redis->hGet(self::REDIS_TASKS_HASH, $taskId);
			if (!is_array($task) || !$isInterrupted($task))
				return (false);
			$delay = ($this->_retries === null) ? 0 : $this->_getRecoveryDelay((int)($task['attempts'] ?? 0));
			$error = ($this->_retries === null) ? ($task['error'] ?? null) : self::INTERRUPTED_ERROR;
			$this->_redis->hSet(self::REDIS_TASKS_HASH, $taskId, $this->_buildRedisFailedTask($task, $delay, $error));
			$this->_redis->hDel(self::REDIS_CLAIMS_HASH, $taskId);
			$this->_pushRedisFailedTask($taskId, $delay);
			$this->_redis->lRem(self::REDIS_PROCESSING_QUEUE_NAME, 0, $taskId);
			return (true);
		}
		// lost identifier (crash between two operations)
		$status = $task['status'] ?? null;
		$lost = ((($status == 'error') && !isset($lists[self::REDIS_FAILED_QUEUE_NAME][$taskId])) ||
		         (($status == 'waiting') && !isset($delayedIds[$taskId]) && !isset($lists[self::REDIS_QUEUE_NAME][$taskId])));
		if (!$lost)
			return (false);
		// a recent task may be in transition
		$dateUpdate = strtotime($task['dateUpdate'] ?? ($task['creation'] ?? ''));
		if ($dateUpdate && ($dateUpdate > (time() - self::REDIS_RECOVER_MIN_AGE)))
			return (false);
		// the task must not be reserved, nor modified since its reading
		if (($this->_redis->hGet(self::REDIS_CLAIMS_HASH, $taskId) !== null) || ($this->_redis->hGet(self::REDIS_TASKS_HASH, $taskId) != $task))
			return (false);
		// the identifier is added to the list matching the state of the task (a task is processed only once even if
		// its identifier is several times in the lists)
		if ($status == 'error')
			$this->_redis->lPush(self::REDIS_FAILED_QUEUE_NAME, $taskId);
		else if ($this->isTaskReady($task))
			$this->_redis->lPush(self::REDIS_QUEUE_NAME, $taskId);
		else
			$this->_redis->zAdd(self::REDIS_DELAYED_QUEUE_NAME, (int)strtotime($task['dateNextAttempt']), $taskId);
		return (true);
	}
	/**
	 * Return the statistics of a Beanstalkd job, if it belongs to the tube of the transport.
	 * @param	int|string	$taskId	Job identifier.
	 * @return	?array	The statistics (see \Temma\Datasources\Beanstalk::stats()), or null if the job doesn't exist
	 *			or belongs to another tube.
	 */
	private function _getBeanstalkJobStats(int|string $taskId) : ?array {
		if (!($this->_transport instanceof \Temma\Datasources\Beanstalk))
			return (null);
		$stats = $this->_transport->stats((string)$taskId);
		if (!$stats || (($stats['tube'] ?? null) !== $this->_transport->getTube()))
			return (null);
		return ($stats);
	}
	/**
	 * Create again a Beanstalkd job (to reset its counters), and remove the original job.
	 * The new job is created delayed, so it can't be reserved before the removal of the original job; then it is
	 * kicked (if it can't be kicked, a WARN message is logged and it will be processed at the end of its delay at the
	 * latest). If the original job doesn't exist anymore (it was reserved by a worker in the meantime), the new job is
	 * removed. If the removal of the original job fails for another reason (no answer from the server...), the new job
	 * is kept delayed (the task may be processed twice, but it can't be lost), a WARN message is logged and the
	 * exception is thrown.
	 * The interruption signals (SIGINT, SIGTERM, SIGHUP) are blocked during the operation, if the pcntl extension is
	 * available: they are delivered at its end.
	 * @param	string	$jobId	Job identifier.
	 * @return	?string	Identifier of the new job, or null if the job was not created again.
	 * @throws	\Exception	If the message queue can't be read or updated.
	 */
	private function _recreateBeanstalkJob(string $jobId) : ?string {
		if (!($this->_transport instanceof \Temma\Datasources\Beanstalk) || !($job = $this->_transport->peek($jobId)))
			return (null);
		// the interruption signals are blocked until the end of the operation (if the pcntl extension is available),
		// so the command can't be stopped between the creation of the new job and the removal of the original one
		$oldSignals = [];
		$blocked = function_exists('pcntl_sigprocmask') && pcntl_sigprocmask(SIG_BLOCK, [SIGINT, SIGTERM, SIGHUP], $oldSignals);
		try {
			// the new job is created before the removal of the original one, so it can't be lost
			$newJobId = $this->_transport->write('', $job['data'], [
				'delay' => self::BEANSTALK_RECREATE_DELAY,
				'ttr'   => $this->_ttr,
			]);
			try {
				$this->_transport->remove($jobId);
			} catch (\Pheanstalk\Exception\JobNotFoundException $e) {
				// the original job was reserved or removed by another process: the new job (still delayed) is removed, so
				// the task is not processed twice
				try {
					$this->_transport->remove($newJobId);
				} catch (\Exception $removeError) {
					TµLog::log('Temma/Asynk', 'WARN', "Unable to remove the job '$newJobId' (copy of the job '$jobId'): " . self::cleanLogText($removeError->getMessage()));
				}
				return (null);
			} catch (\Exception $e) {
				// other error (no answer from the server...): the original job may have been removed anyway, so the new job
				// is kept (still delayed), and the task can't be lost
				TµLog::log('Temma/Asynk', 'WARN', "Unable to know if the job '$jobId' was removed, its copy '$newJobId' is kept (it will be processed in " . self::BEANSTALK_RECREATE_DELAY . ' seconds): ' . self::cleanLogText($e->getMessage()));
				throw $e;
			}
			// the new job is ready (if it can't be kicked, it will be processed at the end of its delay)
			try {
				$this->_transport->kick($newJobId);
			} catch (\Exception $e) {
				TµLog::log('Temma/Asynk', 'WARN', "Unable to kick the job '$newJobId', it will be processed within " . self::BEANSTALK_RECREATE_DELAY . ' seconds: ' . self::cleanLogText($e->getMessage()));
			}
			return ($newJobId);
		} finally {
			// the signals received in the meantime are delivered
			if ($blocked)
				pcntl_sigprocmask(SIG_SETMASK, $oldSignals);
		}
	}
	/**
	 * Return the criteria used to search the tasks in a given state, in the MySQL storage.
	 * @param	string	$state	Task state ("waiting", "delayed", "processing" or "failed").
	 * @return	?\Temma\Dao\Criteria	The criteria, or null if no task can be in this state (delayed tasks when retries are disabled).
	 */
	private function _getSqlStateCriteria(string $state) : ?\Temma\Dao\Criteria {
		$criteria = $this->_dao->criteria();
		if ($state == 'processing')
			return ($criteria->equal('status', ['reserved', 'processing']));
		if ($state == 'failed')
			return ($criteria->equal('status', 'error'));
		$criteria->equal('status', 'waiting');
		if ($this->_retries === null)
			return (($state == 'waiting') ? $criteria : null);
		// dates of next attempt are stored in UTC
		$now = gmdate('Y-m-d H:i:s');
		if ($state == 'delayed')
			return ($criteria->greaterThan('dateNextAttempt', $now));
		return ($criteria->and(
			$this->_dao->criteria('or')->equal('dateNextAttempt', null)
			                           ->lessOrEqualTo('dateNextAttempt', $now)
		));
	}
	/**
	 * Return the data used to put back a task in the queue, in the MySQL storage.
	 * @return	array	Associative array.
	 */
	private function _getSqlRetryData() : array {
		$data = [
			'token'  => null,
			'status' => 'waiting',
		];
		if ($this->_retries !== null) {
			$data['attempts'] = 0;
			$data['dateNextAttempt'] = null;
			$data['error'] = null;
		}
		return ($data);
	}
	/**
	 * Normalize a task read from the MySQL storage.
	 * @param	array	$task	Task data.
	 * @return	array	Normalized task (see getTask()).
	 */
	private function _normalizeSqlTask(array $task) : array {
		$status = $task['status'] ?? null;
		// dates of next attempt are stored in UTC
		$dateNextAttempt = $task['dateNextAttempt'] ?? null;
		$delayed = (($this->_retries !== null) && $dateNextAttempt && ($dateNextAttempt > gmdate('Y-m-d H:i:s')));
		$state = ($status == 'error') ? 'failed' :
		         (in_array($status, ['reserved', 'processing']) ? 'processing' :
		          ($delayed ? 'delayed' : 'waiting'));
		$data = $task['data'] ?? null;
		return ([
			'id'              => $task['id'] ?? null,
			'state'           => $state,
			'dateCreation'    => self::_formatSqlDate($task['dateCreation'] ?? null),
			'dateStart'       => ($state == 'processing') ? self::_formatSqlDate(($task['dateUpdate'] ?? null), true) : null,
			'target'          => $task['target'] ?? null,
			'action'          => $task['action'] ?? null,
			'data'            => is_string($data) ? json_decode($data, true) : $data,
			'attempts'        => isset($task['attempts']) ? (int)$task['attempts'] : null,
			'dateNextAttempt' => ($state == 'delayed') ? self::_formatDate($dateNextAttempt, true) : null,
			'error'           => $task['error'] ?? null,
		]);
	}
	/**
	 * Normalize a task read from the Redis storage.
	 * @param	array	$task	Task data.
	 * @return	array	Normalized task (see getTask()).
	 */
	private function _normalizeRedisTask(array $task) : array {
		$status = $task['status'] ?? null;
		$state = ($status == 'error') ? 'failed' :
		         (($status == 'processing') ? 'processing' :
		          ($this->isTaskReady($task) ? 'waiting' : 'delayed'));
		return ([
			'id'              => $task['id'] ?? null,
			'state'           => $state,
			'dateCreation'    => self::_formatDate($task['creation'] ?? null),
			'dateStart'       => ($state == 'processing') ? self::_formatDate($task['dateStart'] ?? null) : null,
			'target'          => $task['target'] ?? null,
			'action'          => $task['action'] ?? null,
			'data'            => $task['data'] ?? null,
			'attempts'        => (int)($task['attempts'] ?? 0),
			'dateNextAttempt' => ($state == 'delayed') ? self::_formatDate($task['dateNextAttempt'] ?? null) : null,
			'error'           => $task['error'] ?? null,
		]);
	}
	/**
	 * Normalize a Beanstalkd job.
	 * @param	array	$job	Job data (keys "id" and "data").
	 * @param	array	$stats	Job statistics.
	 * @return	array	Normalized task (see getTask()).
	 */
	private function _normalizeBeanstalkTask(array $job, array $stats) : array {
		$task = json_decode($job['data'], true);
		$task = is_array($task) ? $task : [];
		$states = [
			'ready'    => 'waiting',
			'delayed'  => 'delayed',
			'reserved' => 'processing',
			'buried'   => 'failed',
		];
		$state = $states[$stats['state'] ?? ''] ?? 'waiting';
		return ([
			'id'              => $job['id'],
			'state'           => $state,
			'dateCreation'    => self::_formatDate($task['creation'] ?? null),
			'dateStart'       => null,
			'target'          => is_string($task['target'] ?? null) ? $task['target'] : null,
			'action'          => is_string($task['action'] ?? null) ? $task['action'] : null,
			'data'            => $task['data'] ?? null,
			'attempts'        => $stats['reserves'] ?? null,
			'dateNextAttempt' => ($state == 'delayed') ? date('Y-m-d H:i:s', time() + ($stats['timeLeft'] ?? 0)) : null,
			'error'           => null,
		]);
	}
	/**
	 * Store a task in MySQL.
	 * @param	string	$target	Name of the object to execute.
	 * @param	string	$action	Name of the method to execute.
	 * @param	array	$params	Parameters list.
	 * @return	int	Task identifier.
	 */
	private function _storeTaskSql(string $target, string $action, array $params) : int {
		$data = [
			'dateCreation' => date('c'),
			'target'       => $target,
			'action'       => $action,
			'status'       => 'waiting',
			'data'         => json_encode($params, JSON_UNESCAPED_UNICODE),
		];
		// with retries enabled, the tasks are processed by date of next attempt (in UTC)
		if ($this->_retries !== null)
			$data['dateNextAttempt'] = gmdate('Y-m-d H:i:s');
		return ($this->_dao->create($data));
	}
	/**
	 * Store a task in Redis: the task is added to the hash of tasks, and its identifier to the waiting list.
	 * @param	string	$target	Name of the object to execute.
	 * @param	string	$action	Name of the method to execute.
	 * @param	array	$params	Parameters list.
	 * @return	string	Task identifier.
	 */
	private function _storeTaskRedis(string $target, string $action, array $params) : string {
		$taskId = self::_generateTaskId();
		$date = date('c');
		$this->_redis->hSet(self::REDIS_TASKS_HASH, $taskId, [
			'id'         => $taskId,
			'creation'   => $date,
			'dateUpdate' => $date,
			'target'     => $target,
			'action'     => $action,
			'status'     => 'waiting',
			'attempts'   => 0,
			'data'       => $params,
		]);
		$this->_redis->lPush(self::REDIS_QUEUE_NAME, $taskId);
		return ($taskId);
	}
	/**
	 * Send task data to a message queue (SQS or Beanstalkd).
	 * @param	string	$target	Name of the object to execute.
	 * @param	string	$action	Name of the method to execute.
	 * @param	array	$params	Parameters list.
	 */
	private function _transportQueue(string $target, string $action, array $params) : void {
		$this->_transport->set('', [
			'creation' => date('c'),
			'target'   => $target,
			'action'   => $action,
			'status'   => 'waiting',
			'data'     => $params,
		], ['ttr' => $this->_ttr]);
	}
	/**
	 * Format a date to the "YYYY-MM-DD HH:MM:SS" format, in the local time zone.
	 * @param	mixed	$date	The date (any format accepted by strtotime()).
	 * @param	bool	$utc	(optional) True if the date is in UTC and has no time zone information.
	 * @return	?string	The formatted date, or null if the date is not valid.
	 */
	static private function _formatDate(mixed $date, bool $utc=false) : ?string {
		if (!is_string($date) || ($date === '') || (($time = strtotime($utc ? "$date UTC" : $date)) === false))
			return (null);
		return (date('Y-m-d H:i:s', $time));
	}
	/**
	 * Format a date read from the MySQL storage to the "YYYY-MM-DD HH:MM:SS" format, in the local time zone.
	 * @param	mixed	$date	The date: Unix timestamp (MySQL), or string (other databases).
	 * @param	bool	$utc	(optional) True if the date is a string in UTC without time zone information (date set by
	 *				the database server).
	 * @return	?string	The formatted date, or null if the date is not valid.
	 */
	static private function _formatSqlDate(mixed $date, bool $utc=false) : ?string {
		if (is_int($date) || (is_string($date) && ctype_digit($date)))
			return (date('Y-m-d H:i:s', (int)$date));
		return (self::_formatDate($date, $utc));
	}
	/**
	 * Generate a unique task identifier.
	 * @return	string	The identifier (timestamp with microseconds and a random string).
	 */
	static private function _generateTaskId() : string {
		$f = microtime(true);
		$s = bin2hex(random_bytes(4));
		$s = \Temma\Utils\BaseConvert::convert($s, 16, 62);
		// "%F" is not locale-aware (the decimal separator is always a dot)
		return (sprintf('%.06F-%s', $f, $s));
	}
	/**
	 * Return the name of the Redis list containing the tasks in a given state (except delayed tasks).
	 * @param	string	$state	Task state.
	 * @return	string	The list name.
	 */
	static private function _getRedisListName(string $state) : string {
		return (match ($state) {
			'processing' => self::REDIS_PROCESSING_QUEUE_NAME,
			'failed'     => self::REDIS_FAILED_QUEUE_NAME,
			default      => self::REDIS_QUEUE_NAME,
		});
	}
	/**
	 * Parse the "retries" configuration.
	 * @param	mixed	$retries	Configuration value: true for the default delays, false or null to disable retries,
	 *					or a list of delays (integers in seconds, or strings with an optional unit:
	 *					"30s", "15m", "4h", "2d"; case-insensitive), up to MAX_RETRY_DELAY seconds
	 *					each, MAX_RETRIES delays at most.
	 * @return	?array	List of delays in seconds, or null if retries are not enabled.
	 * @throws	\Temma\Exceptions\Framework	If the configuration is not valid.
	 */
	static private function _parseRetries(mixed $retries) : ?array {
		if (($retries === null) || ($retries === false))
			return (null);
		if ($retries === true)
			$retries = self::DEFAULT_RETRIES;
		if (!is_array($retries))
			throw new TµFrameworkException("Invalid Asynk 'retries' configuration.", TµFrameworkException::CONFIG);
		if (count($retries) > self::MAX_RETRIES)
			throw new TµFrameworkException('Too many Asynk retry delays (' . self::MAX_RETRIES . ' at most).', TµFrameworkException::CONFIG);
		$units = [
			's' => 1,
			'm' => 60,
			'h' => 3600,
			'd' => 86400,
		];
		$delays = [];
		foreach ($retries as $delay) {
			if (is_int($delay) && ($delay >= 0) && ($delay <= self::MAX_RETRY_DELAY)) {
				$delays[] = $delay;
				continue;
			}
			if (!is_string($delay) || !preg_match('/^\s*(\d{1,10})\s*([smhd]?)\s*$/i', $delay, $matches) ||
			    (($seconds = (int)$matches[1] * $units[mb_strtolower($matches[2] ?: 's')]) > self::MAX_RETRY_DELAY))
				throw new TµFrameworkException("Invalid Asynk retry delay '" . json_encode($delay, JSON_UNESCAPED_UNICODE) . "'.", TµFrameworkException::CONFIG);
			$delays[] = $seconds;
		}
		return ($delays);
	}
}

