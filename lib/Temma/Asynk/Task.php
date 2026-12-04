<?php

/**
 * Task
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/asynk
 */

namespace Temma\Asynk;

use \Temma\Base\Log as TµLog;

/**
 * Asynk task reserved by the current worker, during its processing.
 *
 * An instance is created by Asynk for the task being processed; it is available in the loader, under the
 * "__asynkCurrentTask" key, only during the processing (outside of an Asynk processing, the key returns null).
 * The touch() method tells that the processing is still running, so the task is not given to another worker. It can
 * be called at each iteration of a loop without further thought: the information is sent at most once per minute
 * (once per half time to run with Beanstalkd and SQS, if it is shorter); the other calls are ignored.
 *
 * <code>
 * foreach ($lines as $line) {
 *     $this->_importLine($line);
 *     // the processing is still running (null-safe call, the method may also be called synchronously)
 *     $this->_loader->__asynkCurrentTask?->touch();
 * }
 * </code>
 */
class Task {
	/** Constant: default minimal duration between two sendings of the touch information, in seconds. */
	const TOUCH_INTERVAL = 60;
	/** Asynk DAO. */
	private \Temma\Asynk\AsynkDao $_asynkDao;
	/** Task data. */
	private array $_task;
	/** Minimal duration between two sendings of the touch information, in seconds. */
	private int $_touchInterval;
	/** Time of the last sending of the touch information, in nanoseconds (monotonic clock; null if it was never sent). */
	private ?int $_lastTouch = null;

	/**
	 * Constructor. Used by Asynk.
	 * @param	\Temma\Asynk\AsynkDao	$asynkDao	Asynk DAO.
	 * @param	array			$task		Task data (as returned by AsynkDao::getNextTask() or AsynkDao::reserveTask()).
	 * @param	int			$touchInterval	(optional) Minimal duration between two sendings of the touch
	 *						information, in seconds (TOUCH_INTERVAL by default, 1 at least).
	 */
	public function __construct(\Temma\Asynk\AsynkDao $asynkDao, array $task, int $touchInterval=self::TOUCH_INTERVAL) {
		$this->_asynkDao = $asynkDao;
		$this->_task = $task;
		$this->_touchInterval = max(1, $touchInterval);
	}
	/**
	 * Return the identifier of the task (integer with MySQL, string with Redis and Beanstalkd; with SQS, the
	 * identifier of the message, which doesn't change when the message is received again).
	 * @return	int|string	The identifier.
	 */
	public function getId() : int|string {
		$id = $this->_task['id'];
		// SQS: the internal identifier also contains the receipt handle, which changes at each reception
		if (is_string($id) && str_starts_with($id, '[')) {
			$idParts = json_decode($id, true);
			if (is_string($idParts[0] ?? null))
				return ($idParts[0]);
		}
		return ($id);
	}
	/**
	 * Return the number of started attempts of the task, the current one included (1 for the first attempt).
	 * Without retries, the number of attempts is not counted with MySQL storage and Beanstalkd transport (1 is
	 * returned).
	 * @return	int	The number of attempts.
	 */
	public function getAttempts() : int {
		return (max(1, (int)($this->_task['attempts'] ?? 1)));
	}
	/**
	 * Tell that the processing of the task is still running, so the task is not given to another worker:
	 * - Beanstalkd: the reservation of the job is extended (its time to run starts again);
	 * - SQS: the message stays hidden for "ttr" seconds from now (12 hours minus one minute after its reception at
	 *   most);
	 * - MySQL and Redis: the update date of the task is set, so the task is not recovered by recoverTasks().
	 *
	 * The information is sent at most once per minute (with Beanstalkd and SQS, once per half time to run if it is
	 * shorter); the other calls are ignored. So this method can be called at each iteration of a loop without further
	 * thought. The first call sends the information immediately. If the information can't be sent (Beanstalkd
	 * reservation expired or lost with the connection, task recovered by another process, SQS message received more
	 * than 12 hours ago, error of the storage or of the message queue), a WARN message is logged, and no exception is
	 * thrown.
	 * With an SQL storage, when the information is sent, the buffered requests of the task waiting on the connection of
	 * the storage are executed first: if one of them fails, its exception is thrown.
	 * @throws	\Exception	If a buffered request of the task fails (SQL storage).
	 */
	public function touch() : void {
		// monotonic clock, not affected by the changes of the system clock
		$now = hrtime(true);
		if (($this->_lastTouch !== null) && (($now - $this->_lastTouch) < ($this->_touchInterval * 1000000000)))
			return;
		$this->_lastTouch = $now;
		// the buffered requests of the task are executed by the task (their failure is thrown to it), and not by the
		// request which updates the task
		$this->_asynkDao->execStorageBufferedRequests();
		$taskId = \Temma\Asynk\AsynkDao::getLogId($this->_task['id'] ?? '');
		try {
			if (!$this->_asynkDao->touchFetchedTask($this->_task))
				TµLog::log('Temma/Asynk', 'WARN', "Unable to touch the task '$taskId' (not reserved by this worker anymore: expired reservation or lost connection, task recovered by another process, or SQS message received more than 12 hours ago).");
		} catch (\Exception $e) {
			TµLog::log('Temma/Asynk', 'WARN', "Unable to touch the task '$taskId': " . \Temma\Asynk\AsynkDao::cleanLogText($e->getMessage()));
		}
	}
}

