#!/usr/bin/php
<?php

/**
 * Validation script for the session identifier (protection against session fixation).
 * - Sessions stored in a data source: an identifier received in cookie which matches no stored session is not
 *   used (a new one is created); a known identifier is kept.
 * - Session::regenerateId(): the identifier is replaced, the data are kept; the previous session is kept for a
 *   short time with the data it had before the call (data source), or left to PHP's garbage collector (native
 *   PHP sessions); nothing is done when the HTTP headers were already sent.
 * - The session lifetime and the permissions of the session files are given to the data source in an array of
 *   options; sessions stored in files are restricted to their owner.
 * - Sessions stored in an SQL database: the previous session expires by itself, and its identifier is not used
 *   anymore afterwards.
 * - Auth controller: the identifier is renewed when a user authenticates, and the previous session is not
 *   authenticated.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
\Temma\Base\Log::disable();
// the output is buffered, so the HTTP headers are not considered as sent (cookies can be sent)
ob_start();

/* ********** DUMMY APPLICATION ********** */
$appPath = sys_get_temp_dir() . '/temma-session-id-test-' . getmypid();
foreach (['controllers', 'etc', 'log', 'tmp/sessions', 'tmp/native', 'templates', 'var'] as $dir)
	mkdir("$appPath/$dir", 0755, true);
register_shutdown_function(function() use ($appPath) {
	exec('rm -rf ' . escapeshellarg($appPath));
});
ini_set('session.save_path', "$appPath/tmp/native");
ini_set('session.use_cookies', '1');
ini_set('session.use_only_cookies', '1');
// controller with a protected page
file_put_contents("$appPath/controllers/Secret.php", <<<'EOT'
	<?php

	class Secret extends \Temma\Web\Controller {
		#[\Temma\Attributes\Auth(redirect: '/auth/login', storeUrl: true)]
		public function page() {
			return (self::EXEC_HALT);
		}
	}

	EOT);
file_put_contents("$appPath/etc/temma.php", "<?php\n\nreturn " . var_export([
	'application' => [
		'dataSources'   => [
			'db'   => "sqlite:$appPath/var/db.sq3",
			'sess' => "file://$appPath/tmp/sessions",
		],
		'sessionSource' => 'sess',
	],
	'routes'      => ['auth' => '\Temma\Controllers\Auth'],
	'plugins'     => ['_pre' => ['\Temma\Controllers\Auth']],
], true) . ";\n");
$db = \Temma\Base\Datasource::factory("sqlite:$appPath/var/db.sq3");
$db->exec('CREATE TABLE User (id INTEGER PRIMARY KEY AUTOINCREMENT, date_creation TEXT, date_last_login TEXT, date_last_access TEXT,
                             email TEXT NOT NULL UNIQUE, name TEXT, roles TEXT, services TEXT)');
$db->exec('CREATE TABLE AuthToken (token TEXT PRIMARY KEY, expiration TEXT, user_id INTEGER)');
$db->exec("INSERT INTO User (id, email, name) VALUES (1, 'alice@example.com', 'Alice')");

/* ********** TEST OBJECTS ********** */
/** Data source which keeps its data in memory, and remembers the lifetime given for each key. */
class MemorySource extends \Temma\Base\Datasource {
	/** Stored data (static: the session object uses a clone of the data source). */
	static public array $data = [];
	/** Lifetime given when each key was written. */
	static public array $durations = [];

	/**
	 * Returns a stored data.
	 * @param	string	$key			Key of the data.
	 * @param	mixed	$defaultOrCallback	(optional) Not used.
	 * @param	mixed	$options		(optional) Not used.
	 * @return	mixed	The data, or null.
	 */
	public function get(string $key, mixed $defaultOrCallback=null, mixed $options=null) : mixed {
		return (self::$data[$key] ?? null);
	}
	/**
	 * Stores a data.
	 * @param	string	$key		Key of the data.
	 * @param	mixed	$value		(optional) Value of the data. The data is removed if it is null.
	 * @param	mixed	$options	(optional) Options given by the session.
	 * @return	mixed	Always true.
	 */
	public function set(string $key, mixed $value=null, mixed $options=null) : mixed {
		if ($value === null) {
			unset(self::$data[$key]);
			unset(self::$durations[$key]);
			return (true);
		}
		self::$data[$key] = $value;
		self::$durations[$key] = $options;
		return (true);
	}
}

/* ********** HELPERS ********** */
$count = 0;
$failed = 0;
// displays the result of a test
function check(string $label, bool $ok) : void {
	global $count, $failed;
	$count++;
	if (!$ok)
		$failed++;
	print(TµAnsi::faint(sprintf('%02d', $count)) . ' ' .
	      TµAnsi::color(($ok ? 'green' : 'red'), ($ok ? 'OK' : 'KO')) . ' ' .
	      "$label\n");
}
// creates a session stored in the memory data source, as if the browser had sent the given identifier
function memorySession(?string $cookie) : \Temma\Base\Session {
	$_COOKIE = $cookie ? ['TestSession' => $cookie] : [];
	return (\Temma\Base\Session::factory(new MemorySource(), 'TestSession', 3600));
}
// tells if a "Set-Cookie" header was sent for the given session identifier (always true if the headers can't be read)
function cookieSent(string $sessionId) : bool {
	if (!function_exists('xdebug_get_headers'))
		return (true);
	foreach (xdebug_get_headers() as $header) {
		if (str_starts_with($header, "Set-Cookie: TestSession=$sessionId;"))
			return (true);
	}
	return (false);
}

/* ********** TESTS ********** */
print(TµAnsi::bold("Identifier received in cookie (data source)\n"));
$session = memorySession(null);
$firstId = $session->getSessionId();
check('without cookie: a 32 hexadecimal characters identifier is created', preg_match('/^[0-9a-f]{32}$/', $firstId) === 1);
check('without cookie: nothing is stored while the session is empty', MemorySource::$data === []);
$session['basket'] = 'apples';
check('data stored under the identifier, with the session duration',
      (MemorySource::$data["sess:$firstId"]['data'] ?? null) === ['basket' => 'apples'] && MemorySource::$durations["sess:$firstId"] === ['expiration' => 3600, 'permissions' => 0600]);
$session = memorySession($firstId);
check('known identifier: kept, and its data are loaded', $session->getSessionId() === $firstId && $session['basket'] === 'apples');
$unknownId = str_repeat('a', 32);
$session = memorySession($unknownId);
check('unknown identifier: not used, a new one is created',
      $session->getSessionId() !== $unknownId && preg_match('/^[0-9a-f]{32}$/', $session->getSessionId()) === 1);
$session['foo'] = 'bar';
check('unknown identifier: data stored under the new identifier only',
      !isset(MemorySource::$data["sess:$unknownId"]) && (MemorySource::$data['sess:' . $session->getSessionId()]['data'] ?? null) === ['foo' => 'bar']);
check('unknown identifier: the new identifier is sent in cookie', cookieSent($session->getSessionId()));
$session = memorySession($firstId);
$session->clean();
$session = memorySession($firstId);
check('identifier of a cleaned session: not used anymore', $session->getSessionId() !== $firstId);

print("\n" . TµAnsi::bold("regenerateId() (data source)\n"));
MemorySource::$data = MemorySource::$durations = [];
$session = memorySession(null);
$session['basket'] = 'apples';
$oldId = $session->getSessionId();
$session = memorySession($oldId);
$result = $session->regenerateId();
$newId = $session->getSessionId();
check('the identifier is replaced', $result === true && $newId !== $oldId && preg_match('/^[0-9a-f]{32}$/', $newId) === 1);
check('the data are kept in the session, and stored under the new identifier with the session duration',
      $session['basket'] === 'apples' && (MemorySource::$data["sess:$newId"]['data'] ?? null) === ['basket' => 'apples'] &&
      MemorySource::$durations["sess:$newId"] === ['expiration' => 3600, 'permissions' => 0600]);
check('the new identifier is sent in cookie', cookieSent($newId));
check('the previous session is kept with its data, for 5 minutes',
      (MemorySource::$data["sess:$oldId"]['data'] ?? null) === ['basket' => 'apples'] &&
      MemorySource::$durations["sess:$oldId"] === ['expiration' => \Temma\Base\Session::REPLACED_DURATION, 'permissions' => 0600] && \Temma\Base\Session::REPLACED_DURATION === 300);
$session['currentUserId'] = 12;
check('data written afterwards go in the new session only',
      (MemorySource::$data["sess:$newId"]['data']['currentUserId'] ?? null) === 12 && !isset(MemorySource::$data["sess:$oldId"]['data']['currentUserId']));
$late = memorySession($oldId);
check('request with the previous identifier: it keeps this identifier, and sees the data of before the call',
      $late->getSessionId() === $oldId && $late['basket'] === 'apples' && $late['currentUserId'] === null);
$next = memorySession($newId);
check('request with the new identifier: it sees all the data', $next->getSessionId() === $newId && $next['currentUserId'] === 12);
MemorySource::$data = MemorySource::$durations = [];
$session = memorySession(null);
$session['basket'] = 'pears';
$oldId = $session->getSessionId();
$session->regenerateId();
check('identifier never received by the browser: its session is removed',
      !isset(MemorySource::$data["sess:$oldId"]) && (MemorySource::$data['sess:' . $session->getSessionId()]['data'] ?? null) === ['basket' => 'pears']);
$session = memorySession(null);
$oldId = $session->getSessionId();
check('empty session: the identifier is replaced too', $session->regenerateId() === true && $session->getSessionId() !== $oldId);

print("\n" . TµAnsi::bold("regenerateId() (native PHP sessions)\n"));
$_COOKIE = [];
$session = \Temma\Base\Session::factory(null, 'NativeSession');
$session['basket'] = 'apples';
$oldId = $session->getSessionId();
$result = $session->regenerateId();
$newId = $session->getSessionId();
check('the identifier is replaced, the data are kept', $result === true && $newId !== $oldId && $newId === session_id() && $session['basket'] === 'apples');
$session['currentUserId'] = 12;
session_write_close();
$oldContent = (string)@file_get_contents("$appPath/tmp/native/sess_$oldId");
$newContent = (string)@file_get_contents("$appPath/tmp/native/sess_$newId");
check('the previous session file is kept, with the data of before the call', str_contains($oldContent, 'apples') && !str_contains($oldContent, 'currentUserId'));
check('the new session file has all the data', str_contains($newContent, 'apples') && str_contains($newContent, 'currentUserId'));
check('no active session: nothing is done', $session->regenerateId() === false);

print("\n" . TµAnsi::bold("Sessions stored in files (no data lifetime)\n"));
mkdir("$appPath/tmp/files");
// creates a session stored in files, as if the browser had sent the given identifier
function fileSession(?string $cookie) : \Temma\Base\Session {
	global $appPath;
	$_COOKIE = $cookie ? ['TestSession' => $cookie] : [];
	return (\Temma\Base\Session::factory(\Temma\Base\Datasource::factory("file://$appPath/tmp/files"), 'TestSession', 3600));
}
$session = fileSession(null);
$session['basket'] = 'apples';
$session['fruit'] = 'pear';
$oldId = $session->getSessionId();
check('the session file is restricted to its owner, whatever the session duration',
      (fileperms("$appPath/tmp/files/sess:$oldId") & 0777) === 0600);
$session = fileSession($oldId);
check('the session is read back and can be written again', $session['basket'] === 'apples' && $session['fruit'] === 'pear');
$session->regenerateId();
$newId = $session->getSessionId();
$session['currentUserId'] = 12;
$late = fileSession($oldId);
$late['late'] = true;
check('regenerateId(): the previous session is kept, and can still be read and written',
      $newId !== $oldId && $late->getSessionId() === $oldId && $late['basket'] === 'apples' && $late['currentUserId'] === null &&
      (fileperms("$appPath/tmp/files/sess:$oldId") & 0777) === 0600);
$next = fileSession($newId);
check('regenerateId(): the new session has all the data', $next['currentUserId'] === 12 && $next['basket'] === 'apples' && $next['late'] === null);

print("\n" . TµAnsi::bold("Sessions stored in an SQL database\n"));
$sessionDb = \Temma\Base\Datasource::factory("sqlite:$appPath/var/sessions.sq3");
$sessionDb->exec('CREATE TABLE TemmaData (
                      "key"       VARCHAR(255) NOT NULL PRIMARY KEY,
                      data        TEXT,
                      expiration  BIGINT
                  )');
// creates a session stored in the SQL database, as if the browser had sent the given identifier
function sqlSession(?string $cookie) : \Temma\Base\Session {
	global $sessionDb;
	$_COOKIE = $cookie ? ['TestSession' => $cookie] : [];
	return (\Temma\Base\Session::factory($sessionDb, 'TestSession', 3600));
}
// returns the remaining lifetime of a stored session (null if it is not stored)
function sqlSessionLifetime(string $sessionId) : ?int {
	global $sessionDb;
	$line = $sessionDb->queryOne('SELECT expiration FROM TemmaData WHERE "key" = ' . $sessionDb->quote("sess:$sessionId"));
	return (isset($line['expiration']) ? ((int)$line['expiration'] - time()) : null);
}
$session = sqlSession(null);
$session['basket'] = 'apples';
$oldId = $session->getSessionId();
check('the session is stored with its lifetime', abs((sqlSessionLifetime($oldId) ?? 0) - 3600) <= 5);
$session = sqlSession($oldId);
$session->regenerateId();
$newId = $session->getSessionId();
$session['currentUserId'] = 12;
check('regenerateId(): the previous session expires after REPLACED_DURATION seconds, the new one has the session lifetime',
      $newId !== $oldId && abs((sqlSessionLifetime($oldId) ?? 0) - \Temma\Base\Session::REPLACED_DURATION) <= 5 &&
      abs((sqlSessionLifetime($newId) ?? 0) - 3600) <= 5);
$late = sqlSession($oldId);
check('regenerateId(): a late request with the previous identifier finds its session, without the authentication',
      $late->getSessionId() === $oldId && $late['basket'] === 'apples' && $late['currentUserId'] === null);
$sessionDb->exec('UPDATE TemmaData SET expiration = ' . (time() - 1) . ' WHERE "key" = ' . $sessionDb->quote("sess:$oldId"));
$expired = sqlSession($oldId);
check('once the previous session has expired, its identifier is not used anymore',
      $expired->getSessionId() !== $oldId && $expired['basket'] === null && sqlSession($newId)['currentUserId'] === 12);

print("\n" . TµAnsi::bold("Auth controller: identifier renewed at login\n"));
$test = new \Temma\Web\Test($appPath, "$appPath/etc/temma.php");
// first request: the requested URL is stored in session
$response = $test->execResponse('/secret/page');
$anonymousId = $test->getLoader()->session->getSessionId();
check('anonymous user: redirected to the login page, a session is created',
      rtrim((string)$response->getRedirection(), '/') === '/auth/login' && $test->getLoader()->session->get('authRequestedUrl') !== null);
// authentication with a magic link
$token = 'abcdefghjkmn';
$db->exec("INSERT INTO AuthToken (token, expiration, user_id) VALUES ('" . hash('sha256', $token) . "', '" . date('Y-m-d H:i:s', time() + 3600) . "', 1)");
$response = $test->execResponse("/auth/check/$token", 'GET', null, ['TemmaSession' => $anonymousId]);
$session = $test->getLoader()->session;
$authenticatedId = $session->getSessionId();
check('login: the user is authenticated and sent to the requested URL',
      (int)$session->get('currentUserId') === 1 && rtrim((string)$response->getRedirection(), '/') === '/secret/page');
check('login: the session identifier is renewed', $authenticatedId !== $anonymousId && preg_match('/^[0-9a-f]{32}$/', $authenticatedId) === 1);
$response = $test->execResponse('/secret/page', 'GET', null, ['TemmaSession' => $anonymousId]);
check('previous identifier: not authenticated (redirected to the login page), and the identifier is not changed',
      rtrim((string)$response->getRedirection(), '/') === '/auth/login' && $test->getLoader()->session->get('currentUserId') === null &&
      $test->getLoader()->session->getSessionId() === $anonymousId);
$response = $test->execResponse('/secret/page', 'GET', null, ['TemmaSession' => $authenticatedId]);
check('new identifier: authenticated (the protected page is accessible)',
      !$response->getRedirection() && (int)$test->getLoader()->session->get('currentUserId') === 1 &&
      $test->getLoader()->session->getSessionId() === $authenticatedId);
$response = $test->execResponse("/auth/check/$token", 'GET', null, ['TemmaSession' => $anonymousId]);
check('magic link used a second time with the previous identifier: refused',
      $test->getLoader()->session->get('__authStatus') === 'badToken' && $test->getLoader()->session->get('currentUserId') === null);

print("\n" . TµAnsi::bold("HTTP headers already sent\n"));
MemorySource::$data = MemorySource::$durations = [];
$session = memorySession(null);
$session['basket'] = 'apples';
$oldId = $session->getSessionId();
$session = memorySession($oldId);
// the buffered output is sent: from now on, cookies can't be sent anymore
ob_end_flush();
flush();
check('the identifier is not replaced, and the session is not modified',
      headers_sent() && $session->regenerateId() === false && $session->getSessionId() === $oldId &&
      array_keys(MemorySource::$data) === ["sess:$oldId"] && MemorySource::$durations["sess:$oldId"] === ['expiration' => 3600, 'permissions' => 0600]);

// summary
print("\n");
if ($failed) {
	print(TµAnsi::color('red', "$failed test(s) failed out of $count.") . "\n");
	exit(1);
}
print(TµAnsi::color('green', "All tests passed ($count).") . "\n");

