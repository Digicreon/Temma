<?php

/**
 * Worker
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2023-2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/asynk
 */

namespace Temma\Cli\Asynk;

use \Temma\Base\Log as TµLog;
use \Temma\Exceptions\Framework as TµFrameworkException;

/**
 * Asynk worker executed by crontab or running as a daemon.
 *
 * This object fetches waiting tasks, processes them and removes them.
 * When the processing of a task fails, a new attempt is planned if retries are enabled ("retries" key of the "x-asynk"
 * configuration), except if the failure comes from a PHP error (\Error), if the target object or method doesn't exist,
 * or if the task ended normally but left open a transaction on the connection of the SQL storage of Asynk.
 * Otherwise, the task is put aside (with SQS and without retries, the message is delivered again after its
 * visibility timeout). See the AsynkManager command.
 * The code of the tasks must end its transactions (commit or rollback): only the connection of the SQL storage of
 * Asynk is checked. A transaction left open on it by a task is rolled back and an ERROR message is logged; if the task
 * ended normally, it fails without new attempt (if it threw an exception, the usual retry rules apply).
 * See \Temma\Asynk\AsynkDao::executeTask().
 * If the storage or the message queue can't be reached, an ERROR message is logged: the daemon closes its connections
 * (they are opened again at the next loop) and waits for the loop delay before continuing; the crontab execution
 * stops with the exit code 1.
 * When the worker receives a SIGTERM or SIGINT signal (with the pcntl extension), it ends the processing of the current
 * task before stopping (with Beanstalkd and SQS, a waiting worker stops within 20 seconds; a task received during this
 * wait is processed before stopping; with SQS, copies of failed messages coming back together are all put aside first,
 * which may delay the stop). The signal interrupts the sleep() and usleep() calls of the current task, which continues
 * its processing.
 * At each loop, the log messages buffered during the previous loop ("bufferingLoglevels" configuration) are removed.
 */
class Worker extends \Temma\Web\Controller {
	/** Constant: default delay between two loops (in seconds). */
	const DEFAULT_LOOP_DELAY = 60;
	/** Constant: maximum delay between two loops (in seconds). */
	const MAX_LOOP_DELAY = 4294967295;
	/** Asynk DAO. */
	private ?\Temma\Asynk\AsynkDao $_asynkDao = null;
	/** True when a stop signal was received. */
	private bool $_stop = false;

	/** Init. */
	public function __wakeup() {
		$this->_asynkDao = $this->_loader['\Temma\Asynk\AsynkDao'];
	}
	/**
	 * Loop indefinitely (worker).
	 * When no task is waiting, the worker sleeps for the loop delay ("loopDelay" key of the "x-asynk" configuration,
	 * one second at least), except with a Beanstalkd transport or an SQS transport with a long polling duration greater
	 * than 0 in the DSN: the worker waits for the next task, and processes it as soon as it is available (a stop signal
	 * is taken into account within 20 seconds).
	 * @throws	\Temma\Exceptions\Framework	If the "loopDelay" configuration is not valid.
	 */
	public function __invoke() {
		$this->_process(true);
	}
	/**
	 * Loop as long as there are waiting tasks (crontab).
	 * With a Beanstalkd transport (or an SQS transport with a long polling duration greater than 0 in the DSN), the
	 * method ends when no task was received during the wait (20 seconds at most).
	 * @throws	\Temma\Exceptions\Framework	If the "loopDelay" configuration is not valid.
	 */
	public function crontab() {
		$this->_process(false);
	}

	/* ********** PRIVATE METHODS ********** */
	/**
	 * Fetch tasks and process them. Can loop indefinitely or as long as tasks are waiting.
	 * @param	bool	$infiniteLoop	True to loop indefinitely.
	 * @throws	\Temma\Exceptions\Framework	If the "loopDelay" configuration is not valid.
	 */
	private function _process(bool $infiniteLoop) : void {
		// loop delay: number of seconds (integer or string of digits), one second at least
		$sleep = $this->_loader->config->xtra('asynk', 'loopDelay', self::DEFAULT_LOOP_DELAY);
		if (is_string($sleep) && ctype_digit($sleep) && (mb_strlen($sleep, 'ascii') <= 10))
			$sleep = (int)$sleep;
		if (!is_int($sleep) || ($sleep < 0) || ($sleep > self::MAX_LOOP_DELAY))
			throw new TµFrameworkException("Invalid Asynk 'loopDelay' configuration.", TµFrameworkException::CONFIG);
		$sleep = max(1, $sleep);
		$this->_handleSignals();
		// loop
		while (!$this->_stop) {
			// the log messages buffered during the previous loop are removed (they were not needed: no message was
			// written), so they don't pile up in memory
			TµLog::clearBuffer();
			try {
				// get next task
				$task = $this->_asynkDao->getNextTask();
				// no task found? (with Beanstalkd and SQS with long polling, getNextTask() has already waited for a task)
				if (!$task) {
					if (!$infiniteLoop)
						break;
					if (!$this->_asynkDao->waitsForTasks())
						$this->_sleep($sleep);
					continue;
				}
				// process the task, and remove it if the processing was successful
				if ($this->_asynkDao->executeTask($task))
					$this->_asynkDao->removeFetchedTask($task);
			} catch (\Exception $e) {
				// error caused by the stop signal (interrupted network call): the worker stops
				if ($this->_isStopRequested()) {
					TµLog::log('Temma/Asynk', 'INFO', 'Asynk worker interrupted by a signal: ' . \Temma\Asynk\AsynkDao::cleanLogText(get_class($e) . ': ' . $e->getMessage()));
					break;
				}
				// storage or message queue error (unreachable or restarted server...): the connections are closed, they
				// will be opened again
				TµLog::log('Temma/Asynk', 'ERROR', 'Asynk worker error: ' . \Temma\Asynk\AsynkDao::cleanLogText(get_class($e) . ': ' . $e->getMessage()));
				$this->_asynkDao->reconnect();
				if (!$infiniteLoop)
					exit(1);
				$this->_sleep($sleep);
			}
		}
		if ($this->_stop)
			TµLog::log('Temma/Asynk', 'INFO', 'Asynk worker stopped by a signal.');
	}
	/**
	 * Catch the SIGTERM and SIGINT signals (if the pcntl extension is available), to stop the worker between two tasks.
	 */
	private function _handleSignals() : void {
		if (!function_exists('pcntl_async_signals'))
			return;
		pcntl_async_signals(true);
		foreach ([SIGTERM, SIGINT] as $signal)
			pcntl_signal($signal, fn() => ($this->_stop = true));
	}
	/**
	 * Tell if a stop signal was received (the property is modified by the signal handler, at any time).
	 * @return	bool	True if the worker must stop.
	 */
	private function _isStopRequested() : bool {
		return ($this->_stop);
	}
	/**
	 * Wait during a given duration, unless a stop signal is received.
	 * @param	int	$seconds	Number of seconds.
	 */
	private function _sleep(int $seconds) : void {
		$end = time() + $seconds;
		while (!$this->_stop && (time() < $end))
			sleep(1);
	}
}

