#!/usr/bin/php
<?php

/**
 * Validation script for the "URL" template variable when the Router plugin is used.
 * Builds a dummy application whose actions copy the "URL", "CONTROLLER" and "ACTION" template variables, then checks
 * what each scenario gives:
 * - the Router plugin doesn't modify "URL", which stays the requested path (static route, route with parameters,
 *   route restricted to an HTTP method, route with a namespaced controller), while "CONTROLLER" and "ACTION" are
 *   the ones defined by the route;
 * - when another plugin has modified "URL" before the Router plugin (the Language plugin removes the language
 *   prefix), its value is kept;
 * - the Auth attribute stores the requested path in session when the "storeUrl" parameter is set.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
\Temma\Base\Log::disable();

/* ********** DUMMY APPLICATION ********** */
$appPath = sys_get_temp_dir() . '/temma-router-url-test-' . getmypid();
foreach (['controllers', 'etc', 'log', 'tmp/sessions', 'templates', 'lib/RouterTest'] as $dir)
	mkdir("$appPath/$dir", 0755, true);
register_shutdown_function(function() use ($appPath) {
	exec('rm -rf ' . escapeshellarg($appPath));
});

// body of the actions: copy of the template variables set by the framework and the plugins
$copy = <<<'EOT'
	$this['seen'] = [
		'url'        => $this['URL'],
		'controller' => $this['CONTROLLER'],
		'action'     => $this['ACTION'],
		'parameters' => func_get_args(),
	];
	EOT;
$files = [
	// controller reachable by its URL and by the routes
	'controllers/Main.php' => <<<EOT
		class Main extends \Temma\Web\Controller {
			public function show(?string \$id=null, ?string \$title=null) {
				$copy
			}
			public function index() {
				$copy
			}
			#[\Temma\Attributes\Auth(storeUrl: true)]
			public function account() {
				$copy
			}
		}
		EOT,
	// controller in a namespace, reachable by a route only
	'lib/RouterTest/Catalog.php' => <<<EOT
		namespace RouterTest;

		class Catalog extends \Temma\Web\Controller {
			public function search(?string \$term=null) {
				$copy
			}
		}
		EOT,
];
foreach ($files as $path => $code)
	file_put_contents("$appPath/$path", "<?php\n\n$code\n");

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
// creates the test object of a scenario, with its own configuration file
function getTest(array $prePlugins, array $extraConfig=[]) : \Temma\Web\Test {
	global $appPath;
	static $configNumber = 0;
	$configNumber++;
	$config = [
		'application' => ['enableSessions' => false],
		'loglevels'   => 'CRIT',
		'plugins'     => ['_pre' => $prePlugins],
		'x-router'    => [
			'*:/api/list'                         => '\\Main::index',
			'*:/api/items/[id:int]/[title:string]' => '\\Main::show($id, $title)',
			'GET:/api/read/[id:int]'              => '\\Main::show($id)',
			'POST:/api/write/[id:int]'            => '\\Main::show($id, "written")',
			'*:/api/catalog/[term:string]'        => '\\RouterTest\\Catalog::search($term)',
			'*:/private/account'                  => '\\Main::account',
		],
	];
	$config = array_replace_recursive($config, $extraConfig);
	$configPath = "$appPath/etc/temma-$configNumber.php";
	file_put_contents($configPath, "<?php\n\nreturn " . var_export($config, true) . ";\n");
	return (new \Temma\Web\Test($appPath, $configPath));
}
// executes a request and returns the template variables copied by the action (or the HTTP error)
function getSeen(string $url, array $prePlugins, string $httpMethod='GET', array $extraConfig=[]) : null|string|array {
	try {
		$data = getTest($prePlugins, $extraConfig)->execData($url, $httpMethod);
	} catch (\Temma\Exceptions\Http $e) {
		return ('http:' . $e->getCode());
	}
	if (!is_array($data) || !isset($data['seen']))
		return ($data);
	$data['seen']['url'] = cleanUrl($data['seen']['url']);
	return ($data['seen']);
}
// removes the trailing slash of a path (the test object gives the requested path with a trailing slash to the framework)
function cleanUrl(?string $url) : ?string {
	return (isset($url) ? ('/' . trim($url, '/')) : null);
}

/* ********** TESTS ********** */
$router = ['\Temma\Plugins\Router'];

print(TµAnsi::bold("Without the Router plugin\n"));
$seen = getSeen('/main/show/12/hello', []);
check("control: URL is the requested path", ($seen['url'] ?? null) === '/main/show/12/hello');
check("control: the parameters are given to the action", ($seen['parameters'] ?? null) === ['12', 'hello']);

print(TµAnsi::bold("Routes\n"));
$seen = getSeen('/api/list', $router);
check("static route: URL is the requested path", ($seen['url'] ?? null) === '/api/list');
check("static route: CONTROLLER is the one of the route", ($seen['controller'] ?? null) === '\Main');
check("static route: ACTION is the one of the route", ($seen['action'] ?? null) === 'index');
$seen = getSeen('/api/items/12/hello', $router);
check("route with parameters: URL is the requested path", ($seen['url'] ?? null) === '/api/items/12/hello');
check("route with parameters: CONTROLLER and ACTION are the ones of the route",
      ($seen['controller'] ?? null) === '\Main' && ($seen['action'] ?? null) === 'show');
check("route with parameters: the parameters are given to the action", ($seen['parameters'] ?? null) === ['12', 'hello']);
$seen = getSeen('/api/read/7', $router);
check("route restricted to GET: URL is the requested path", ($seen['url'] ?? null) === '/api/read/7');
check("route restricted to GET: the parameter is given to the action", ($seen['parameters'] ?? null) === ['7']);
$seen = getSeen('/api/write/7', $router, 'POST');
check("route restricted to POST: URL is the requested path", ($seen['url'] ?? null) === '/api/write/7');
check("route restricted to POST: the parameters are given to the action", ($seen['parameters'] ?? null) === ['7', 'written']);
$seen = getSeen('/api/catalog/book', $router);
check("route to a namespaced controller: URL is the requested path, without the name of the object",
      ($seen['url'] ?? null) === '/api/catalog/book');
check("route to a namespaced controller: CONTROLLER is the one of the route",
      ($seen['controller'] ?? null) === '\RouterTest\Catalog' && ($seen['action'] ?? null) === 'search');
check("route to a namespaced controller: the parameter is given to the action", ($seen['parameters'] ?? null) === ['book']);

print(TµAnsi::bold("Requests without route\n"));
$seen = getSeen('/main/show/12', $router);
check("no matching route: URL is the requested path", ($seen['url'] ?? null) === '/main/show/12');
check("no matching route: CONTROLLER and ACTION come from the URL",
      ($seen['controller'] ?? null) === 'main' && ($seen['action'] ?? null) === 'show');
$seen = getSeen('/api/write/7', $router);
check("route restricted to POST requested with GET: no route is used (404)", $seen === 'http:404');

print(TµAnsi::bold("With the Language plugin\n"));
$languageConfig = [
	'x-language' => [
		'default'   => 'en',
		'supported' => ['en', 'fr'],
	],
];
$seen = getSeen('/fr/api/items/12/hello', ['\Temma\Plugins\Language', '\Temma\Plugins\Router'], 'GET', $languageConfig);
check("language prefix: URL is the requested path without the prefix", ($seen['url'] ?? null) === '/api/items/12/hello');
check("language prefix: the route is used", ($seen['controller'] ?? null) === '\Main' && ($seen['action'] ?? null) === 'show' &&
                                            ($seen['parameters'] ?? null) === ['12', 'hello']);

print(TµAnsi::bold("Auth attribute\n"));
$authConfig = [
	'application' => [
		'enableSessions' => true,
		'dataSources'    => ['sess' => "file://$appPath/tmp/sessions"],
		'sessionSource'  => 'sess',
		'sessionName'    => 'RouterTestSession',
	],
	'x-security' => ['redirect' => '/login'],
];
$loader = getTest($router, $authConfig)->execLoader('/private/account');
check("protected route: the user is redirected", $loader->response->getRedirection() === '/login');
check("protected route: the requested path is stored in session", cleanUrl($loader->session['authRequestedUrl']) === '/private/account');

// summary
print("\n");
if ($failed) {
	print(TµAnsi::color('red', "$failed test(s) failed out of $count.") . "\n");
	exit(1);
}
print(TµAnsi::color('green', "All tests passed ($count).") . "\n");

