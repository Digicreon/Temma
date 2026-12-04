#!/usr/bin/php
<?php

/**
 * Validation script for the buffering of the log messages (\Temma\Base\Log::setBufferingThreshold()):
 * - without buffering threshold, the messages under the threshold are dropped;
 * - the buffering thresholds work like the thresholds: a class without its own buffering threshold uses the default
 *   buffering threshold (string or 'default' key), a class with its own buffering threshold uses it;
 * - with a list of buffering thresholds without 'default' key, the messages of the other classes are not buffered;
 * - the buffered messages are written, in their order, before the next written message, and only once;
 * - clearBuffer() removes the buffered messages without writing them.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;
use \Temma\Base\Log as TµLog;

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
/**
 * Write log messages and return the written messages (without date nor request identifier).
 * @param	array	$messages	List of messages: each one is a list (class, level, text).
 * @return	array	List of written texts.
 */
function logMessages(array $messages) : array {
	ob_start();
	foreach ($messages as [$class, $level, $text])
		TµLog::log($class, $level, $text);
	$output = ob_get_clean();
	$result = [];
	foreach (explode("\n", trim($output)) as $line) {
		if (preg_match('/: (\S+)$/', $line, $matches))
			$result[] = $matches[1];
	}
	return ($result);
}
TµLog::logToStdOut();

/* ********** TESTS ********** */
print(TµAnsi::bold("Buffering of the log messages\n"));
TµLog::setThreshold('WARN');
$written = logMessages([['App/Billing', 'NOTE', 'note1'], ['App/Billing', 'ERROR', 'error1']]);
check('without buffering threshold, the messages under the threshold are dropped', $written === ['error1']);

TµLog::setBufferingThreshold('NOTE');
$written = logMessages([
	['App/Billing', 'NOTE', 'note1'],
	['App/Billing', 'INFO', 'info1'],
	['Temma/Web', 'WARN', 'warn1'],
]);
check('default buffering threshold (string): the messages of any class are buffered, then written before the next written message',
      $written === ['note1', 'warn1']);
$written = logMessages([['App/Billing', 'ERROR', 'error2']]);
check('the buffered messages are written only once', $written === ['error2']);

TµLog::setThreshold(['default' => 'WARN', 'App/Quiet' => 'ERROR']);
TµLog::setBufferingThreshold(['default' => 'NOTE', 'App/Verbose' => 'DEBUG']);
$written = logMessages([
	['App/Verbose', 'DEBUG', 'debug1'],
	['App/Other', 'DEBUG', 'debug2'],
	['App/Other', 'NOTE', 'note2'],
	['App/Quiet', 'WARN', 'warn2'],
	['App/Other', 'WARN', 'warn3'],
]);
check('a class uses its own buffering threshold, the other classes use the default one (also a class with its own threshold)',
      $written === ['debug1', 'note2', 'warn2', 'warn3']);

TµLog::setThreshold('WARN');
TµLog::setBufferingThreshold(null);
TµLog::setBufferingThreshold(['App/Verbose' => 'DEBUG']);
$written = logMessages([
	['App/Verbose', 'INFO', 'info2'],
	['App/Other', 'NOTE', 'note3'],
	['App/Other', 'WARN', 'warn4'],
]);
check('a list of buffering thresholds without default value: the messages of the other classes are not buffered',
      $written === ['info2', 'warn4']);

TµLog::setBufferingThreshold('DEBUG');
$written = logMessages([['App/Other', 'INFO', 'info3']]);
TµLog::clearBuffer();
$written = array_merge($written, logMessages([['App/Other', 'NOTE', 'note4'], ['App/Other', 'ERROR', 'error3']]));
check('clearBuffer() removes the buffered messages without writing them', $written === ['note4', 'error3']);

/* ********** RESULT ********** */
print(TµAnsi::bold($failed ? "$failed test(s) failed out of $count\n" : "All tests passed ($count)\n"));
exit($failed ? 1 : 0);

