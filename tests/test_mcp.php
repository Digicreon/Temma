#!/usr/bin/php
<?php

/**
 * Validation script for the MCP server (\Temma\Controllers\Mcp controller and \Temma\Attributes\Mcp attribute).
 * Builds a dummy application, serves it with PHP's built-in web server, and sends HTTP requests to its MCP servers:
 * - HTTP layer: methods, CORS preflight, origins, content type, responses without body;
 * - JSON-RPC layer: invalid JSON, invalid messages, notifications, unknown methods;
 * - MCP protocol: HTTP headers which must match the message, protocol version, "server/discover";
 * - "tools/list": definition of the tools (names, titles, descriptions, schemas, annotations), order, tools hidden
 *   by the Auth attribute, cache scope, cache of the list;
 * - "tools/call": validation of the arguments, named parameters, result built from the output contract, errors
 *   (unknown or hidden tool, application exception, internal error, invalid result);
 * - configuration: several servers, namespaces, suffix of the controllers, Router and Language plugins;
 * - definition errors of the tools;
 * - direct access to the actions which are tools.
 * The configuration used by a request is chosen with the "X-Test-Config" HTTP header.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;
use \Temma\Auth\KeyAuthenticator as TµKeyAuthenticator;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
\Temma\Base\Log::disable();

const VERSION = '2026-07-28';
const META_VERSION = 'io.modelcontextprotocol/protocolVersion';

/* ********** DUMMY APPLICATION ********** */
$appPath = sys_get_temp_dir() . '/temma-mcp-test-' . getmypid();
foreach (['controllers/Mcp', 'controllers/Suffixed', 'controllers/Cached', 'etc', 'log', 'tmp', 'templates', 'var', 'www',
          'lib/Admin/Tools', 'lib/App/Tools', 'lib/Other'] as $dir)
	mkdir("$appPath/$dir", 0755, true);

$uses = <<<'EOT'
	use \Temma\Attributes\Mcp as TµMcp;
	use \Temma\Attributes\Auth as TµAuth;
	use \Temma\Attributes\Check\Payload as TµCheckPayload;
	use \Temma\Attributes\Check\Output as TµCheckOutput;
	EOT;
$files = [
	// entry point of the application
	'www/index.php' => 'require_once(' . var_export(realpath(__DIR__ . '/../lib/Temma/Base/Autoload.php'), true) . ");\n" .
	                   '\Temma\Base\Autoload::autoload(' . var_export(realpath(__DIR__ . '/../lib'), true) . ");\n" .
	                   '\Temma\Web\Bootloader::bootloader();',
	// configuration: the file of the configuration named by the "X-Test-Config" header
	'etc/temma.php' => <<<'EOT'
		$name = preg_replace('/[^a-z]/', '', ($_SERVER['HTTP_X_TEST_CONFIG'] ?? 'main'));
		return (require(__DIR__ . "/config-$name.php"));
		EOT,
	/* ***** tools of the "Mcp" namespace ***** */
	// parent class: its action is a tool of the child classes which are tool controllers
	'controllers/Mcp/BaseTools.php' => <<<EOT
		namespace Mcp;

		abstract class BaseTools extends \Temma\Web\Controller {
			/** Check that the server answers. */
			public function ping() {
				\$this['pong'] = true;
			}
		}
		EOT,
	'controllers/Mcp/Weather.php' => <<<EOT
		namespace Mcp;

		$uses

		/** Weather tools. */
		#[TµMcp(readOnly: true, openWorld: false)]
		class Weather extends BaseTools {
			/**
			 * Get the current weather for a city.
			 * @param	string	\$city	City name.
			 * @param	string	\$unit	Temperature unit.
			 */
			#[TµMcp(title: 'Current weather')]
			#[TµCheckPayload([
				'city'  => 'string; description: "City name or zip code"',
				'unit?' => 'enum; values: celsius, fahrenheit; default: celsius',
			])]
			#[TµCheckOutput([
				'temperature' => 'float',
				'conditions'  => 'string',
				'city'        => 'string',
				'unit'        => 'string',
			])]
			public function current(string \$city, string \$unit='celsius') {
				\$this['temperature'] = (\$unit == 'celsius') ? 22.5 : 72.5;
				\$this['conditions'] = 'Partly cloudy';
				\$this['city'] = \$city;
				\$this['unit'] = \$unit;
				\$this['internal'] = 'not sent';
			}
			/**
			 * Get the weather forecast
			 * for the next days.
			 *
			 * The forecast is limited to one week.
			 * @param	int	\$days	Number of days.
			 */
			#[TµMcp(readOnly: false, idempotent: true)]
			#[TµCheckPayload(['days' => 'int; min: 1; max: 7'], strict: true)]
			#[TµCheckOutput(['days' => 'int', 'phpType' => 'string'])]
			public function forecast(int \$days) {
				\$this['days'] = \$days;
				\$this['phpType'] = gettype(\$days);
			}
			/** PHPDoc comment which is not used. */
			#[TµMcp(description: 'List the weather tools.')]
			public function __invoke() {
				\$this['root'] = true;
			}
			public function _underscore() {
			}
			protected function hiddenProtected() {
			}
			private function hiddenPrivate() {
			}
			static public function hiddenStatic() {
			}
		}
		EOT,
	// controller whose tools need an authenticated user
	'controllers/Mcp/Secret.php' => <<<EOT
		namespace Mcp;

		$uses

		#[TµMcp]
		#[TµAuth]
		class Secret extends \Temma\Web\Controller {
			/** Read the secret. */
			#[TµCheckOutput(['secret' => 'string', 'userId' => 'int'])]
			public function read() {
				\$this['secret'] = 'forty-two';
				\$this['userId'] = \$this['currentUserId'];
			}
		}
		EOT,
	// controller which is not a tool controller: only some of its actions are tools
	'controllers/Mcp/Admin.php' => <<<EOT
		namespace Mcp;

		$uses

		class Admin extends \Temma\Web\Controller {
			/** Remove the old data. */
			#[TµMcp(destructive: true)]
			#[TµAuth('admin')]
			public function purge() {
			}
			/** Publish the pending articles. */
			#[TµMcp]
			#[TµAuth(['-rookie', 'writer'])]
			public function publish() {
			}
			/** Action which is not a tool. */
			public function dashboard() {
			}
		}
		EOT,
	// tools which fail
	'controllers/Mcp/Failing.php' => <<<EOT
		namespace Mcp;

		$uses

		#[TµMcp]
		class Failing extends \Temma\Web\Controller {
			/** Throws an application exception. */
			public function business() {
				throw new \Temma\Exceptions\Application("The city is unknown.", \Temma\Exceptions\Application::API);
			}
			/** Throws another exception. */
			public function crash() {
				throw new \RuntimeException("Internal detail which must not be sent.");
			}
			/** Returns data which don't respect the output contract. */
			#[TµCheckOutput(['count' => 'int'])]
			public function badOutput() {
				\$this['other'] = 3;
			}
			/** Ends with a flow exception. */
			#[TµCheckOutput(['done' => 'bool'])]
			public function halt() {
				\$this['done'] = true;
				throw new \Temma\Exceptions\FlowHalt();
			}
			/** Returns no data. */
			#[TµCheckOutput(['count?' => 'int'])]
			public function emptyOutput() {
			}
			#[TµCheckPayload(['count' => 'int', 'label?' => 'string'])]
			#[TµCheckOutput(['double' => 'int', 'label' => '?string', 'parameters' => 'int'])]
			public function noDescription(int \$count, ?string \$label=null) {
				\$this['double'] = \$count * 2;
				\$this['label'] = \$label;
				\$this['parameters'] = func_num_args();
			}
		}
		EOT,
	/* ***** tools of the global namespace ***** */
	// controller with a tool and a web page
	'controllers/Notes.php' => <<<EOT
		$uses

		class Notes extends \Temma\Web\Controller {
			/** Add a note. */
			#[TµMcp]
			#[TµCheckPayload(['text' => 'string'])]
			#[TµCheckOutput(['added' => 'string'])]
			public function add(string \$text) {
				\$this['added'] = \$text;
			}
			public function list() {
				\$this->_view('\Temma\Views\Json');
				\$this['json'] = ['notes' => ['first']];
			}
		}
		EOT,
	// tool controller
	'controllers/Vault.php' => <<<EOT
		$uses

		#[TµMcp]
		class Vault extends \Temma\Web\Controller {
			/** Open the vault. */
			public function open() {
				\$this->_view('\Temma\Views\Json');
				\$this['json'] = ['opened' => true];
			}
		}
		EOT,
	// MCP controller of the application, used when the controllers have a suffix
	'controllers/McpController.php' => 'class McpController extends \Temma\Controllers\Mcp {' . "\n}",
	/* ***** tools of other namespaces ***** */
	'lib/Admin/Tools/Users.php' => <<<EOT
		namespace Admin\Tools;

		$uses

		#[TµMcp]
		class Users extends \Temma\Web\Controller {
			/** Count the users. */
			#[TµCheckOutput(['count' => 'int'])]
			public function count() {
				\$this['count'] = 3;
			}
		}
		EOT,
	'lib/App/Tools/Calc.php' => "namespace App\\Tools;\n\n#[\\Temma\\Attributes\\Mcp]\nclass Calc extends \\Temma\\Web\\Controller {\n\t/** Add. */\n\tpublic function add() {\n\t}\n}",
	'lib/App/Home.php' => "namespace App;\n\n#[\\Temma\\Attributes\\Mcp]\nclass Home extends \\Temma\\Web\\Controller {\n\t/** Home. */\n\tpublic function show() {\n\t}\n}",
	'lib/Other/Thing.php' => "namespace Other;\n\n#[\\Temma\\Attributes\\Mcp]\nclass Thing extends \\Temma\\Web\\Controller {\n\t/** Thing. */\n\tpublic function get() {\n\t}\n}",
	// controllers with a suffix
	'controllers/Suffixed/UserController.php' => <<<EOT
		namespace Suffixed;

		$uses

		#[TµMcp]
		class UserController extends \Temma\Web\Controller {
			/** List the users. */
			#[TµCheckOutput(['users' => 'list'])]
			public function list() {
				\$this['users'] = ['alice'];
			}
		}
		EOT,
	// class without the suffix: ignored
	'controllers/Suffixed/Helper.php' => "namespace Suffixed;\n\n#[\\Temma\\Attributes\\Mcp]\nclass Helper extends \\Temma\\Web\\Controller {\n\t/** Help. */\n\tpublic function help() {\n\t}\n}",
	// cached tools
	'controllers/Cached/First.php' => "namespace Cached;\n\n#[\\Temma\\Attributes\\Mcp]\nclass First extends \\Temma\\Web\\Controller {\n\t/** First. */\n\tpublic function run() {\n\t}\n}",
];
// controllers whose definition is not valid: one namespace (and one server) for each of them
$badTools = [
	'titleonclass'       => "#[TµMcp(title: 'Title')]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\tpublic function run() {\n\t}\n}",
	'descriptiononclass' => "#[TµMcp(description: 'Description')]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\tpublic function run() {\n\t}\n}",
	'badtype'            => "class Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\t#[TµMcp('resource')]\n\tpublic function run() {\n\t}\n}",
	'payloadonclass'     => "#[TµMcp]\n#[TµCheckPayload(['a' => 'int'])]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\tpublic function run() {\n\t}\n}",
	'outputonclass'      => "#[TµMcp]\n#[TµCheckOutput(['a' => 'int'])]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\tpublic function run() {\n\t}\n}",
	'paramsattribute'    => "#[TµMcp]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\t#[\\Temma\\Attributes\\Check\\Params(['int'])]\n\tpublic function run() {\n\t}\n}",
	'getattribute'       => "#[TµMcp]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\t#[\\Temma\\Attributes\\Check\\Get(['a' => 'int'])]\n\tpublic function run() {\n\t}\n}",
	'proxy'              => "#[TµMcp]\nclass Tool extends \\Temma\\Web\\Controller {\n\tpublic function __proxy() {\n\t}\n\t/** Doc. */\n\tpublic function run() {\n\t}\n}",
	'scalarinput'        => "#[TµMcp]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\t#[TµCheckPayload('string')]\n\tpublic function run() {\n\t}\n}",
	'nullableinput'      => "#[TµMcp]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\t#[TµCheckPayload(['type' => '?assoc', 'keys' => ['a' => 'int']])]\n\tpublic function run(int \$a) {\n\t}\n}",
	'badcontract'        => "#[TµMcp]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\t#[TµCheckPayload(['a' => 'unknownTypeXyz'])]\n\tpublic function run(\$a) {\n\t}\n}",
	'twopayloads'        => "#[TµMcp]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\t#[TµCheckPayload(['a' => 'int'])]\n\t#[TµCheckPayload(['a' => 'string'])]\n\tpublic function run(\$a) {\n\t}\n}",
	'scalaroutput'       => "#[TµMcp]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\t#[TµCheckOutput('int')]\n\tpublic function run() {\n\t}\n}",
	'extrakey'           => "#[TµMcp]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\t#[TµCheckPayload(['a' => 'int', 'b' => 'int'])]\n\tpublic function run(int \$a) {\n\t}\n}",
	'missingkey'         => "#[TµMcp]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\t#[TµCheckPayload(['a' => 'int'])]\n\tpublic function run(int \$a, int \$b) {\n\t}\n}",
	'optionalkey'        => "#[TµMcp]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\t#[TµCheckPayload(['a?' => 'int'])]\n\tpublic function run(int \$a) {\n\t}\n}",
	'nopayload'          => "#[TµMcp]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\tpublic function run(int \$a) {\n\t}\n}",
	'badname'            => "#[TµMcp]\nclass Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\tpublic function run_it() {\n\t}\n}",
	'notanaction'        => "class Tool extends \\Temma\\Web\\Controller {\n\t/** Doc. */\n\t#[TµMcp]\n\tprotected function run() {\n\t}\n}",
];
$badServers = [];
foreach ($badTools as $case => $code) {
	$namespace = 'Bad\\' . ucfirst($case);
	mkdir("$appPath/controllers/Bad/" . ucfirst($case), 0755, true);
	$files['controllers/Bad/' . ucfirst($case) . '/Tool.php'] = "namespace $namespace;\n\n$uses\n\n$code";
	$badServers["/bad/$case"] = ['namespace' => $namespace];
}
foreach ($files as $path => $code)
	file_put_contents("$appPath/$path", "<?php\n\n" . preg_replace('/^\t\t/m', '', $code) . "\n");

// database: users and API keys
$dsn = "sqlite:$appPath/var/db.sq3";
$db = \Temma\Base\Datasource::factory($dsn);
$db->exec('CREATE TABLE User (id INTEGER PRIMARY KEY AUTOINCREMENT, date_creation TEXT, date_last_login TEXT, date_last_access TEXT,
                             email TEXT NOT NULL UNIQUE, name TEXT, roles TEXT, services TEXT)');
$db->exec('CREATE TABLE ApiKey (public_key TEXT PRIMARY KEY, private_key TEXT NOT NULL, name TEXT, user_id INTEGER NOT NULL)');
$keys = [];
foreach (['admin' => [12, 'admin'], 'basic' => [13, null], 'writer' => [14, 'writer'], 'rookie' => [15, 'writer,rookie']] as $name => [$userId, $roles]) {
	$keys[$name] = TµKeyAuthenticator::generateKeys();
	$db->exec("INSERT INTO User (id, email, name, roles) VALUES ($userId, '$name@example.com', '$name', " . $db->quoteNull($roles) . ')');
	$db->exec('INSERT INTO ApiKey (public_key, private_key, name, user_id) VALUES (' . $db->quote($keys[$name]['public']) . ', ' .
	          $db->quote(password_hash($keys[$name]['private'], PASSWORD_BCRYPT)) . ", 'Default', $userId)");
}
// database used as cache
$cacheDsn = "sqlite:$appPath/var/cache.sq3";
$cacheDb = \Temma\Base\Datasource::factory($cacheDsn);
$cacheDb->exec('CREATE TABLE TemmaData (key TEXT PRIMARY KEY, data TEXT, expiration BIGINT)');

// configurations
$mcpRoute = '\Temma\Controllers\Mcp';
$configs = [
	// several servers, with authentication
	'main' => [
		'application' => ['dataSources' => ['db' => $dsn]],
		'routes'      => ['mcp' => $mcpRoute, 'pub' => $mcpRoute],
		'plugins'     => ['_pre' => ['\Temma\Plugins\Router']],
		'x-router'    => [
			'*:/api/admin/mcp'     => "$mcpRoute::__invoke",
			'*:/bad/[case:string]' => "$mcpRoute::__invoke",
		],
		'x-mcp'       => array_merge([
			'version'        => '1.4.0',
			'ttl'            => 120,
			'allowedOrigins' => ['https://inspector.example.com'],
			'/mcp'           => [
				'namespace'    => 'Mcp',
				'name'         => 'Example API',
				'instructions' => 'All dates are expressed in the Europe/Paris timezone.',
			],
			'/api/admin/mcp/' => [
				'namespace'      => '\Admin\Tools',
				'allowedOrigins' => [],
				'ttl'            => 60,
			],
		], $badServers),
	],
	// server without database
	'nodb' => [
		'routes' => ['mcp' => $mcpRoute],
		'x-mcp'  => ['namespace' => 'Mcp', 'ttl' => 0],
	],
	// suffix of the controllers
	'suffix' => [
		'application' => ['controllersSuffix' => 'Controller'],
		'x-mcp'       => ['namespace' => 'Suffixed'],
	],
	// default namespace
	'namespace' => [
		'application' => ['defaultNamespace' => 'App'],
		'routes'      => ['mcp' => $mcpRoute, 'abs' => $mcpRoute, 'def' => $mcpRoute],
		'x-mcp'       => [
			'/mcp' => ['namespace' => 'Tools'],
			'/abs' => ['namespace' => '\Other'],
		],
	],
	// Language plugin
	'language' => [
		'routes'     => ['mcp' => $mcpRoute],
		'plugins'    => ['_pre' => ['\Temma\Plugins\Language']],
		'x-language' => ['default' => 'en', 'supported' => ['en', 'fr']],
		'x-mcp'      => ['/mcp' => ['namespace' => 'Mcp', 'name' => 'Localized']],
	],
	// cache of the list of tools
	'cache' => [
		'application' => ['dataSources' => ['cache' => $cacheDsn]],
		'routes'      => ['mcp' => $mcpRoute],
		'x-mcp'       => ['namespace' => 'Cached', 'ttl' => 300],
	],
	// cache in a data source which is not the default one
	'cachesource' => [
		'application' => ['dataSources' => ['store' => $cacheDsn]],
		'routes'      => ['other' => $mcpRoute],
		'x-mcp'       => ['namespace' => 'Cached', 'cacheSource' => 'store'],
	],
];
foreach ($configs as $name => $config) {
	$config['application']['enableSessions'] = false;
	$config['loglevels'] = 'NOTE';
	file_put_contents("$appPath/etc/config-$name.php", "<?php\n\nreturn " . var_export($config, true) . ";\n");
}

// web server
$port = rand(20000, 60000);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$appPath/www", "$appPath/www/index.php"],
                    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(function() use ($server, $appPath) {
	proc_terminate($server);
	exec('rm -rf ' . escapeshellarg($appPath));
});
// wait for the server
foreach (range(1, 50) as $i) {
	usleep(100000);
	if (($socket = @fsockopen('127.0.0.1', $port))) {
		fclose($socket);
		break;
	}
}
define('BASE_URL', "http://127.0.0.1:$port");

/* ********** TEST MICRO-FRAMEWORK ********** */
$count = 0;
$failed = 0;
function check(string $label, bool $ok) : void {
	global $count, $failed;
	$count++;
	if (!$ok)
		$failed++;
	print(TµAnsi::faint(sprintf('%03d', $count)) . ' ' .
	      TµAnsi::color(($ok ? 'green' : 'red'), ($ok ? 'OK' : 'KO')) . ' ' .
	      "$label\n");
}
// sends an HTTP request, and returns an associative array with the 'status' key (HTTP status), the 'headers' key
// (response headers, with lower-case names), the 'body' key and the 'json' key (decoded body, as associative arrays)
function http(string $method, string $path, ?string $body=null, array $headers=[]) : array {
	$lines = [];
	foreach ($headers as $name => $value)
		$lines[] = "$name: $value";
	$context = stream_context_create(['http' => [
		'method'        => $method,
		'header'        => implode("\r\n", $lines),
		'content'       => $body ?? '',
		'ignore_errors' => true,
		'timeout'       => 20,
	]]);
	$content = (string)@file_get_contents(BASE_URL . $path, false, $context);
	$response = ['status' => 0, 'headers' => [], 'body' => $content, 'json' => json_decode($content, true)];
	foreach (($http_response_header ?? []) as $line) {
		if (preg_match('/^HTTP\/\S+ (\d+)/', $line, $matches))
			$response['status'] = (int)$matches[1];
		else if (($pos = strpos($line, ':')) !== false)
			$response['headers'][strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
	}
	return ($response);
}
// sends a JSON-RPC request to an MCP server, with the HTTP headers and the metadata required by the protocol
// options:
// - config:  name of the configuration ('main' by default)
// - user:    name of the user whose bearer token is sent
// - id:      identifier of the request (1 by default)
// - meta:    protocol version of the request metadata (false to send none)
// - headers: HTTP headers which are added to the default ones, or replace them (null to remove a header)
function rpc(string $path, string $method, array $params=[], array $options=[]) : array {
	global $keys;
	$meta = $options['meta'] ?? VERSION;
	if ($meta !== false)
		$params['_meta'] = [META_VERSION => $meta];
	if (($params['arguments'] ?? null) === [])
		$params['arguments'] = new \stdClass();
	$headers = [
		'Content-Type'         => 'application/json',
		'X-Test-Config'        => $options['config'] ?? 'main',
		'MCP-Protocol-Version' => VERSION,
		'Mcp-Method'           => $method,
	];
	if (isset($params['name']) && is_string($params['name']))
		$headers['Mcp-Name'] = $params['name'];
	if (isset($options['user']))
		$headers['Authorization'] = 'Bearer ' . $keys[$options['user']]['token'];
	$headers = array_filter(array_merge($headers, ($options['headers'] ?? [])), fn($value) => $value !== null);
	$message = [
		'jsonrpc' => '2.0',
		'id'      => $options['id'] ?? 1,
		'method'  => $method,
		'params'  => $params ?: new \stdClass(),
	];
	return (http('POST', $path, json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $headers));
}
// calls a tool, and returns the response
function call(string $path, string $name, array $arguments=[], array $options=[]) : array {
	return (rpc($path, 'tools/call', ['name' => $name, 'arguments' => $arguments], $options));
}
// returns the tools listed by a server, indexed by their name (null if the request failed)
function tools(string $path, array $options=[]) : ?array {
	$response = rpc($path, 'tools/list', [], $options);
	if (!isset($response['json']['result']['tools']))
		return (null);
	return (array_column($response['json']['result']['tools'], null, 'name'));
}
// returns the JSON-RPC error code of a response (null if it is not an error)
function errorCode(array $response) : ?int {
	return ($response['json']['error']['code'] ?? null);
}
// returns the content of the log file, then empties it
function readLog() : string {
	global $appPath;
	$log = (string)@file_get_contents("$appPath/log/temma.log");
	@file_put_contents("$appPath/log/temma.log", '');
	return ($log);
}

/* ********** TESTS ********** */
$json = ['Content-Type' => 'application/json'];
$discoverHeaders = $json + ['MCP-Protocol-Version' => VERSION, 'Mcp-Method' => 'server/discover'];
$discover = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'server/discover', 'params' => ['_meta' => [META_VERSION => VERSION]]]);

print(TµAnsi::bold("HTTP methods\n"));
foreach (['GET', 'PUT', 'DELETE', 'HEAD'] as $method) {
	$response = http($method, '/mcp');
	check("$method request: 405, with an 'Allow: POST' header and no body",
	      $response['status'] == 405 && ($response['headers']['allow'] ?? null) === 'POST' && $response['body'] === '');
}
$response = http('OPTIONS', '/mcp');
check("OPTIONS request without origin: 405", $response['status'] == 405 && ($response['headers']['allow'] ?? null) === 'POST');
$response = http('POST', '/mcp', $discover, $discoverHeaders);
check("POST request: 200, JSON content", $response['status'] == 200 && str_starts_with(($response['headers']['content-type'] ?? ''), 'application/json'));
check("POST request: no CORS header without origin", !isset($response['headers']['access-control-allow-origin']));

print(TµAnsi::bold("Origin and CORS\n"));
$origin = ['Origin' => 'https://inspector.example.com'];
$response = http('OPTIONS', '/mcp', null, $origin);
check("preflight request with an allowed origin: 204, no body", $response['status'] == 204 && $response['body'] === '');
check("preflight request: the origin is allowed", ($response['headers']['access-control-allow-origin'] ?? null) === 'https://inspector.example.com' &&
                                                 str_contains(($response['headers']['vary'] ?? ''), 'Origin'));
check("preflight request: the POST method and the MCP headers are allowed",
      ($response['headers']['access-control-allow-methods'] ?? null) === 'POST' &&
      ($response['headers']['access-control-allow-headers'] ?? null) === 'Authorization, Content-Type, MCP-Protocol-Version, Mcp-Method, Mcp-Name' &&
      ctype_digit($response['headers']['access-control-max-age'] ?? ''));
$response = http('OPTIONS', '/mcp', null, ['Origin' => 'https://evil.example.com']);
check("preflight request with another origin: 405, origin not allowed",
      $response['status'] == 405 && !isset($response['headers']['access-control-allow-origin']));
$response = http('POST', '/mcp', $discover, $discoverHeaders + $origin);
check("POST request with an allowed origin: 200, with the CORS headers",
      $response['status'] == 200 && ($response['headers']['access-control-allow-origin'] ?? null) === 'https://inspector.example.com' &&
      str_contains(($response['headers']['vary'] ?? ''), 'Origin') && isset($response['json']['result']));
$response = http('POST', '/mcp', $discover, $discoverHeaders + ['Origin' => 'https://evil.example.com']);
check("POST request with another origin: 403, JSON-RPC error without identifier",
      $response['status'] == 403 && isset($response['json']['error']['code']) && !array_key_exists('id', $response['json']) &&
      !isset($response['headers']['access-control-allow-origin']));
check("the response never allows every origin", ($response['headers']['access-control-allow-origin'] ?? null) !== '*');
$response = http('POST', '/api/admin/mcp', $discover, $discoverHeaders + $origin);
check("server with an empty list of origins (which replaces the general one): 403", $response['status'] == 403);
$response = http('POST', '/pub', $discover, $discoverHeaders + $origin);
check("server without specific configuration: the general list of origins is used", $response['status'] == 200);
$sameOrigin = BASE_URL;
$response = http('POST', '/api/admin/mcp', $discover, $discoverHeaders + ['Origin' => $sameOrigin]);
check("origin of the site itself, which is not listed: 200, with the CORS headers",
      $response['status'] == 200 && isset($response['json']['result']) && ($response['headers']['access-control-allow-origin'] ?? null) === $sameOrigin);
check("origin of the site itself: the preflight request is accepted",
      http('OPTIONS', '/api/admin/mcp', null, ['Origin' => $sameOrigin])['status'] == 204);
check("origin of the site itself, in upper case: 200",
      http('POST', '/api/admin/mcp', $discover, $discoverHeaders + ['Origin' => strtoupper($sameOrigin)])['status'] == 200);
$otherOrigins = [
	'other protocol'    => str_replace('http://', 'https://', $sameOrigin),
	'other port'        => 'http://127.0.0.1:' . ($port + 1),
	'without the port'  => 'http://127.0.0.1',
	'other host name'   => "http://localhost:$port",
	'with a path'       => "$sameOrigin/",
	'longer host name'  => str_replace('127.0.0.1', '127.0.0.1.example.com', $sameOrigin),
];
foreach ($otherOrigins as $label => $otherOrigin) {
	$response = http('POST', '/api/admin/mcp', $discover, $discoverHeaders + ['Origin' => $otherOrigin]);
	check("origin of the site, $label: 403", $response['status'] == 403 && errorCode($response) === -32000);
}
$response = http('POST', '/api/admin/mcp', $discover, $discoverHeaders + ['Host' => "evil.example.com:$port", 'Origin' => "http://evil.example.com:$port"]);
check("origin equal to a host which is not the one of the web server (DNS rebinding): 403", $response['status'] == 403 && errorCode($response) === -32000);
$response = http('POST', '/api/admin/mcp', $discover, $discoverHeaders + ['Host' => "evil.example.com:$port"]);
check("host which is not the one of the web server, without origin: 200", $response['status'] == 200);

print(TµAnsi::bold("JSON-RPC messages\n"));
$response = http('POST', '/mcp', '{"jsonrpc": "2.0", ', $json);
check("invalid JSON: 400, error -32700 without identifier",
      $response['status'] == 400 && errorCode($response) === -32700 && !array_key_exists('id', $response['json']) &&
      ($response['json']['jsonrpc'] ?? null) === '2.0');
check("empty body: 400, error -32700", errorCode(http('POST', '/mcp', '', $json)) === -32700);
$invalid = [
	'batch'                     => '[' . $discover . ']',
	'scalar'                    => '12',
	'null'                      => 'null',
	'missing protocol version'  => '{"id": 1, "method": "server/discover"}',
	'wrong protocol version'    => '{"jsonrpc": "1.0", "id": 1, "method": "server/discover"}',
	'missing method'            => '{"jsonrpc": "2.0", "id": 1}',
	'method which is not a string' => '{"jsonrpc": "2.0", "id": 1, "method": 12}',
	'response of a client'      => '{"jsonrpc": "2.0", "id": 1, "result": {}}',
	'null identifier'           => '{"jsonrpc": "2.0", "id": null, "method": "server/discover"}',
	'identifier which is an object' => '{"jsonrpc": "2.0", "id": {"a": 1}, "method": "server/discover"}',
	'identifier which is a float' => '{"jsonrpc": "2.0", "id": 1.5, "method": "server/discover"}',
];
foreach ($invalid as $label => $body) {
	$response = http('POST', '/mcp', $body, $discoverHeaders);
	check("invalid message ($label): 400, error -32600", $response['status'] == 400 && errorCode($response) === -32600);
}
$response = http('POST', '/mcp', '{"jsonrpc": "2.0", "method": "notifications/cancelled", "params": {"requestId": 1}}', $json);
check("notification: 202, no body", $response['status'] == 202 && $response['body'] === '');
$response = rpc('/mcp', 'server/discover', [], ['id' => 'request-7']);
check("the identifier of the request is sent back (string)", ($response['json']['id'] ?? null) === 'request-7');
$response = rpc('/mcp', 'server/discover', [], ['id' => 42]);
check("the identifier of the request is sent back (integer)", ($response['json']['id'] ?? null) === 42 && ($response['json']['jsonrpc'] ?? null) === '2.0');
foreach (['initialize', 'resources/list', 'prompts/list', 'ping', 'tools/unknown'] as $method) {
	$response = rpc('/mcp', $method);
	check("unknown method '$method': 404, error -32601, with the identifier",
	      $response['status'] == 404 && errorCode($response) === -32601 && ($response['json']['id'] ?? null) === 1);
}

print(TµAnsi::bold("HTTP headers and protocol version\n"));
$response = rpc('/mcp', 'server/discover', [], ['headers' => ['MCP-Protocol-Version' => null]]);
check("missing 'MCP-Protocol-Version' header: 400, error -32020", $response['status'] == 400 && errorCode($response) === -32020);
check("the error message gives the supported version", str_contains(($response['json']['error']['message'] ?? ''), VERSION));
$response = http('POST', '/mcp', '{"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {"protocolVersion": "2025-06-18"}}', $json);
check("'initialize' request of a legacy client: 400, error -32020 which gives the supported version",
      $response['status'] == 400 && errorCode($response) === -32020 && str_contains(($response['json']['error']['message'] ?? ''), VERSION));
$response = rpc('/mcp', 'server/discover', [], ['meta' => false]);
check("missing protocol version in the request metadata: 400, error -32020", $response['status'] == 400 && errorCode($response) === -32020);
$response = rpc('/mcp', 'server/discover', [], ['meta' => '2025-06-18']);
check("protocol versions of the header and of the metadata which differ: 400, error -32020", $response['status'] == 400 && errorCode($response) === -32020);
$response = http('POST', '/mcp', '{"jsonrpc": "2.0", "id": 1, "method": "server/discover", "params": [1, 2]}', $discoverHeaders);
check("parameters which are not an object: 400, error -32020 (no metadata)", $response['status'] == 400 && errorCode($response) === -32020);
$response = rpc('/mcp', 'server/discover', [], ['meta' => '2025-06-18', 'headers' => ['MCP-Protocol-Version' => '2025-06-18']]);
check("unsupported protocol version: 400, error -32022", $response['status'] == 400 && errorCode($response) === -32022);
check("the error gives the supported and requested versions",
      ($response['json']['error']['data'] ?? null) === ['supported' => [VERSION], 'requested' => '2025-06-18']);
$response = rpc('/mcp', 'server/discover', [], ['headers' => ['Mcp-Method' => null]]);
check("missing 'Mcp-Method' header: 400, error -32020", $response['status'] == 400 && errorCode($response) === -32020);
$response = rpc('/mcp', 'server/discover', [], ['headers' => ['Mcp-Method' => 'tools/list']]);
check("'Mcp-Method' header which differs from the method: 400, error -32020", $response['status'] == 400 && errorCode($response) === -32020);
$response = call('/mcp', 'weather.ping', [], ['headers' => ['Mcp-Name' => null]]);
check("tool call without 'Mcp-Name' header: 400, error -32020", $response['status'] == 400 && errorCode($response) === -32020);
$response = call('/mcp', 'weather.ping', [], ['headers' => ['Mcp-Name' => 'weather.current']]);
check("'Mcp-Name' header which differs from the tool name: 400, error -32020", $response['status'] == 400 && errorCode($response) === -32020);
$response = call('/mcp', 'weather.ping', [], ['headers' => ['Mcp-Name' => '=?base64?' . base64_encode('weather.ping') . '?=']]);
check("'Mcp-Name' header encoded in base64: accepted", $response['status'] == 200 && isset($response['json']['result']));
$response = call('/mcp', 'weather.ping', [], ['headers' => ['Mcp-Name' => '=?base64?' . base64_encode('weather.current') . '?=']]);
check("'Mcp-Name' header encoded in base64 which differs from the tool name: 400, error -32020", errorCode($response) === -32020);
$response = rpc('/mcp', 'tools/call', ['arguments' => []], ['headers' => ['Mcp-Name' => 'weather.ping']]);
check("tool call without tool name: 400, error -32020", $response['status'] == 400 && errorCode($response) === -32020);
$response = rpc('/mcp', 'tools/list', [], ['headers' => ['Mcp-Session-Id' => 'abc', 'Last-Event-ID' => '12', 'Mcp-Param-City' => 'Paris']]);
check("session, event and parameter headers are ignored", $response['status'] == 200 && isset($response['json']['result']['tools']));

print(TµAnsi::bold("server/discover\n"));
$response = rpc('/mcp', 'server/discover');
$result = $response['json']['result'] ?? [];
check("the result is complete, with the supported version", ($result['resultType'] ?? null) === 'complete' && ($result['supportedVersions'] ?? null) === [VERSION]);
check("the server only has tools, without list change notification", str_contains($response['body'], '"capabilities":{"tools":{}}'));
check("name and version of the server", ($result['_meta']['io.modelcontextprotocol/serverInfo'] ?? null) === ['name' => 'Example API', 'version' => '1.4.0']);
check("instructions of the server", ($result['instructions'] ?? null) === 'All dates are expressed in the Europe/Paris timezone.');
check("lifetime in milliseconds (general configuration), public cache scope", ($result['ttlMs'] ?? null) === 120000 && ($result['cacheScope'] ?? null) === 'public');
$response = rpc('/mcp', 'server/discover', [], ['user' => 'admin']);
check("authenticated request: the cache scope is still public", ($response['json']['result']['cacheScope'] ?? null) === 'public');
$response = rpc('/api/admin/mcp', 'server/discover');
$result = $response['json']['result'] ?? [];
$info = $result['_meta']['io.modelcontextprotocol/serverInfo'] ?? [];
check("other server: default name (host and URL), general version", ($info['name'] ?? null) === '127.0.0.1/api/admin/mcp' && ($info['version'] ?? null) === '1.4.0');
check("other server: its own lifetime, no instructions", ($result['ttlMs'] ?? null) === 60000 && !array_key_exists('instructions', $result));
$response = rpc('/mcp', 'server/discover', [], ['config' => 'nodb']);
$result = $response['json']['result'] ?? [];
check("server without configured version: version of Temma",
      ($result['_meta']['io.modelcontextprotocol/serverInfo']['version'] ?? null) === \Temma\Web\Framework::TEMMA_VERSION);
check("lifetime set to zero", ($result['ttlMs'] ?? null) === 0);
$response = rpc('/mcp', 'server/discover', [], ['config' => 'cache']);
check("default lifetime: 300 seconds", ($response['json']['result']['ttlMs'] ?? null) === 300000);

print(TµAnsi::bold("tools/list: definition of the tools\n"));
readLog();
$response = rpc('/mcp', 'tools/list');
$result = $response['json']['result'] ?? [];
$tools = array_column(($result['tools'] ?? []), null, 'name');
$log = readLog();
check("the result is complete, with the lifetime of the list", ($result['resultType'] ?? null) === 'complete' && ($result['ttlMs'] ?? null) === 120000);
check("no pagination", !array_key_exists('nextCursor', $result));
$expected = ['failing.badOutput', 'failing.business', 'failing.crash', 'failing.emptyOutput', 'failing.halt', 'failing.noDescription',
             'weather', 'weather.current', 'weather.forecast', 'weather.ping'];
check("anonymous request: the tools which need no authorization are listed, sorted by name", array_keys($tools) === $expected);
check("methods which are not actions are not tools (protected, private, static, underscore)",
      !array_filter(array_keys($tools), fn($name) => str_contains($name, 'hidden') || str_contains($name, 'underscore')));
check("actions without Mcp attribute, in a controller which is not a tool controller, are not tools", !isset($tools['admin.dashboard']));
check("abstract class: no tool", !array_filter(array_keys($tools), fn($name) => str_starts_with($name, 'baseTools')));
check("action inherited from a parent class: tool of the child controller", isset($tools['weather.ping']));
check("root action: the tool has the name of the controller", isset($tools['weather']));
$tool = $tools['weather.current'] ?? [];
check("title given by the attribute", ($tool['title'] ?? null) === 'Current weather');
check("description: summary of the PHPDoc comment, without the tags", ($tool['description'] ?? null) === 'Get the current weather for a city.');
check("input schema generated from the Check\\Payload attribute", ($tool['inputSchema'] ?? null) === [
	'type'                 => 'object',
	'properties'           => [
		'city' => ['description' => 'City name or zip code', 'type' => 'string'],
		'unit' => ['type' => 'string', 'enum' => ['celsius', 'fahrenheit'], 'default' => 'celsius'],
	],
	'required'             => ['city'],
	'additionalProperties' => false,
]);
check("output schema generated from the Check\\Output attribute",
      ($tool['outputSchema']['type'] ?? null) === 'object' && array_keys($tool['outputSchema']['properties'] ?? []) === ['temperature', 'conditions', 'city', 'unit'] &&
      ($tool['outputSchema']['properties']['temperature'] ?? null) === ['type' => 'number'] &&
      ($tool['outputSchema']['required'] ?? null) === ['temperature', 'conditions', 'city', 'unit']);
check("annotations of the controller", ($tool['annotations'] ?? null) === ['readOnlyHint' => true, 'openWorldHint' => false]);
check("the keys of a tool are in the order of the protocol",
      array_keys($tool) === ['name', 'title', 'description', 'inputSchema', 'outputSchema', 'annotations']);
$tool = $tools['weather.forecast'] ?? [];
check("description on several lines and paragraphs", ($tool['description'] ?? null) === "Get the weather forecast for the next days.\n\nThe forecast is limited to one week.");
check("annotations of the action, which override the ones of the controller",
      ($tool['annotations'] ?? null) === ['readOnlyHint' => false, 'openWorldHint' => false, 'idempotentHint' => true]);
check("no title when the attribute gives none", !array_key_exists('title', $tool));
$tool = $tools['weather'] ?? [];
check("description given by the attribute, preferred to the PHPDoc comment", ($tool['description'] ?? null) === 'List the weather tools.');
check("tool without Check\\Payload attribute: schema of an object without property",
      ($tool['inputSchema'] ?? null) === ['type' => 'object', 'additionalProperties' => false]);
check("tool without Check\\Output attribute: no output schema", !array_key_exists('outputSchema', $tool));
$tool = $tools['failing.noDescription'] ?? [];
check("tool without description: no 'description' key, and a warning in the log",
      $tool && !array_key_exists('description', $tool) && str_contains($log, "Mcp\\Failing::noDescription()': no description"));
check("tool without annotation: no 'annotations' key", $tool && !array_key_exists('annotations', $tool));
check("nullable property of an output schema", ($tool['outputSchema']['properties']['label']['type'] ?? null) === ['string', 'null']);
check("an empty JSON object is not sent as a list", !str_contains($response['body'], '"properties":[]') && !str_contains($response['body'], '"inputSchema":[]'));
$response = rpc('/mcp', 'tools/list', ['cursor' => 'abc']);
check("a cursor is accepted and ignored", count($response['json']['result']['tools'] ?? []) == count($expected));

print(TµAnsi::bold("tools/list: access to the tools\n"));
check("anonymous request: public cache scope", ($result['cacheScope'] ?? null) === 'public');
$response = rpc('/mcp', 'tools/list', [], ['user' => 'basic']);
$names = array_column(($response['json']['result']['tools'] ?? []), 'name');
check("authenticated request: private cache scope", ($response['json']['result']['cacheScope'] ?? null) === 'private');
check("authenticated user: the tools of a controller which needs an authentication are listed", in_array('secret.read', $names));
check("user without role: the tools which need a role are not listed", !in_array('admin.purge', $names) && !in_array('admin.publish', $names));
$names = array_keys(tools('/mcp', ['user' => 'admin']) ?? []);
check("administrator: the tool which needs the 'admin' role is listed", in_array('admin.purge', $names) && !in_array('admin.publish', $names));
$names = array_keys(tools('/mcp', ['user' => 'writer']) ?? []);
check("writer: the tool which needs the 'writer' role is listed", in_array('admin.publish', $names) && !in_array('admin.purge', $names));
$names = array_keys(tools('/mcp', ['user' => 'rookie']) ?? []);
check("writer with a forbidden role: the tool is not listed", !in_array('admin.publish', $names) && in_array('secret.read', $names));
$response = rpc('/mcp', 'tools/list', [], ['headers' => ['Authorization' => 'Bearer ' . TµKeyAuthenticator::keysToToken($keys['admin']['public'], 'wrong')]]);
$names = array_column(($response['json']['result']['tools'] ?? []), 'name');
check("invalid keys: the request is anonymous", $response['status'] == 200 && $names === $expected && ($response['json']['result']['cacheScope'] ?? null) === 'public');
$response = rpc('/mcp', 'tools/list', [], ['headers' => ['Authorization' => 'Basic ' . base64_encode($keys['admin']['public'] . ':' . $keys['admin']['private'])]]);
check("HTTP Basic authentication", in_array('admin.purge', array_column(($response['json']['result']['tools'] ?? []), 'name')));
$purge = tools('/mcp', ['user' => 'admin'])['admin.purge'] ?? [];
check("tool declared by its action only: description and annotations", ($purge['description'] ?? null) === 'Remove the old data.' &&
                                                                       ($purge['annotations'] ?? null) === ['destructiveHint' => true]);

print(TµAnsi::bold("tools/call: arguments and result\n"));
$response = call('/mcp', 'weather.current', ['city' => 'Paris']);
$result = $response['json']['result'] ?? [];
check("tool call: 200, complete result, no error", $response['status'] == 200 && ($result['resultType'] ?? null) === 'complete' && ($result['isError'] ?? null) === false);
check("structured content: the template variables listed by the output contract",
      ($result['structuredContent'] ?? null) === ['temperature' => 22.5, 'conditions' => 'Partly cloudy', 'city' => 'Paris', 'unit' => 'celsius']);
check("text content: the JSON encoding of the structured content",
      count($result['content'] ?? []) == 1 && ($result['content'][0]['type'] ?? null) === 'text' &&
      json_decode(($result['content'][0]['text'] ?? ''), true) === ($result['structuredContent'] ?? null));
check("the keys of the result are in the order of the protocol", array_keys($result) === ['resultType', 'content', 'structuredContent', 'isError']);
check("optional argument which is not given: the default value of the parameter is used", ($result['structuredContent']['unit'] ?? null) === 'celsius');
$response = call('/mcp', 'weather.current', ['unit' => 'fahrenheit', 'city' => 'Montréal']);
check("arguments given as named parameters, whatever their order",
      ($response['json']['result']['structuredContent'] ?? null) === ['temperature' => 72.5, 'conditions' => 'Partly cloudy', 'city' => 'Montréal', 'unit' => 'fahrenheit']);
check("non-ASCII characters are not escaped in the text content", str_contains(($response['json']['result']['content'][0]['text'] ?? ''), 'Montréal'));
$response = call('/mcp', 'weather.current', ['city' => 'Paris', 'country' => 'France']);
check("unknown argument, contract which is not strict: the argument is discarded",
      ($response['json']['result']['isError'] ?? null) === false && ($response['json']['result']['structuredContent']['city'] ?? null) === 'Paris');
$response = call('/mcp', 'weather.current', ['unit' => 'celsius']);
$result = $response['json']['result'] ?? [];
check("missing mandatory argument: 200, result with an error", $response['status'] == 200 && ($result['isError'] ?? null) === true && !isset($response['json']['error']));
check("the error message tells which argument is missing", str_contains(($result['content'][0]['text'] ?? ''), "'city'") && !array_key_exists('structuredContent', $result));
$response = call('/mcp', 'weather.current', ['city' => 'Paris', 'unit' => 'kelvin']);
check("argument with a value which is not allowed, contract with a default value: the default value of the contract is used",
      ($response['json']['result']['isError'] ?? null) === false && ($response['json']['result']['structuredContent']['unit'] ?? null) === 'celsius');
$response = call('/mcp', 'weather.forecast', ['days' => 3]);
check("typed argument", ($response['json']['result']['structuredContent'] ?? null) === ['days' => 3, 'phpType' => 'integer']);
$response = call('/mcp', 'weather.forecast', ['days' => 3, 'city' => 'Paris']);
check("unknown argument, strict contract: result with an error", ($response['json']['result']['isError'] ?? null) === true);
$response = call('/mcp', 'weather.forecast', ['days' => 12]);
check("argument out of range: result with an error", ($response['json']['result']['isError'] ?? null) === true);
$response = call('/mcp', 'failing.noDescription', ['count' => '21']);
check("contract which is not strict: the argument is converted to the type of the contract", ($response['json']['result']['structuredContent']['double'] ?? null) === 42);
check("optional argument which is not given: it is not given to the action", ($response['json']['result']['structuredContent']['parameters'] ?? null) === 1);
$response = call('/mcp', 'failing.noDescription', ['count' => 2, 'label' => 'two']);
check("optional argument which is given", ($response['json']['result']['structuredContent'] ?? null) === ['double' => 4, 'label' => 'two', 'parameters' => 2]);
$response = call('/mcp', 'weather.ping', ['anything' => 1]);
$result = $response['json']['result'] ?? [];
check("tool without contracts: the arguments are ignored, and the content is empty",
      ($result['isError'] ?? null) === false && ($result['content'] ?? null) === [] && !array_key_exists('structuredContent', $result));
$response = call('/mcp', 'weather');
check("root action called with the name of the controller", ($response['json']['result']['isError'] ?? null) === false);
$response = rpc('/mcp', 'tools/call', ['name' => 'weather.ping']);
check("call without arguments: accepted", ($response['json']['result']['isError'] ?? null) === false);
foreach (['list' => '[1, 2]', 'string' => '"abc"', 'null' => 'null'] as $label => $value) {
	$body = '{"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {"name": "weather.ping", "arguments": ' . $value . ', "_meta": {"' . META_VERSION . '": "' . VERSION . '"}}}';
	$response = http('POST', '/mcp', $body, $json + ['MCP-Protocol-Version' => VERSION, 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'weather.ping']);
	if ($label == 'null')
		check("arguments set to null: accepted as no argument", ($response['json']['result']['isError'] ?? null) === false);
	else
		check("arguments which are a $label: 200, error -32602", $response['status'] == 200 && errorCode($response) === -32602);
}
$response = call('/mcp', 'failing.emptyOutput');
check("result without data: empty JSON object", str_contains($response['body'], '"structuredContent":{}') && ($response['json']['result']['content'][0]['text'] ?? null) === '{}');
$response = call('/mcp', 'failing.halt');
check("action which ends with a flow exception: the result is built as usual",
      ($response['json']['result']['isError'] ?? null) === false && ($response['json']['result']['structuredContent'] ?? null) === ['done' => true]);
$response = call('/mcp', 'secret.read', [], ['user' => 'basic']);
check("authenticated call: the tool knows the user", ($response['json']['result']['structuredContent'] ?? null) === ['secret' => 'forty-two', 'userId' => 13]);
check("the date of the last access of the user is updated", is_string($db->queryOne('SELECT date_last_access FROM User WHERE id = 13')['date_last_access'] ?? null));

print(TµAnsi::bold("tools/call: unknown and hidden tools\n"));
$unknown = ['weather.unknown', 'unknown.current', 'weather.Current', 'Weather.current', 'weather.hiddenProtected', 'weather.hiddenPrivate', 'weather.hiddenStatic',
            'weather._underscore', 'weather.__invoke', 'weather.__construct', 'weather.current.more', 'baseTools.ping', 'admin.dashboard', '..', '../etc', 'weather/current',
            'Mcp\\Weather.current', '', 'weather.', 'weather._view', 'weather._subProcess'];
foreach ($unknown as $name) {
	$response = call('/mcp', $name);
	check('unknown tool ' . json_encode($name) . ': 200, error -32602', $response['status'] == 200 && errorCode($response) === -32602 &&
	      str_starts_with(($response['json']['error']['message'] ?? ''), 'Unknown tool: '));
}
$response = call('/mcp', 'secret.read');
check("tool which needs an authentication, anonymous call: same error as an unknown tool",
      $response['status'] == 200 && errorCode($response) === -32602 && ($response['json']['error']['message'] ?? null) === 'Unknown tool: secret.read');
$response = call('/mcp', 'admin.purge', [], ['user' => 'basic']);
check("tool which needs a role, user without the role: same error as an unknown tool", errorCode($response) === -32602);
$response = call('/mcp', 'admin.purge', [], ['user' => 'admin']);
check("tool which needs a role, user with the role: the tool is executed", ($response['json']['result']['isError'] ?? null) === false);
$response = call('/mcp', 'admin.publish', [], ['user' => 'rookie']);
check("tool with a forbidden role, user with this role: same error as an unknown tool", errorCode($response) === -32602);
$response = call('/mcp', 'users.count');
check("tool of another server: unknown tool", errorCode($response) === -32602);

print(TµAnsi::bold("tools/call: errors raised by the tools\n"));
readLog();
$response = call('/mcp', 'failing.business');
$result = $response['json']['result'] ?? [];
$log = readLog();
check("application exception: 200, result with an error", $response['status'] == 200 && ($result['isError'] ?? null) === true);
check("the message of the exception is sent, without the names of the controller and of the action",
      ($result['content'] ?? null) === [['type' => 'text', 'text' => 'The city is unknown.']]);
check("the message is written in the log with these names", str_contains($log, 'Mcp\Failing::business: The city is unknown.'));
$response = call('/mcp', 'failing.crash');
$result = $response['json']['result'] ?? [];
$log = readLog();
check("other exception: 200, result with an error", $response['status'] == 200 && ($result['isError'] ?? null) === true);
check("the message of the exception is not sent", ($result['content'] ?? null) === [['type' => 'text', 'text' => 'Internal error.']] &&
                                                 !str_contains($response['body'], 'Internal detail'));
check("the exception is written in the log, with its class, its file and its message",
      str_contains($log, 'RuntimeException') && str_contains($log, 'Failing.php') && str_contains($log, 'Internal detail which must not be sent.'));
$response = call('/mcp', 'failing.badOutput');
$log = readLog();
check("result which doesn't respect the output contract: result with an internal error",
      ($response['json']['result']['isError'] ?? null) === true && ($response['json']['result']['content'][0]['text'] ?? null) === 'Internal error.');
check("the error is written in the log", str_contains($log, "failing.badOutput") && str_contains($log, 'output contract'));
$response = call('/mcp', 'weather.ping');
check("the server still answers after these errors", ($response['json']['result']['isError'] ?? null) === false);

print(TµAnsi::bold("Several servers and namespaces\n"));
check("server defined by a route of the Router plugin, absolute namespace", array_keys(tools('/api/admin/mcp') ?? []) === ['users.count']);
$response = call('/api/admin/mcp', 'users.count');
check("tool of this server", ($response['json']['result']['structuredContent'] ?? null) === ['count' => 3]);
check("its tools are not the ones of the other server", errorCode(call('/api/admin/mcp', 'weather.ping')) === -32602);
check("server URL with a trailing slash in the configuration", ($response['json']['result']['isError'] ?? null) === false);
$names = array_keys(tools('/pub') ?? []);
check("server without namespace: tools of the global namespace", $names === ['notes.add', 'vault.open']);
$response = call('/pub', 'notes.add', ['text' => 'hello']);
check("tool of the global namespace", ($response['json']['result']['structuredContent'] ?? null) === ['added' => 'hello']);
check("default namespace and relative namespace", array_keys(tools('/mcp', ['config' => 'namespace']) ?? []) === ['calc.add']);
check("default namespace and absolute namespace", array_keys(tools('/abs', ['config' => 'namespace']) ?? []) === ['thing.get']);
check("default namespace only (no sub-namespace is searched)", array_keys(tools('/def', ['config' => 'namespace']) ?? []) === ['home.show']);
check("call with a default namespace", (call('/mcp', 'calc.add', [], ['config' => 'namespace'])['json']['result']['isError'] ?? null) === false);
check("server without database: anonymous requests are processed", count(tools('/mcp', ['config' => 'nodb']) ?? []) == count($expected));
check("server without database: tool call", (call('/mcp', 'weather.ping', [], ['config' => 'nodb'])['json']['result']['isError'] ?? null) === false);
$response = rpc('/fr/mcp', 'server/discover', [], ['config' => 'language']);
check("Language plugin: the server is the same with a language prefix",
      ($response['json']['result']['_meta']['io.modelcontextprotocol/serverInfo']['name'] ?? null) === 'Localized');
check("Language plugin: tools with a language prefix", isset(tools('/fr/mcp', ['config' => 'language'])['weather.current']));
check("Language plugin: tools without language prefix", isset(tools('/mcp', ['config' => 'language'])['weather.current']));

print(TµAnsi::bold("Suffix of the controllers\n"));
$names = array_keys(tools('/mcp', ['config' => 'suffix']) ?? []);
check("the suffix is removed from the tool names, and the classes without suffix are ignored", $names === ['user.list']);
$response = call('/mcp', 'user.list', [], ['config' => 'suffix']);
check("tool call: the suffix is added to the name of the controller", ($response['json']['result']['structuredContent'] ?? null) === ['users' => ['alice']]);
check("class without the suffix: unknown tool", errorCode(call('/mcp', 'helper.help', [], ['config' => 'suffix'])) === -32602);
check("tool name with the suffix: unknown tool", errorCode(call('/mcp', 'userController.list', [], ['config' => 'suffix'])) === -32602);

print(TµAnsi::bold("Cache of the list of tools\n"));
$cacheKey = 'temma-mcp-registry:/mcp';
check("first request: the tools are listed", array_keys(tools('/mcp', ['config' => 'cache']) ?? []) === ['first.run']);
$row = $cacheDb->queryOne('SELECT * FROM TemmaData WHERE key = ' . $cacheDb->quote($cacheKey));
check("the list is stored in the 'cache' data source, with the URL of the server in its key", isset($row['data']) && str_contains($row['data'], 'first.run'));
check("the list is stored with the configured lifetime", abs((int)($row['expiration'] ?? 0) - (time() + 300)) <= 5);
file_put_contents("$appPath/controllers/Cached/Second.php", "<?php\n\nnamespace Cached;\n\n#[\\Temma\\Attributes\\Mcp]\nclass Second extends \\Temma\\Web\\Controller {\n\t/** Second. */\n\tpublic function run() {\n\t}\n}\n");
check("new tool: the cached list is still used", array_keys(tools('/mcp', ['config' => 'cache']) ?? []) === ['first.run']);
check("new tool: it can be called at once (the cache is not used by the calls)",
      (call('/mcp', 'second.run', [], ['config' => 'cache'])['json']['result']['isError'] ?? null) === false);
$cacheDb->exec('DELETE FROM TemmaData');
check("cache entry removed: the list is generated again", array_keys(tools('/mcp', ['config' => 'cache']) ?? []) === ['first.run', 'second.run']);
$cacheDb->exec('UPDATE TemmaData SET expiration = ' . (time() - 10));
unlink("$appPath/controllers/Cached/Second.php");
check("cache entry expired: the list is generated again", array_keys(tools('/mcp', ['config' => 'cache']) ?? []) === ['first.run']);
$cacheDb->exec('DELETE FROM TemmaData');
check("configured data source: the tools are listed", array_keys(tools('/other', ['config' => 'cachesource']) ?? []) === ['first.run']);
check("configured data source: the list is stored, with the key of this server",
      $cacheDb->queryOne('SELECT COUNT(*) AS nbr FROM TemmaData WHERE key = ' . $cacheDb->quote('temma-mcp-registry:/other'))['nbr'] == 1);
tools('/mcp', ['config' => 'nodb']);
check("lifetime set to zero: nothing is stored", $cacheDb->queryOne('SELECT COUNT(*) AS nbr FROM TemmaData')['nbr'] == 1);

print(TµAnsi::bold("Definition errors\n"));
$labels = [
	'titleonclass'       => "title on the attribute of a controller",
	'descriptiononclass' => "description on the attribute of a controller",
	'badtype'            => "type which is not 'tool'",
	'payloadonclass'     => "Check\\Payload attribute on a tool controller",
	'outputonclass'      => "Check\\Output attribute on a tool controller",
	'paramsattribute'    => "Check\\Params attribute on a tool",
	'getattribute'       => "Check\\Get attribute on a tool",
	'proxy'              => "tool controller with a proxy action",
	'scalarinput'        => "input contract which is not an associative array",
	'nullableinput'      => "input contract which can be null",
	'badcontract'        => "input contract which is not valid",
	'twopayloads'        => "two Check\\Payload attributes",
	'scalaroutput'       => "output contract which is not an associative array",
	'extrakey'           => "key of the input contract which is not a parameter of the action",
	'missingkey'         => "parameter without default value which is not in the input contract",
	'optionalkey'        => "parameter without default value which is an optional key of the input contract",
	'nopayload'          => "parameter without default value and no input contract",
	'badname'            => "action name which doesn't give a valid tool name",
	'notanaction'        => "Mcp attribute on a method which is not an action",
];
foreach ($labels as $case => $label) {
	readLog();
	$response = rpc("/bad/$case", 'tools/list');
	$log = readLog();
	check("$label: the list fails with the error -32603, and the error is written in the log",
	      $response['status'] == 200 && errorCode($response) === -32603 && ($response['json']['error']['message'] ?? null) === 'Internal error.' &&
	      str_contains($log, 'Bad\\' . ucfirst($case) . '\\Tool::'));
}
foreach (['titleonclass', 'scalarinput', 'extrakey', 'nopayload', 'proxy'] as $case) {
	$response = call("/bad/$case", 'tool.run');
	check("call of a tool whose definition is not valid ($case): 200, error -32603", $response['status'] == 200 && errorCode($response) === -32603);
}
check("call of a method which is not an action: unknown tool", errorCode(call('/bad/notanaction', 'tool.run')) === -32602);
check("call of an action whose name is not valid: unknown tool", errorCode(call('/bad/badname', 'tool.run_it')) === -32602);
check("the discovery of a server doesn't need the tools", isset(rpc('/bad/titleonclass', 'server/discover')['json']['result']));

print(TµAnsi::bold("Direct access to the tools\n"));
$response = http('GET', '/notes/list');
check("action which is not a tool: reachable by its URL", $response['status'] == 200 && ($response['json'] ?? null) === ['notes' => ['first']]);
$response = http('GET', '/notes/add/hello');
check("action which is a tool: 404 by its URL", $response['status'] == 404 && !str_contains($response['body'], 'hello'));
$response = http('POST', '/notes/add', '{"text": "hello"}', $json);
check("action which is a tool: 404 with a POST request", $response['status'] == 404);
$response = http('GET', '/vault/open');
check("action of a tool controller: 404 by its URL", $response['status'] == 404 && !str_contains($response['body'], 'opened'));
$response = call('/pub', 'vault.open');
check("the same action is executed as a tool", ($response['json']['result']['isError'] ?? null) === false);
$response = http('GET', '/vault/open');
check("the action is still not reachable by its URL after a tool call", $response['status'] == 404);
$response = http('POST', '/mcp/anything', $discover, $discoverHeaders);
check("URL under the one of a server: 404", $response['status'] == 404);

// summary
print("\n");
if ($failed) {
	print(TµAnsi::color('red', "$failed test(s) failed out of $count.") . "\n");
	exit(1);
}
print(TµAnsi::color('green', "All tests passed ($count).") . "\n");

