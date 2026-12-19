#!/usr/bin/php
<?php

/**
 * Validation script for the \Temma\Web\Test object (automated tests of an application):
 * - the cookies given to execData(), execResponse(), execOutput() and execLoader() are received by the application;
 * - without cookies, the application receives none (the cookies of a previous request are not kept);
 * - the session cookie carries the session from request to request (session stored in a file data source);
 * - the requested path received by the application ("URL" template variable, Request::getPathInfo()) starts with
 *   a slash and has no trailing slash, as for a request received from a web server.
 * Builds a dummy application in a temporary directory.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
\Temma\Base\Log::disable();

/* ********** DUMMY APPLICATION ********** */
$appPath = sys_get_temp_dir() . '/temma-web-test-' . getmypid();
foreach (['controllers', 'etc', 'log', 'tmp/sessions', 'templates'] as $dir)
	mkdir("$appPath/$dir", 0755, true);
register_shutdown_function(function() use ($appPath) {
	exec('rm -rf ' . escapeshellarg($appPath));
});
// controller which shows the received cookie, stores or reads a session value, and shows the requested path
file_put_contents("$appPath/controllers/Cookie.php", <<<'EOT'
	<?php

	class Cookie extends \Temma\Web\Controller {
		public function show() {
			$this['flavor'] = $_COOKIE['flavor'] ?? null;
			$this->_view('\Temma\Views\Json');
			$this['json'] = ['flavor' => $this['flavor']];
		}
		public function login() {
			$this->_session['userId'] = 42;
			$this['sessionId'] = $this->_session->getSessionId();
		}
		public function whoami() {
			$this['userId'] = $this->_session['userId'];
		}
		public function __invoke() {
			$this['path'] = $this['URL'];
		}
		public function path() {
			$this['path'] = $this['URL'];
			$this['parameters'] = func_get_args();
		}
	}

	EOT);
file_put_contents("$appPath/etc/temma.php", <<<EOT
	<?php

	return [
		'application' => [
			'dataSources'    => [
				'sess' => 'file://$appPath/tmp/sessions',
			],
			'sessionSource'  => 'sess',
			'rootController' => 'Cookie',
		],
		'loglevels' => 'CRIT',
	];

	EOT);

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

/* ********** TESTS ********** */
print(TµAnsi::bold("Cookies given to the \\Temma\\Web\\Test methods\n"));
$test = new \Temma\Web\Test($appPath, "$appPath/etc/temma.php");
$cookies = ['flavor' => 'chocolate'];
$data = $test->execData('/cookie/show', 'GET', null, $cookies);
check('execData(): the cookies are received by the application', ($data['flavor'] ?? null) === 'chocolate');
$response = $test->execResponse('/cookie/show', 'GET', null, $cookies);
check('execResponse(): the cookies are received by the application', ($response['flavor'] ?? null) === 'chocolate');
$output = $test->execOutput('/cookie/show', 'GET', null, $cookies);
check('execOutput(): the cookies are received by the application', str_contains($output, 'chocolate'));
$loader = $test->execLoader('/cookie/show', 'GET', null, $cookies);
check('execLoader(): the cookies are received by the application', ($loader->response['flavor'] ?? null) === 'chocolate');
$data = $test->execData('/cookie/show');
check('without cookies, the application receives none', array_key_exists('flavor', $data ?? []) && ($data['flavor'] === null));

print(TµAnsi::bold("Session carried by the session cookie\n"));
$data = $test->execData('/cookie/login');
$sessionId = $data['sessionId'] ?? null;
check('a session identifier is created', is_string($sessionId) && ($sessionId !== ''));
$data = $test->execData('/cookie/whoami', 'GET', null, ['TemmaSession' => $sessionId]);
check('the session value is read again with the session cookie', ($data['userId'] ?? null) === 42);
$data = $test->execData('/cookie/whoami');
check('without the session cookie, the session is empty', ($data['userId'] ?? null) === null);

print(TµAnsi::bold("Requested path\n"));
$data = $test->execData('/cookie/path/12/hello');
check('the "URL" template variable is the given path, without trailing slash', ($data['path'] ?? null) === '/cookie/path/12/hello');
check('the parameters are given to the action', ($data['parameters'] ?? null) === ['12', 'hello']);
$data = $test->execData('/cookie/path/12/hello/');
check('path given with a trailing slash: the slash is removed', ($data['path'] ?? null) === '/cookie/path/12/hello');
$data = $test->execData('cookie/path/12');
check('path given without leading slash: the slash is added', ($data['path'] ?? null) === '/cookie/path/12');
$data = $test->execData('/cookie');
check('path with a controller only', ($data['path'] ?? null) === '/cookie');
$data = $test->execData('/');
check('root path: the "URL" template variable is "/"', ($data['path'] ?? null) === '/');
$loader = $test->execLoader('/cookie/path/12');
check('Request::getPathInfo() returns the path without trailing slash', $loader->request->getPathInfo() === '/cookie/path/12');

/* ********** RESULT ********** */
print("\n");
if ($failed) {
	print(TµAnsi::color('red', "$failed test(s) failed out of $count.") . "\n");
	exit(1);
}
print(TµAnsi::color('green', "All tests passed ($count).") . "\n");

