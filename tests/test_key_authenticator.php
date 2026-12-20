#!/usr/bin/php
<?php

/**
 * Validation script for the authentication with API keys (\Temma\Auth\KeyAuthenticator object), with a real
 * database (SQLite). Builds a dummy application, and requests it with keys given by HTTP Basic authentication or
 * by a bearer token:
 * - through the Api plugin, which uses the authenticator and defines the "currentUser" and "currentUserId"
 *   template variables;
 * - from an ordinary controller, which uses the authenticator itself;
 * - from a script, without controller.
 * The tables are accessed with the default names, with names defined in the configuration ("userData" and
 * "apiKeyData"), and with DAO objects defined in the configuration ("userDao" and "apiKeyDao").
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;
use \Temma\Auth\KeyAuthenticator as TµKeyAuthenticator;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
\Temma\Base\Log::disable();
// the output is buffered until the end of the script: the Api plugin sends an HTTP header at each request
ob_start();

/* ********** DUMMY APPLICATION ********** */
$appPath = sys_get_temp_dir() . '/temma-key-authenticator-test-' . getmypid();
foreach (['controllers', 'etc', 'log', 'tmp', 'templates', 'var', 'lib/v1', 'lib/KeyTest'] as $dir)
	mkdir("$appPath/$dir", 0755, true);
register_shutdown_function(function() use ($appPath) {
	exec('rm -rf ' . escapeshellarg($appPath));
});

// body of the actions: copy of the user defined by the Api plugin
$files = [
	// API controller (version 1), reached through the Api plugin
	'lib/v1/Ping.php' => <<<'EOT'
		namespace v1;

		class Ping extends \Temma\Web\Controller {
			public function whoami() {
				$this['seen'] = [
					'user'   => $this['currentUser'],
					'userId' => $this['currentUserId'],
				];
			}
			#[\Temma\Attributes\Auth('admin')]
			public function admin() {
				$this['seen'] = ['reached' => true];
			}
		}
		EOT,
	// ordinary controller, which authenticates the user itself
	'controllers/Direct.php' => <<<'EOT'
		class Direct extends \Temma\Web\Controller {
			public function whoami() {
				$this['seen'] = [
					'user' => $this->_loader['\Temma\Auth\KeyAuthenticator']->authenticate(),
				];
			}
		}
		EOT,
	// DAO objects
	'lib/KeyTest/UserDao.php' => <<<'EOT'
		namespace KeyTest;

		class UserDao extends \Temma\Dao\Dao {
			protected $_tableName = 'tUser';
			protected $_idField = 'user_id';
			protected $_fields = [
				'user_id'       => 'id',
				'user_mail'     => 'email',
				'user_roles'    => 'roles',
				'user_services' => 'services',
				'last_access'   => 'date_last_access',
				'name',
			];
		}
		EOT,
	'lib/KeyTest/ApiKeyDao.php' => <<<'EOT'
		namespace KeyTest;

		class ApiKeyDao extends \Temma\Dao\Dao {
			protected $_tableName = 'tKey';
			protected $_idField = 'pubkey';
			protected $_fields = [
				'pubkey'  => 'public_key',
				'privkey' => 'private_key',
				'uid'     => 'user_id',
			];
		}
		EOT,
];
foreach ($files as $path => $code)
	file_put_contents("$appPath/$path", "<?php\n\n$code\n");

// database: tables with the default names, and tables with other names
$dsn = "sqlite:$appPath/var/db.sq3";
$db = \Temma\Base\Datasource::factory($dsn);
$db->exec('CREATE TABLE User (id INTEGER PRIMARY KEY AUTOINCREMENT, date_creation TEXT, date_last_login TEXT, date_last_access TEXT,
                             email TEXT NOT NULL UNIQUE, name TEXT, roles TEXT, services TEXT)');
$db->exec('CREATE TABLE ApiKey (public_key TEXT PRIMARY KEY, private_key TEXT NOT NULL, name TEXT, user_id INTEGER NOT NULL)');
$db->exec('CREATE TABLE tUser (user_id INTEGER PRIMARY KEY AUTOINCREMENT, date_creation TEXT, date_last_login TEXT, last_access TEXT,
                              user_mail TEXT NOT NULL UNIQUE, name TEXT, user_roles TEXT, user_services TEXT)');
$db->exec('CREATE TABLE tKey (pubkey TEXT PRIMARY KEY, privkey TEXT NOT NULL, name TEXT, uid INTEGER NOT NULL)');
// users: an administrator, a user without role, and a key whose user doesn't exist
$keys = [
	'admin'  => TµKeyAuthenticator::generateKeys(),
	'basic'  => TµKeyAuthenticator::generateKeys(),
	'orphan' => TµKeyAuthenticator::generateKeys(),
];
$db->exec("INSERT INTO User (id, email, name, roles, services) VALUES (12, 'albert@example.com', 'Albert', 'admin,writer', 'articles')");
$db->exec("INSERT INTO User (id, email, name, roles, services) VALUES (13, 'marie@example.com', 'Marie', NULL, NULL)");
$db->exec("INSERT INTO tUser (user_id, user_mail, name, user_roles, user_services) VALUES (22, 'albert@example.org', 'Albert', 'admin', 'articles,news')");
foreach (['admin' => [12, 22], 'basic' => [13, null], 'orphan' => [99, 99]] as $name => [$userId, $otherUserId]) {
	$public = $db->quote($keys[$name]['public']);
	$private = $db->quote(password_hash($keys[$name]['private'], PASSWORD_BCRYPT));
	$db->exec("INSERT INTO ApiKey (public_key, private_key, name, user_id) VALUES ($public, $private, 'Default', $userId)");
	if ($otherUserId)
		$db->exec("INSERT INTO tKey (pubkey, privkey, name, uid) VALUES ($public, $private, 'Default', $otherUserId)");
}

// configurations
$configs = [
	// default names of the tables and fields
	'default' => [],
	// names defined in the configuration
	'data' => [
		'userData' => [
			'table'            => 'tUser',
			'id'               => 'user_id',
			'email'            => 'user_mail',
			'roles'            => 'user_roles',
			'services'         => 'user_services',
			'date_last_access' => 'last_access',
		],
		'apiKeyData' => [
			'table'       => 'tKey',
			'public_key'  => 'pubkey',
			'private_key' => 'privkey',
			'user_id'     => 'uid',
		],
	],
	// DAO objects
	'dao' => [
		'userDao'   => '\KeyTest\UserDao',
		'apiKeyDao' => '\KeyTest\ApiKeyDao',
	],
];
foreach ($configs as $configName => $auth) {
	$config = [
		'application' => [
			'enableSessions' => false,
			'dataSources'    => ['db' => $dsn],
		],
		'loglevels'   => 'CRIT',
		'x-security'  => ['auth' => $auth],
	];
	foreach (['api' => ['\Temma\Plugins\Api'], 'direct' => []] as $type => $prePlugins) {
		$config['plugins'] = ['_pre' => $prePlugins];
		file_put_contents("$appPath/etc/temma-$configName-$type.php", "<?php\n\nreturn " . var_export($config, true) . ";\n");
	}
}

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
// defines the credentials sent with the next requests
function setCredentials(array $server) : void {
	foreach (['PHP_AUTH_USER', 'PHP_AUTH_PW', 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key)
		unset($_SERVER[$key]);
	$_SERVER = array_merge($_SERVER, $server);
}
// executes a request with the given credentials, and returns the 'seen' template variable set by the action,
// or 'http:<code>' / 'application:<code>' if an exception was thrown
function request(string $url, string $config, array $server) : null|string|array {
	global $appPath;
	setCredentials($server);
	try {
		$test = new \Temma\Web\Test($appPath, "$appPath/etc/temma-$config.php");
		$data = $test->execData($url);
	} catch (\Temma\Exceptions\Http $e) {
		return ('http:' . $e->getCode());
	} catch (\Temma\Exceptions\Application $e) {
		return ('application:' . $e->getCode());
	}
	return (is_array($data) ? ($data['seen'] ?? null) : $data);
}
// credentials of a user: HTTP Basic authentication, or bearer token
function basic(string $name) : array {
	global $keys;
	return (['PHP_AUTH_USER' => $keys[$name]['public'], 'PHP_AUTH_PW' => $keys[$name]['private']]);
}
function bearer(string $name) : array {
	global $keys;
	return (['HTTP_AUTHORIZATION' => 'Bearer ' . $keys[$name]['token']]);
}

/* ********** TESTS ********** */
print(TµAnsi::bold("Api plugin, default tables\n"));
$seen = request('/v1/ping/whoami', 'default-api', basic('admin'));
check("HTTP Basic authentication: the user is authenticated", ($seen['user']['id'] ?? null) == 12);
check("the data of the user are given", ($seen['user']['email'] ?? null) === 'albert@example.com' && ($seen['user']['name'] ?? null) === 'Albert');
check("the roles are indexed", ($seen['user']['roles'] ?? null) === ['admin' => true, 'writer' => true]);
check("the services are indexed", ($seen['user']['services'] ?? null) === ['articles' => true]);
check("'currentUserId' is the identifier of the user", ($seen['userId'] ?? null) == 12);
$lastAccess = $db->queryOne('SELECT date_last_access FROM User WHERE id = 12')['date_last_access'] ?? null;
check("the date of the last access is updated", is_string($lastAccess) && str_starts_with($lastAccess, date('Y-')));
check("the last access of the other users is not updated", $db->queryOne('SELECT date_last_access FROM User WHERE id = 13')['date_last_access'] === null);
$seen = request('/v1/ping/whoami', 'default-api', bearer('admin'));
check("bearer token: the user is authenticated", ($seen['user']['id'] ?? null) == 12 && ($seen['userId'] ?? null) == 12);
$seen = request('/v1/ping/whoami', 'default-api', bearer('basic'));
check("user without role nor service: empty lists", ($seen['user']['id'] ?? null) == 13 && $seen['user']['roles'] === [] && $seen['user']['services'] === []);
$seen = request('/v1/ping/whoami', 'default-api', []);
check("no credentials: no user", is_array($seen) && $seen['user'] === null && $seen['userId'] === null);
$seen = request('/v1/ping/whoami', 'default-api', ['PHP_AUTH_USER' => $keys['admin']['public'], 'PHP_AUTH_PW' => $keys['basic']['private']]);
check("private key of another user: no user", is_array($seen) && $seen['user'] === null);
$seen = request('/v1/ping/whoami', 'default-api', bearer('orphan'));
check("key whose user doesn't exist: no user", is_array($seen) && $seen['user'] === null && $seen['userId'] === null);
check("Auth attribute: access for a user who has the role", request('/v1/ping/admin', 'default-api', bearer('admin')) === ['reached' => true]);
check("Auth attribute: no access for a user who doesn't have the role",
      request('/v1/ping/admin', 'default-api', bearer('basic')) === 'application:' . \Temma\Exceptions\Application::UNAUTHORIZED);
check("Auth attribute: no access without credentials",
      request('/v1/ping/admin', 'default-api', []) === 'application:' . \Temma\Exceptions\Application::AUTHENTICATION);

print(TµAnsi::bold("Api plugin, tables defined in the configuration\n"));
foreach (['data' => "'userData' and 'apiKeyData'", 'dao' => "'userDao' and 'apiKeyDao'"] as $configName => $label) {
	$db->exec('UPDATE tUser SET last_access = NULL');
	$seen = request('/v1/ping/whoami', "$configName-api", bearer('admin'));
	check("$label: the user is authenticated", ($seen['user']['id'] ?? null) == 22 && ($seen['userId'] ?? null) == 22);
	check("$label: the fields are renamed", ($seen['user']['email'] ?? null) === 'albert@example.org' && ($seen['user']['name'] ?? null) === 'Albert');
	check("$label: the roles and the services are indexed",
	      ($seen['user']['roles'] ?? null) === ['admin' => true] && ($seen['user']['services'] ?? null) === ['articles' => true, 'news' => true]);
	$lastAccess = $db->queryOne('SELECT last_access FROM tUser WHERE user_id = 22')['last_access'] ?? null;
	check("$label: the date of the last access is updated", is_string($lastAccess) && str_starts_with($lastAccess, date('Y-')));
	$seen = request('/v1/ping/whoami', "$configName-api", bearer('basic'));
	check("$label: key which is not in the table: no user", is_array($seen) && $seen['user'] === null);
}

print(TµAnsi::bold("Authenticator used by a controller\n"));
foreach (['default' => 12, 'data' => 22, 'dao' => 22] as $configName => $userId) {
	$seen = request('/direct/whoami', "$configName-direct", bearer('admin'));
	check("configuration '$configName': the user is authenticated",
	      ($seen['user']['id'] ?? null) == $userId && isset($seen['user']['roles']['admin']));
}
$seen = request('/direct/whoami', 'default-direct', basic('admin'));
check("HTTP Basic authentication: the user is authenticated", ($seen['user']['id'] ?? null) == 12);
$seen = request('/direct/whoami', 'default-direct', []);
check("no credentials: null", is_array($seen) && $seen['user'] === null);
$seen = request('/direct/whoami', 'default-direct', ['HTTP_AUTHORIZATION' => 'Bearer ' . TµKeyAuthenticator::keysToToken($keys['admin']['public'], 'wrong')]);
check("wrong private key: null", is_array($seen) && $seen['user'] === null);

print(TµAnsi::bold("Authenticator used without controller\n"));
$config = new \Temma\Web\Config($appPath);
$config->readConfigurationFile("$appPath/etc/temma-default-direct.php");
$loader = new \Temma\Base\Loader(['config' => $config, 'dataSources' => ['db' => \Temma\Base\Datasource::factory($dsn)]]);
setCredentials(bearer('admin'));
$authenticator = $loader['\Temma\Auth\KeyAuthenticator'];
check("the loader gives the authenticator", $authenticator instanceof TµKeyAuthenticator);
$user = $authenticator->authenticate();
check("the user is authenticated", ($user['id'] ?? null) == 12 && ($user['roles'] ?? null) === ['admin' => true, 'writer' => true]);
setCredentials([]);
check("no credentials: null", $authenticator->authenticate() === null);
// without keys, the database is not needed
$authenticator = new TµKeyAuthenticator(new \Temma\Base\Loader(['config' => $config, 'dataSources' => []]));
check("no credentials, application without database: null", $authenticator->authenticate() === null);

print(TµAnsi::bold("Keys\n"));
$generated = TµKeyAuthenticator::generateKeys();
check("generateKeys(): public key of 32 characters, private key of 64 characters",
      mb_strlen($generated['public'], 'ascii') == 32 && mb_strlen($generated['private'], 'ascii') == 64);
check("generateKeys(): the token is the one of keysToToken()",
      $generated['token'] === TµKeyAuthenticator::keysToToken($generated['public'], $generated['private']));
check("keysToToken(): base64url encoding of 'public:private', without padding",
      TµKeyAuthenticator::keysToToken('abc', 'de') === 'YWJjOmRl' && TµKeyAuthenticator::keysToToken('a', 'b') === 'YTpi' &&
      TµKeyAuthenticator::keysToToken('ab?', 'c>') === 'YWI_OmM-');
check("Api plugin: keysToToken() gives the same token",
      \Temma\Plugins\Api::keysToToken($generated['public'], $generated['private']) === $generated['token']);
$fromPlugin = \Temma\Plugins\Api::generateKeys();
check("Api plugin: generateKeys() gives keys and a token",
      mb_strlen($fromPlugin['public'], 'ascii') == 32 && mb_strlen($fromPlugin['private'], 'ascii') == 64 &&
      $fromPlugin['token'] === TµKeyAuthenticator::keysToToken($fromPlugin['public'], $fromPlugin['private']));

// summary
print("\n");
if ($failed) {
	print(TµAnsi::color('red', "$failed test(s) failed out of $count.") . "\n");
	exit(1);
}
print(TµAnsi::color('green', "All tests passed ($count).") . "\n");

