#!/usr/bin/php
<?php

/**
 * Validation script for the Redis data source (\Temma\Datasources\Redis):
 * - the DSN is checked (a base which is not a number, a path, a query string, a fragment, a password and a socket path
 *   which is not absolute are refused).
 *
 * Then, with a temporary Redis server listening on a Unix socket (tests skipped if the redis-server program or the
 * phpredis extension is not available):
 * - the connection is opened again after an outage of the server, also when a command was sent during the outage
 *   (the data source closes the connection when a command fails, so the next command opens a new one);
 * - the connection is opened again after a restart of the server between two commands;
 * - the base given in the DSN is selected again after a reconnection, also after a read error and after a failed
 *   selection of the base (phpredis would reconnect by itself to the base 0);
 * - the data of the keys, lists, hashes and sorted sets are JSON-encoded without escaping the UTF-8 characters, and
 *   the elements of the lists and sorted sets are found by their value; mSet() ignores the values which can't be
 *   JSON-encoded;
 * - the expiration of the keys is given as a number of seconds or in an array of options;
 * - with a base which is not a number, the commands throw an exception (they are not executed on the base 0);
 * - when the server has reached its maximum number of clients, the commands throw an exception, also with the base 0.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
\Temma\Base\Log::disable();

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

/* ********** DSN ********** */
print(TµAnsi::bold("DSN of the Redis data source\n"));
$parameters = [];
foreach (['redis://localhost', 'redis://localhost/', 'redis://localhost:6380/3', 'redis-sock:///path/to/redis.sock', 'redis-sock:///path/to/redis.sock#2'] as $validDsn)
	$parameters[] = implode(' ', array_map('strval', (new \ReflectionProperty('\Temma\Datasources\Redis', '_params'))->getValue(\Temma\Datasources\Redis::factory($validDsn))));
check('host, base and port number are read from the DSN',
      $parameters === ['localhost 0 6379', 'localhost 0 6379', 'localhost 3 6380', '/path/to/redis.sock 0 ', '/path/to/redis.sock 2 ']);
// (DSN with a base which is not a number, a path, a query string, a fragment, a password, or a socket path which is not
// absolute)
$refused = 0;
$invalidDsns = ['redis://localhost/3/', 'redis://localhost/abc', 'redis://localhost/3?timeout=2', 'redis://localhost/ 3', 'redis://localhost/-1',
                'redis-sock:///path/to/redis.sock#abc', 'redis://localhost:secret@127.0.0.1:6380/1', 'redis://secret@localhost:6380/1',
                'redis://:secret@localhost/1', 'redis:///path/to/redis.sock', 'memcache://localhost', 'redis://localhost?password=secret',
                'redis://localhost#2', 'redis://localhost /2', 'redis-sock://:secret@/path/to/redis.sock', 'redis-sock://localhost',
                'redis-sock://path/to/redis.sock'];
foreach ($invalidDsns as $invalidDsn) {
	try {
		\Temma\Datasources\Redis::factory($invalidDsn);
	} catch (\Temma\Exceptions\Database $e) {
		if (($e->getCode() === \Temma\Exceptions\Database::FUNDAMENTAL) && str_starts_with($e->getMessage(), 'Invalid Redis DSN') &&
		    !str_contains($e->getMessage(), 'secret'))
			$refused++;
	}
}
check('invalid DSNs throw a Database exception (base which is not a number, password...)', $refused === count($invalidDsns));

/* ********** TEMPORARY REDIS SERVER ********** */
$redisServer = trim((string)shell_exec('command -v redis-server 2>/dev/null'));
if (!extension_loaded('redis') || !$redisServer) {
	print(TµAnsi::color('yellow', 'The redis-server program or the phpredis extension is not available, tests skipped.') . "\n");
	exit(0);
}
$tmpDir = sys_get_temp_dir() . '/temma-redis-test-' . getmypid();
mkdir($tmpDir);
$socket = "$tmpDir/redis.sock";
$process = null;
// starts the server and waits until it answers
function startServer() : void {
	global $redisServer, $socket, $tmpDir, $process;
	$process = proc_open([$redisServer, '--port', '0', '--unixsocket', $socket, '--save', '', '--appendonly', 'no', '--dir', $tmpDir],
	                     [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
	for ($i = 0; $i < 250; $i++) {
		try {
			$ping = new \Redis();
			if (file_exists($socket) && $ping->connect($socket) && $ping->ping())
				return;
		} catch (\Exception $e) {
		}
		usleep(20000);
	}
}
// stops the server
function stopServer() : void {
	global $process, $socket;
	proc_terminate($process);
	proc_close($process);
	$process = null;
	for ($i = 0; ($i < 250) && file_exists($socket); $i++)
		usleep(20000);
}
register_shutdown_function(function() use ($tmpDir) {
	global $process;
	if ($process)
		stopServer();
	shell_exec('rm -rf ' . escapeshellarg($tmpDir));
});
startServer();

/* ********** TESTS ********** */
print(TµAnsi::bold("Reconnection of the Redis data source\n"));
$redis = \Temma\Datasources\Redis::factory("redis-sock://$socket#3");
$redis->set('before', 'ok');
check('the data source works', $redis->get('before') === 'ok');
// restart of the server between two commands
stopServer();
startServer();
$redis->set('restart', 'ok');
check('restart of the server between two commands: the next command works', $redis->get('restart') === 'ok');
// command sent while the server is stopped
stopServer();
try {
	$redis->set('during', 'ko');
	$failedDuringOutage = false;
} catch (\Exception $e) {
	$failedDuringOutage = true;
}
check('command sent while the server is stopped: an exception is thrown', $failedDuringOutage);
try {
	$redis->set('stillDown', 'ko');
	$failedAgain = false;
} catch (\Exception $e) {
	$failedAgain = true;
}
check('command sent while the server is still stopped: an exception is thrown', $failedAgain);
startServer();
try {
	$redis->set('after', 'ok');
	$afterOutage = $redis->get('after');
} catch (\Exception $e) {
	$afterOutage = get_class($e) . ': ' . $e->getMessage();
}
check('after the outage, the connection is opened again', $afterOutage === 'ok');
$direct = new \Redis();
$direct->connect($socket);
$direct->select(3);
check('after the reconnection, the base given in the DSN is used', (bool)$direct->exists('after'));
// JSON encoding of the keys, lists, hashes and sorted sets
$utf8Data = ['text' => "été 😀 \u{FFFE}\u{FFFF}"];
$utf8Json = '{"text":"été 😀 \ufffe\uffff"}';
$redis->set('utf8-set', $utf8Data);
$redis->mSet(['utf8-mset' => $utf8Data]);
check("set() and mSet(): the UTF-8 characters are not escaped, except U+FFFE and U+FFFF",
      ($direct->get('utf8-set') === $utf8Json) && ($direct->get('utf8-mset') === $utf8Json) && ($redis->get('utf8-set') === $utf8Data));
$redis->hSet('utf8-hash', 'field', $utf8Data);
$redis->lPush('utf8-list', $utf8Data);
$redis->zAdd('utf8-zset', 1, $utf8Data);
check("lists, hashes and sorted sets: the UTF-8 characters are not escaped, except U+FFFE and U+FFFF",
      ($direct->hGet('utf8-hash', 'field') === $utf8Json) && ($direct->lIndex('utf8-list', 0) === $utf8Json) &&
      ($direct->zRange('utf8-zset', 0, -1) === [$utf8Json]) && ($redis->hGet('utf8-hash', 'field') === $utf8Data));
check("lists and sorted sets: an element with UTF-8 characters is found by its value",
      ($redis->zAdd('utf8-zset', 2, $utf8Data) === 0) && ($redis->zRem('utf8-zset', $utf8Data) === 1) &&
      ($redis->lRem('utf8-list', 0, $utf8Data) === 1) && ($direct->exists('utf8-zset', 'utf8-list') === 0));
$redis->rPush('utf8-list', $utf8Data);
$redis->hSetNx('utf8-hash', 'other', $utf8Data);
check("rPush() and hSetNx(): the UTF-8 characters are not escaped either",
      ($direct->lIndex('utf8-list', -1) === $utf8Json) && ($direct->hGet('utf8-hash', 'other') === $utf8Json));
check("mSet() ignores the values which can't be JSON-encoded, and writes the other ones",
      ($redis->mSet(['mset-first' => 'a', 'mset-invalid' => "\xff", 'mset-last' => ['b']]) === 2) &&
      ($redis->mGet(['mset-first', 'mset-invalid', 'mset-last']) === ['mset-first' => 'a', 'mset-invalid' => null, 'mset-last' => ['b']]));
// expiration given as a number of seconds or in an array of options
$redis->set('ttl-int', 'a', 600);
$redis->set('ttl-array', 'a', ['expiration' => 600]);
$redis->write('ttl-write', 'a', ['expiration' => 600]);
$redis->set('ttl-none', 'a');
$redis->set('ttl-other', 'a', ['permissions' => 0600]);
$isNear = fn(int $ttl) : bool => ($ttl > 590 && $ttl <= 600);
check("set() and write(): expiration given as a number of seconds or in an array of options",
      $isNear($direct->ttl('ttl-int')) && $isNear($direct->ttl('ttl-array')) && $isNear($direct->ttl('ttl-write')));
check("set(): no expiration by default, nor with an array of options without \"expiration\" key",
      ($direct->ttl('ttl-none') === -1) && ($direct->ttl('ttl-other') === -1));
$redis->mSet(['ttl-mset1' => 'a', 'ttl-mset2' => 'b'], ['expiration' => 600]);
$redis->mWrite(['ttl-mwrite' => 'a'], ['expiration' => 600]);
check("mSet() and mWrite(): expiration given in an array of options",
      $isNear($direct->ttl('ttl-mset1')) && $isNear($direct->ttl('ttl-mset2')) && $isNear($direct->ttl('ttl-mwrite')));
$redis->get('ttl-callback', fn() => 'a', ['expiration' => 600]);
check("get() with a callback: expiration given in an array of options", $isNear($direct->ttl('ttl-callback')));
// base which is not a number (object created without the factory): the commands are not executed on the base 0
$invalidBase = new \Temma\Datasources\Redis($socket, 'abc');
$invalidBaseErrors = 0;
foreach (['first', 'second'] as $value) {
	try {
		$invalidBase->set('invalid-base', $value);
	} catch (\Temma\Exceptions\Database $e) {
		$invalidBaseErrors++;
	} catch (\Throwable $e) {
	}
}
$direct->select(0);
$inBase0 = (bool)$direct->exists('invalid-base');
$direct->select(3);
check('base which is not a number: each command throws a Database exception, nothing is written in the base 0',
      ($invalidBaseErrors === 2) && !$inBase0);
// server which has reached its maximum number of clients: the connection is accepted, then closed by the server (the
// previous value is restored afterwards: the server may refuse a higher value, if the limit of open files is low)
$maxClients = $direct->config('GET', 'maxclients')['maxclients'];
$direct->config('SET', 'maxclients', '1');
$saturated = [];
foreach (["redis-sock://$socket", "redis-sock://$socket#3"] as $saturatedDsn) {
	try {
		$saturatedSource = \Temma\Datasources\Redis::factory($saturatedDsn);
		$saturatedSource->set('saturated', 'ko');
		$saturated[] = 'no exception';
	} catch (\Temma\Exceptions\Database $e) {
		$saturated[] = $e->getCode();
	}
}
$direct->config('SET', 'maxclients', $maxClients);
check('server which has reached its maximum number of clients: a Database exception is thrown, also with the base 0',
      $saturated === [\Temma\Exceptions\Database::CONNECTION, \Temma\Exceptions\Database::CONNECTION]);
$saturatedSource->set('notSaturated', 'ok');
check('when the server accepts clients again, the next command works', $saturatedSource->get('notSaturated') === 'ok');
// read error (server which doesn't answer during the command): phpredis would reconnect by itself to the base 0
// (the server is suspended with a signal: the posix and pcntl extensions are needed)
if (function_exists('posix_kill') && defined('SIGSTOP')) {
	ini_set('default_socket_timeout', '1');
	$redis = \Temma\Datasources\Redis::factory("redis-sock://$socket#3");
	$redis->set('beforeFreeze', 'ok');
	$serverPid = proc_get_status($process)['pid'];
	posix_kill($serverPid, SIGSTOP);
	try {
		$redis->set('frozen', 'ko');
		$readError = false;
	} catch (\Throwable $e) {
		$readError = true;
	} finally {
		// (the server is always resumed, so that it can be stopped at the end of the script)
		posix_kill($serverPid, SIGCONT);
	}
	check('command sent while the server doesn\'t answer: an exception is thrown', $readError);
	$redis->set('afterFreeze', 'ok');
	$direct->select(3);
	$inBase3 = (bool)$direct->exists('afterFreeze');
	$direct->select(0);
	$inBase0 = (bool)$direct->exists('afterFreeze');
	check('after a read error, the next command uses the base given in the DSN (not the base 0)', $inBase3 && !$inBase0);
	// connection opened while the server doesn't answer (the base can't be selected)
	$newSource = \Temma\Datasources\Redis::factory("redis-sock://$socket#3");
	posix_kill($serverPid, SIGSTOP);
	try {
		$newSource->set('frozenAtConnection', 'ko');
		$connectionError = false;
	} catch (\Throwable $e) {
		$connectionError = true;
	} finally {
		posix_kill($serverPid, SIGCONT);
	}
	check('first command sent while the server doesn\'t answer: an exception is thrown', $connectionError);
	$newSource->set('afterConnectionFreeze', 'ok');
	$direct->select(3);
	$inBase3 = (bool)$direct->exists('afterConnectionFreeze');
	$direct->select(0);
	$inBase0 = (bool)$direct->exists('afterConnectionFreeze');
	check('after a failed selection of the base, the next command uses the base given in the DSN (not the base 0)', $inBase3 && !$inBase0);
} else {
	print(TµAnsi::color('yellow', "The posix or pcntl extension is not available, read error tests skipped.\n"));
}

/* ********** RESULT ********** */
print(TµAnsi::bold($failed ? "$failed test(s) failed out of $count\n" : "All tests passed ($count)\n"));
exit($failed ? 1 : 0);

