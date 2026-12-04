<?php

/**
 * AsynkManager
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/asynk
 */

namespace Temma\Cli;

use \Temma\Utils\Ansi as TµAnsi;
use \Temma\Utils\Text as TµText;

/**
 * Asynk tasks management CLI controller.
 *
 * Tasks can be in four states: "waiting" (waiting to be processed), "delayed" (waiting for a new attempt after
 * a failure), "processing" and "failed" (the processing has failed, and no new attempt is planned).
 *
 * Usage:
 * <code>
 * bin/comma AsynkManager/stats
 * bin/comma AsynkManager/list
 * bin/comma AsynkManager/list/failed
 * bin/comma AsynkManager/list --state=waiting --limit=50
 * bin/comma AsynkManager/show/123
 * bin/comma AsynkManager/retry/123
 * bin/comma AsynkManager/retry/all
 * bin/comma AsynkManager/remove/123
 * bin/comma AsynkManager/purge
 * bin/comma AsynkManager/recover --minutes=120
 * </code>
 * Error messages are written on the error output (exit code 1). An option given without value ("--id", "--state",
 * "--limit", "--minutes") is refused with an error message; "show", "retry" and "remove" executed without identifier
 * display "A task identifier is required."
 *
 * Possibilities depend on the configuration:
 * - MySQL and Redis storages (with or without xinetd): all actions are available;
 * - Beanstalkd: tasks can be counted, but only the first failed task can be listed; "recover" is not available
 *   (Beanstalkd puts back the jobs automatically); "retry" creates the job again, with a new identifier;
 * - SQS: tasks can only be counted (approximately); failed messages are managed by a dead-letter queue in AWS.
 */
class AsynkManager extends \Temma\Web\Controller {
	/** Constant: colors of the task states. */
	const STATE_COLORS = [
		'waiting'    => 'blue',
		'delayed'    => 'yellow',
		'processing' => 'cyan',
		'failed'     => 'red',
	];
	/** Asynk DAO. */
	private ?\Temma\Asynk\AsynkDao $_asynkDao = null;

	/**
	 * Init.
	 * @throws	\Temma\Exceptions\Http	If the command is executed by a web request (404 error).
	 */
	public function __wakeup() {
		// this command can't be executed by a web request
		if (PHP_SAPI !== 'cli')
			throw new \Temma\Exceptions\Http('AsynkManager is a command-line controller.', 404);
		try {
			$this->_asynkDao = $this->_loader->get('\Temma\Asynk\AsynkDao');
		} catch (\Throwable $throwable) {
			// invalid configuration
			$this->_error($throwable->getMessage());
		}
	}
	/**
	 * Show the number of tasks in each state.
	 */
	public function stats() {
		$stats = $this->_call(fn() => $this->_asynkDao->getStats());
		foreach ($stats as $state => $count) {
			print(TµAnsi::color(self::STATE_COLORS[$state], str_pad($state, 12)) .
			      (($count === null) ? TµAnsi::faint('unknown') : TµAnsi::bold((string)$count)) . "\n");
		}
	}
	/**
	 * List tasks (MySQL storage: sorted by identifier; Redis storage: waiting tasks in the order in which they will be
	 * processed, delayed tasks by date of next attempt, the other tasks in the order in which they entered their state;
	 * Beanstalkd: only the first failed task).
	 * @param	null|bool|string	$state	(optional) State of the tasks: "waiting", "delayed", "processing" or "failed".
	 *					All states by default.
	 * @param	bool|int|string		$limit	(optional) Maximum number of tasks (for each state). 20 by default, 1 at least.
	 */
	public function list(null|bool|string $state=null, bool|int|string $limit=20) {
		// an option given without value is a boolean
		if (is_bool($state) || ($state === ''))
			$this->_error('A task state is required.');
		$limit = self::_positiveInt($limit);
		if ($limit === null)
			$this->_error('The limit must be an integer greater than 0.');
		$tasks = $this->_call(fn() => $this->_asynkDao->listTasks($state, $limit));
		if ($tasks === null)
			$this->_error("Tasks can't be listed with this configuration" . ($state ? " (state '$state')" : '') . '.');
		if (!$tasks) {
			print(TµAnsi::faint('No task.') . "\n");
			return;
		}
		foreach ($tasks as $task) {
			// values on one line, without terminal control sequences
			$line = TµAnsi::bold(self::_clean((string)($task['id'] ?? '-'), true)) . ' ' .
			        TµAnsi::color(self::STATE_COLORS[$task['state']], $task['state']) . ' ' .
			        ($task['dateCreation'] ? (TµAnsi::faint(self::_clean($task['dateCreation'], true)) . ' ') : '') .
			        self::_clean(self::_string($task['target']) . '::' . self::_string($task['action']) . '()', true);
			if ($task['attempts'])
				$line .= TµAnsi::faint(' attempts: ' . (int)$task['attempts']);
			if ($task['dateNextAttempt'])
				$line .= TµAnsi::faint(' next attempt: ' . self::_clean($task['dateNextAttempt'], true));
			print("$line\n");
		}
	}
	/**
	 * Show a task.
	 * @param	null|bool|string	$id	Task identifier.
	 */
	public function show(null|bool|string $id=null) {
		$id = $this->_checkId($id);
		$task = $this->_call(fn() => $this->_asynkDao->getTask($id));
		if (!$task)
			$this->_error("Unknown task '" . self::_clean($id) . "'.");
		$labels = [
			'id'              => 'Identifier',
			'state'           => 'State',
			'dateCreation'    => 'Creation date',
			'dateStart'       => 'Processing start',
			'target'          => 'Object',
			'action'          => 'Method',
			'attempts'        => 'Attempts',
			'dateNextAttempt' => 'Next attempt',
			'error'           => 'Last error',
		];
		foreach ($labels as $key => $label) {
			if (($task[$key] === null) || ($task[$key] === ''))
				continue;
			// the values may come from user data: terminal control sequences are removed, and the following lines of
			// multi-line values are indented (so they can't be confused with other values)
			$value = str_replace("\n", "\n" . str_repeat(' ', 18), rtrim(self::_clean(self::_string($task[$key]))));
			if ($key == 'state')
				$value = TµAnsi::color(self::STATE_COLORS[$value], $value);
			else if ($key == 'error')
				$value = TµAnsi::color('red', $value);
			print(TµAnsi::faint(str_pad($label, 18)) . "$value\n");
		}
		print(TµAnsi::faint('Parameters') . "\n");
		print(self::_clean(json_encode($task['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . "\n");
	}
	/**
	 * Put back in the queue a failed or delayed task, to process it as soon as possible.
	 * Its number of attempts is reset (with Beanstalkd, the job is created again, with a new identifier, which is
	 * displayed).
	 * @param	null|bool|string	$id	Task identifier, or "all" for all the failed tasks.
	 */
	public function retry(null|bool|string $id=null) {
		$id = $this->_checkId($id);
		if ($id == 'all') {
			$count = $this->_call(fn() => $this->_asynkDao->retryFailedTasks());
			print(TµAnsi::color('green', "$count task(s) put back in the queue.") . "\n");
			return;
		}
		$newId = $this->_call(fn() => $this->_asynkDao->retryTask($id));
		if ($newId === null)
			$this->_error("Task '" . self::_clean($id) . "' not found, or neither failed nor delayed.");
		if ($newId != $id)
			print(TµAnsi::color('green', 'Task put back in the queue, with the new identifier ' . self::_clean($newId) . '.') . "\n");
		else
			print(TµAnsi::color('green', 'Task put back in the queue.') . "\n");
	}
	/**
	 * Remove a task permanently.
	 * @param	null|bool|string	$id	Task identifier.
	 */
	public function remove(null|bool|string $id=null) {
		$id = $this->_checkId($id);
		if (!$this->_call(fn() => $this->_asynkDao->removeTask($id)))
			$this->_error("Unknown task '" . self::_clean($id) . "', or task being processed.");
		print(TµAnsi::color('green', 'Task removed.') . "\n");
	}
	/**
	 * Remove permanently all the failed tasks.
	 */
	public function purge() {
		$count = $this->_call(fn() => $this->_asynkDao->purgeFailedTasks());
		print(TµAnsi::color('green', "$count failed task(s) removed.") . "\n");
	}
	/**
	 * Recover the tasks whose processing has started (or which were touched, see \Temma\Asynk\Task::touch()) a long
	 * time ago (their worker has probably crashed): if retries are enabled, a new attempt is planned or the task is put
	 * aside; otherwise, the task is put back in the queue.
	 * Not available with Beanstalkd and SQS, which do it automatically.
	 * @param	bool|int|string	$minutes	(optional) Number of minutes since the processing start or the last touch
	 *						(60 by default, 1 at least). It must be greater than the maximum processing
	 *						duration of a task, or than the maximum duration between two touches (2
	 *						minutes at least, as touches are sent once per minute at most), otherwise a
	 *						task could be processed twice.
	 */
	public function recover(bool|int|string $minutes=60) {
		$minutes = self::_positiveInt($minutes);
		if ($minutes === null)
			$this->_error('The number of minutes must be an integer greater than 0.');
		$count = $this->_call(fn() => $this->_asynkDao->recoverTasks($minutes));
		print(TµAnsi::color('green', "$count task(s) recovered.") . "\n");
	}

	/* ********** PRIVATE METHODS ********** */
	/**
	 * Call a function, and display the error message if an exception is thrown.
	 * @param	callable	$function	The function to call.
	 * @return	mixed	The value returned by the function.
	 */
	private function _call(callable $function) : mixed {
		try {
			return ($function());
		} catch (\Temma\Exceptions\Application $e) {
			$this->_error($e->getMessage());
		} catch (\Exception $e) {
			// storage or message queue error
			$this->_error('Error: ' . get_class($e) . ': ' . $e->getMessage());
		}
	}
	/**
	 * Check a task identifier given on the command line (an option given without value is a boolean, a missing
	 * identifier is null).
	 * @param	null|bool|string	$id	The given value.
	 * @return	string	The task identifier (the execution stops with an error message if no identifier was given).
	 */
	private function _checkId(null|bool|string $id) : string {
		if (is_null($id) || is_bool($id) || ($id === ''))
			$this->_error('A task identifier is required.');
		return ($id);
	}
	/**
	 * Display an error message on the error output, and exit.
	 * @param	string	$message	The message.
	 */
	private function _error(string $message) : never {
		fwrite(STDERR, TµAnsi::color('red', self::_clean($message)) . "\n");
		exit(1);
	}

	/* ********** PRIVATE STATIC METHODS ********** */
	/**
	 * Clean a string which may contain user data (task parameters, error messages), so that it can't be interpreted by
	 * the terminal: the ANSI escape sequences are removed; the other control characters (except line feeds and
	 * tabulations), the formatting characters (bidirectional, zero-width, soft hyphen, tags...), the line and paragraph
	 * separators are replaced by question marks.
	 * @param	string	$text		The text.
	 * @param	bool	$singleLine	(optional) True to replace the line feeds and tabulations by spaces.
	 * @return	string	The cleaned text.
	 */
	static private function _clean(string $text, bool $singleLine=false) : string {
		$text = TµText::ansiToText(mb_scrub($text, 'UTF-8'));
		$text = (string)preg_replace('/(?![\n\t])[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '?', $text);
		if ($singleLine)
			$text = str_replace(["\n", "\t"], ' ', $text);
		return ($text);
	}
	/**
	 * Convert a task value to a string (invalid values, stored by another application, are JSON-encoded).
	 * @param	mixed	$value	The value.
	 * @return	string	The string.
	 */
	static private function _string(mixed $value) : string {
		if (($value === null) || is_scalar($value))
			return ((string)$value);
		return ((string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
	}
	/**
	 * Convert a command-line option to a positive integer.
	 * @param	bool|int|string	$value	The value (integer, or string of digits; an option given without value, like
	 *					"--minutes", is a boolean).
	 * @return	?int	The integer, or null if the value is not an integer greater than 0.
	 */
	static private function _positiveInt(bool|int|string $value) : ?int {
		if (is_bool($value))
			return (null);
		if (is_string($value) && (!ctype_digit($value) || (mb_strlen($value, 'ascii') > 10)))
			return (null);
		$value = (int)$value;
		return (($value > 0) ? $value : null);
	}
}

