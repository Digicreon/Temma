#!/usr/bin/php
<?php

/**
 * Validation script for the HTTP method of the routes of the Router plugin.
 * Builds a dummy application, then checks for each scenario which action is executed:
 * - a route is used only for the HTTP method given at its beginning ("GET:/path"), or for every method when it
 *   starts with "*:";
 * - a route defined for the method of the request is preferred to a route defined for every method;
 * - the HTTP method is mandatory: a route which doesn't start with a method, even when one of its typed
 *   parameters contains a colon, is a configuration error;
 * - the HTTP method must be in upper case (or "*"): any other method is a configuration error.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;
use \Temma\Exceptions\Framework as TµFrameworkException;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
\Temma\Base\Log::disable();

/* ********** DUMMY APPLICATION ********** */
$appPath = sys_get_temp_dir() . '/temma-router-method-test-' . getmypid();
foreach (['controllers', 'etc', 'log', 'tmp', 'templates'] as $dir)
	mkdir("$appPath/$dir", 0755, true);
register_shutdown_function(function() use ($appPath) {
	exec('rm -rf ' . escapeshellarg($appPath));
});

// controller whose actions tell which one was executed, and with which parameters
file_put_contents("$appPath/controllers/Main.php", <<<'EOT'
	<?php

	class Main extends \Temma\Web\Controller {
		public function read(?string $id=null) {
			$this['trace'] = 'read' . (isset($id) ? ":$id" : '');
		}
		public function write(?string $id=null) {
			$this['trace'] = 'write' . (isset($id) ? ":$id" : '');
		}
		public function any(?string $id=null) {
			$this['trace'] = 'any' . (isset($id) ? ":$id" : '');
		}
	}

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
// executes a request with the given routes, and returns the trace of the executed action, 'http:<code>' if an HTTP
// error was raised, or 'config' if the configuration of the routes was refused
function getTrace(array $routes, string $url, string $httpMethod='GET') : ?string {
	global $appPath;
	static $configNumber = 0;
	// each scenario has its own configuration file
	$configNumber++;
	$config = [
		'application' => ['enableSessions' => false],
		'loglevels'   => 'CRIT',
		'plugins'     => ['_pre' => ['\Temma\Plugins\Router']],
		'x-router'    => $routes,
	];
	$configPath = "$appPath/etc/temma-$configNumber.php";
	file_put_contents($configPath, "<?php\n\nreturn " . var_export($config, true) . ";\n");
	try {
		$test = new \Temma\Web\Test($appPath, $configPath);
		$data = $test->execData($url, $httpMethod);
	} catch (\Temma\Exceptions\Http $e) {
		return ('http:' . $e->getCode());
	} catch (TµFrameworkException $e) {
		return (($e->getCode() == TµFrameworkException::CONFIG) ? 'config' : 'framework');
	}
	return (is_array($data) ? ($data['trace'] ?? null) : null);
}

/* ********** TESTS ********** */
print(TµAnsi::bold("Routes restricted to an HTTP method\n"));
$routes = [
	'GET:/item/[id:int]'    => '\Main::read($id)',
	'POST:/item/[id:int]'   => '\Main::write($id)',
	'DELETE:/item/[id:int]' => '\Main::any($id)',
	'GET:/items'            => '\Main::read',
	'GET:/'                 => '\Main::read("root")',
];
check("GET route requested with GET (read:12)", getTrace($routes, '/item/12') === 'read:12');
check("POST route requested with POST (write:12)", getTrace($routes, '/item/12', 'POST') === 'write:12');
check("DELETE route requested with DELETE (any:12)", getTrace($routes, '/item/12', 'DELETE') === 'any:12');
check("no route for the PUT method: 404 error", getTrace($routes, '/item/12', 'PUT') === 'http:404');
check("static GET route requested with GET (read)", getTrace($routes, '/items') === 'read');
check("static GET route requested with POST: 404 error", getTrace($routes, '/items', 'POST') === 'http:404');
check("GET route of the root path (read:root)", getTrace($routes, '/') === 'read:root');

print(TµAnsi::bold("Routes used for every HTTP method\n"));
$routes = [
	'*:/item/[id:int]' => '\Main::any($id)',
	'*:/items'         => '\Main::any',
	'POST:/items'      => '\Main::write',
];
check("'*' route requested with GET (any:12)", getTrace($routes, '/item/12') === 'any:12');
check("'*' route requested with POST (any:12)", getTrace($routes, '/item/12', 'POST') === 'any:12');
check("'*' route requested with DELETE (any:12)", getTrace($routes, '/item/12', 'DELETE') === 'any:12');
check("'*' and POST routes on the same path, requested with GET: '*' route (any)", getTrace($routes, '/items') === 'any');
check("'*' and POST routes on the same path, requested with POST: POST route (write)", getTrace($routes, '/items', 'POST') === 'write');

print(TµAnsi::bold("Routes without HTTP method\n"));
check("static route without method: configuration error",
      getTrace(['/items' => '\Main::any'], '/items') === 'config');
check("route without method, with a typed parameter: configuration error",
      getTrace(['/item/[id:int]' => '\Main::any($id)'], '/item/12') === 'config');
check("route without method nor leading slash: configuration error",
      getTrace(['items' => '\Main::any'], '/items') === 'config');
check("route with an empty method: configuration error",
      getTrace([':/items' => '\Main::any'], '/items') === 'config');
check("route without method: configuration error, even when another route is requested",
      getTrace(['GET:/items' => '\Main::read', '/other' => '\Main::any'], '/items') === 'config');

print(TµAnsi::bold("Routes with a bad HTTP method\n"));
check("method in lower case: configuration error",
      getTrace(['get:/items' => '\Main::any'], '/items') === 'config');
check("method in mixed case: configuration error",
      getTrace(['Get:/items' => '\Main::any'], '/items') === 'config');
check("list of methods: configuration error",
      getTrace(['GET,POST:/items' => '\Main::any'], '/items') === 'config');
check("method with a space: configuration error",
      getTrace([' GET:/items' => '\Main::any'], '/items') === 'config');
check("double star: configuration error",
      getTrace(['**:/items' => '\Main::any'], '/items') === 'config');
check("star followed by a method: configuration error",
      getTrace(['*GET:/items' => '\Main::any'], '/items') === 'config');

// summary
print("\n");
if ($failed) {
	print(TµAnsi::color('red', "$failed test(s) failed out of $count.") . "\n");
	exit(1);
}
print(TµAnsi::color('green', "All tests passed ($count).") . "\n");

