<?php

/**
 * Inetd
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2023-2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/asynk
 */

namespace Temma\Cli\Asynk;

use \Temma\Base\Log as TµLog;

/**
 * Asynk worker executed by inetd super-daemon.
 *
 * This object expects to receive a task identifier on its standard input (128 bytes and 5 seconds at most).
 * The task is processed and removed, if it is waiting (a delayed task, or a task already processed by the crontab,
 * is ignored). If its processing fails, a new attempt is planned (if retries are enabled; the new attempt is
 * processed by the crontab) or the task is put aside.
 */
class Inetd extends \Temma\Web\Controller {
	/** Constant: maximum duration of the reading of the task identifier, in seconds. */
	const READ_TIMEOUT = 5;
	/** Constant: maximum length of the task identifier, in bytes. */
	const MAX_ID_LENGTH = 128;
	/** Streams opened on /dev/null, which replace the standard input, output and error output. */
	protected array $_nullStreams = [];
	/** Asynk DAO. */
	private ?\Temma\Asynk\AsynkDao $_asynkDao = null;

	/**
	 * Init. Nothing is sent to the client: the standard output and the error output (which are the network
	 * connection) are closed and replaced by /dev/null. The output of the task, the PHP errors, the log messages
	 * written on php://stdout or php://stderr and the output of the external commands are discarded.
	 * The STDOUT and STDERR constants of PHP can't be used by the tasks (a write throws a TypeError): use a log file
	 * or a log manager.
	 */
	public function __wakeup() {
		// close the standard output and the error output, and open /dev/null twice (the opened files get the lowest
		// free descriptors, 1 and 2; otherwise, the next opened file would get them and receive the output)
		fclose(STDOUT);
		fclose(STDERR);
		$this->_nullStreams = [fopen('/dev/null', 'w'), fopen('/dev/null', 'w')];
		try {
			$this->_asynkDao = $this->_loader->get('\Temma\Asynk\AsynkDao');
		} catch (\Throwable $initError) {
			TµLog::log('Temma/Asynk', 'ERROR', 'Asynk initialization error: ' . \Temma\Asynk\AsynkDao::cleanLogText(get_class($initError) . ': ' . $initError->getMessage()));
			exit(1);
		}
	}
	/**
	 * Get a task identifier on the standard input, process the task and remove it (if its processing was successful).
	 * Once the identifier is read, the standard input is replaced by /dev/null (the STDIN constant of PHP can't be used
	 * by the tasks).
	 */
	public function __invoke() {
		// get task identifier (limited length and wait duration, the identifier comes from the network)
		$taskId = trim(self::_readLine(STDIN, self::MAX_ID_LENGTH, self::READ_TIMEOUT));
		// the standard input (the network connection) is replaced by /dev/null, so the task and the external commands it
		// executes can't read data from the network client
		fclose(STDIN);
		$this->_nullStreams[] = fopen('/dev/null', 'r');
		if (!$taskId) {
			TµLog::log('Temma/Asynk', 'INFO', 'Empty task identifier.');
			exit(0);
		}
		// get the task
		$task = $this->_asynkDao->getTaskFromId($taskId);
		if (!$task) {
			// the task may have been processed by the crontab
			TµLog::log('Temma/Asynk', 'INFO', "Unknown task '" . \Temma\Asynk\AsynkDao::getLogId($taskId) . "'.");
			exit(0);
		}
		// delayed task, or task processed by the crontab
		if (!$this->_asynkDao->isTaskReady($task)) {
			TµLog::log('Temma/Asynk', 'INFO', "Task '{$task['id']}' not ready to be processed.");
			exit(0);
		}
		// reserve the task
		$task = $this->_asynkDao->reserveTask($task);
		if (!$task) {
			TµLog::log('Temma/Asynk', 'INFO', "Task '" . \Temma\Asynk\AsynkDao::getLogId($taskId) . "' reserved by another process.");
			exit(0);
		}
		// task processing (the new attempts are processed by the crontab)
		if (!$this->_asynkDao->executeTask($task))
			exit(1);
		// task deletion
		$this->_asynkDao->removeFetchedTask($task);
	}

	/* ********** PRIVATE STATIC METHODS ********** */
	/**
	 * Read a line from a stream, with a maximum length and a maximum total duration.
	 * @param	mixed	$stream		The stream.
	 * @param	int	$maxLength	Maximum length, in bytes.
	 * @param	int	$timeout	Maximum duration, in seconds.
	 * @return	string	The read data (without the line feed), possibly incomplete.
	 */
	static private function _readLine(mixed $stream, int $maxLength, int $timeout) : string {
		$end = microtime(true) + $timeout;
		$line = '';
		stream_set_blocking($stream, false);
		while ((mb_strlen($line, 'ascii') < $maxLength) && (($remaining = $end - microtime(true)) > 0)) {
			$read = [$stream];
			$write = $except = null;
			if (!stream_select($read, $write, $except, (int)$remaining, (int)(fmod($remaining, 1) * 1000000)))
				break;
			$data = fread($stream, $maxLength - mb_strlen($line, 'ascii'));
			if (($data === false) || ($data === ''))
				break;
			$line .= $data;
			if (str_contains($line, "\n"))
				return (strstr($line, "\n", true));
		}
		return ($line);
	}
}

