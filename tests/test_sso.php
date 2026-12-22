#!/usr/bin/php
<?php

/**
 * Validation script for the SSO authentication: the \Temma\Auth\Sso object, its providers, and the
 * "sso" and "callback" actions of the \Temma\Controllers\Auth controller.
 * A fake identity provider runs on a local PHP server; no request is sent to a real provider.
 * - identity normalization;
 * - configuration of the providers, authentication flow stored in session (state, nonce, PKCE);
 * - OpenID Connect: authorization URL, token request, client authentication, ID token validation,
 *   discovery document (and its cache), UserInfo endpoint;
 * - specific rules of Google, Microsoft, LinkedIn and GitHub;
 * - controller: account resolution (known identity, link by verified email address, registration,
 *   refusals), statuses, redirections, custom table names (SQLite database);
 * - no secret is written in the logs.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;
use \Temma\Auth\Sso\Identity as TµSsoIdentity;
use \Temma\Exceptions\Application as TµApplicationException;
use \Temma\Exceptions\Framework as TµFrameworkException;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
// safety net: no request can reach a real identity provider (only the local fake server is reachable)
putenv('https_proxy=http://127.0.0.1:1');
putenv('http_proxy=http://127.0.0.1:1');
putenv('HTTPS_PROXY=http://127.0.0.1:1');
putenv('no_proxy=127.0.0.1,localhost');
// the logs are captured, to check that they don't contain secrets
$logs = [];
\Temma\Base\Log::setThreshold('DEBUG');
\Temma\Base\Log::addCallback(function($requestId, $message) use (&$logs) {
	$logs[] = $message;
});

/* ********** FAKE IDENTITY PROVIDER ********** */
$serverPath = sys_get_temp_dir() . '/temma-sso-test-' . getmypid();
mkdir($serverPath, 0755, true);
// the server logs the received requests, and returns the responses defined in the "scenario.json" file
file_put_contents("$serverPath/router.php", <<<'EOT'
	<?php
	$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
	$base = 'http://' . $_SERVER['HTTP_HOST'];
	file_put_contents(__DIR__ . '/requests.log', json_encode([
		'path'    => $path,
		'method'  => $_SERVER['REQUEST_METHOD'],
		'query'   => $_GET,
		'post'    => $_POST,
		'auth'    => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
		'accept'  => $_SERVER['HTTP_ACCEPT'] ?? null,
		'agent'   => $_SERVER['HTTP_USER_AGENT'] ?? null,
		'version' => $_SERVER['HTTP_X_GITHUB_API_VERSION'] ?? null,
	]) . "\n", FILE_APPEND | LOCK_EX);
	// discovery documents
	$discovery = [
		'/idp'          => [],
		'/idp-post'     => ['token_endpoint_auth_methods_supported' => ['client_secret_post']],
		'/idp-both'     => ['token_endpoint_auth_methods_supported' => ['client_secret_post', 'client_secret_basic']],
		'/idp-wrong'    => ['issuer' => "$base/other"],
		'/idp-insecure' => ['token_endpoint' => 'http://example.com/token'],
		'/idp-noinfo'   => ['userinfo_endpoint' => null],
		'/idp-partial'  => ['token_endpoint' => null],
	];
	if (preg_match('/^(\/[a-z-]+)\/\.well-known\/openid-configuration$/', $path, $matches) && isset($discovery[$matches[1]])) {
		header('Content-Type: application/json');
		print(json_encode(array_filter(array_merge([
			'issuer'                 => $base . $matches[1],
			'authorization_endpoint' => "$base/authorize",
			'token_endpoint'         => "$base/token",
			'userinfo_endpoint'      => "$base/userinfo",
		], $discovery[$matches[1]]))));
		return;
	}
	// responses defined by the scenario
	$scenario = json_decode((string)@file_get_contents(__DIR__ . '/scenario.json'), true) ?: [];
	if (!isset($scenario[$path])) {
		http_response_code(404);
		header('Content-Type: text/plain');
		print('Not found');
		return;
	}
	http_response_code($scenario[$path]['code'] ?? 200);
	if (isset($scenario[$path]['location']))
		header('Location: ' . $base . $scenario[$path]['location']);
	if (is_string($scenario[$path]['body'])) {
		header('Content-Type: text/html');
		print($scenario[$path]['body']);
		return;
	}
	header('Content-Type: application/json');
	print(json_encode($scenario[$path]['body']));
	EOT);
$port = rand(20000, 60000);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$serverPath/router.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
// wait for the server
foreach (range(1, 50) as $i) {
	usleep(100000);
	if (($socket = @fsockopen('127.0.0.1', $port))) {
		fclose($socket);
		break;
	}
}
define('SERVER_PATH', $serverPath);
define('BASE_URL', "http://127.0.0.1:$port");
define('ISSUER', BASE_URL . '/idp');
define('CLIENT_ID', 'client-123');
define('CLIENT_SECRET', 'S3cr3t+value/with:special chars');
define('CODE', 'authorization-code-xyz');
define('NONCE', 'nonce-abcdef');
define('VERIFIER', 'verifier-0123456789-0123456789-0123456789-01');
define('ACCESS_TOKEN', 'access-token-value');
define('REDIRECT_URI', 'https://www.example.com/auth/callback/idp');

/* ********** DUMMY APPLICATION ********** */
$appPath = sys_get_temp_dir() . '/temma-sso-app-' . getmypid();
foreach (['controllers', 'etc', 'log', 'tmp/sessions', 'templates', 'var'] as $dir)
	mkdir("$appPath/$dir", 0755, true);
register_shutdown_function(function() use ($server, $serverPath, $appPath) {
	proc_terminate($server);
	exec('rm -rf ' . escapeshellarg($serverPath) . ' ' . escapeshellarg($appPath));
});
// authentication controller, which logs the calls of the SSO extension point
file_put_contents("$appPath/controllers/TestAuth.php", <<<'EOT'
	<?php

	class TestAuth extends \Temma\Controllers\Auth {
		protected function _onSsoLogin(array $user, \Temma\Auth\Sso\Identity $identity, bool $created) : void {
			file_put_contents(__DIR__ . '/../tmp/hook.log', json_encode([
				'userId'  => $user['id'],
				'subject' => $identity->subject,
				'created' => $created,
			]) . "\n", FILE_APPEND);
		}
	}

	EOT);
// controller with a protected page, which stores the requested URL
file_put_contents("$appPath/controllers/Secret.php", <<<'EOT'
	<?php

	class Secret extends \Temma\Web\Controller {
		#[\Temma\Attributes\Auth(redirect: '/auth/login', storeUrl: true)]
		public function page() {
		}
	}

	EOT);
/**
 * Write a configuration file of the dummy application.
 * @param	string	$name	Name of the file (without extension).
 * @param	array	$auth	Content of the "x-security.auth" configuration, added to the SSO providers.
 */
function writeConfig(string $name, array $auth) : void {
	global $appPath;
	$conf = [
		'application' => [
			'dataSources'   => [
				'db'   => "sqlite:$appPath/var/db.sq3",
				'sess' => "file://$appPath/tmp/sessions",
			],
			'sessionSource' => 'sess',
		],
		'loglevels'   => 'DEBUG',
		'routes'      => ['auth' => 'TestAuth'],
		'plugins'     => ['_pre' => ['\Temma\Controllers\Auth']],
		'x-security'  => [
			'auth' => array_merge([
				'sso' => [
					'idp'    => ['type' => 'oidc', 'issuer' => ISSUER, 'clientId' => CLIENT_ID, 'clientSecret' => CLIENT_SECRET],
					'github' => ['type' => '\TestGitHub', 'clientId' => CLIENT_ID, 'clientSecret' => CLIENT_SECRET],
					'down'   => ['type' => 'oidc', 'label' => 'Unreachable', 'issuer' => BASE_URL . '/idp-down', 'clientId' => CLIENT_ID, 'clientSecret' => CLIENT_SECRET],
				],
			], $auth),
		],
	];
	file_put_contents("$appPath/etc/$name.php", "<?php\n\nreturn " . var_export($conf, true) . ";\n");
}
writeConfig('registration', ['registration' => true, 'baseUrl' => 'https://www.example.com/']);
writeConfig('closed', ['baseUrl' => 'https://www.example.com', 'redirection' => '/account']);
writeConfig('host', ['registration' => true]);
writeConfig('custom', [
	'registration' => true,
	'baseUrl'      => 'https://www.example.com',
	'identityData' => ['table' => 'tIdentity', 'id' => 'ident_id', 'provider' => 'prov', 'subject' => 'subj', 'user_id' => 'uid', 'email' => 'mail'],
]);
// database
$db = \Temma\Base\Datasource::factory("sqlite:$appPath/var/db.sq3");
$db->exec('CREATE TABLE User (id INTEGER PRIMARY KEY AUTOINCREMENT, date_creation TEXT, date_last_login TEXT, date_last_access TEXT,
                             email TEXT NOT NULL UNIQUE, name TEXT, roles TEXT, services TEXT)');
$db->exec('CREATE TABLE AuthToken (token TEXT PRIMARY KEY, expiration TEXT, user_id INTEGER)');
$db->exec('CREATE TABLE AuthIdentity (id INTEGER PRIMARY KEY AUTOINCREMENT, date_creation TEXT DEFAULT CURRENT_TIMESTAMP, provider TEXT NOT NULL,
                                     subject TEXT NOT NULL, user_id INTEGER NOT NULL, email TEXT, UNIQUE (provider, subject))');
$db->exec('CREATE TABLE tIdentity (ident_id INTEGER PRIMARY KEY AUTOINCREMENT, prov TEXT NOT NULL, subj TEXT NOT NULL, uid INTEGER NOT NULL, mail TEXT)');

/* ********** TEST OBJECTS ********** */
/** Fake configuration object, which only gives the "x-security.auth" extra configuration. */
class FakeConfig {
	/** Content of the "auth" key. */
	public array $auth = [];
	/**
	 * Return an extra configuration.
	 * @param	string	$name	Name of the configuration.
	 * @param	?string	$key	(optional) Key of the configuration.
	 * @return	mixed	The "auth" configuration, or null.
	 */
	public function xtra(string $name, ?string $key=null) : mixed {
		return (($name == 'security' && $key == 'auth') ? $this->auth : null);
	}
}
/** Fake cache, which stores the data in an array. */
class FakeCache {
	/** Stored data. */
	public array $data = [];
	/**
	 * Return a data.
	 * @param	string	$key	Key of the data.
	 * @return	mixed	The data, or null.
	 */
	public function get(string $key) : mixed {
		return ($this->data[$key] ?? null);
	}
	/**
	 * Store a data.
	 * @param	string	$key		Key of the data.
	 * @param	mixed	$value		The data.
	 * @param	mixed	$options	Options (lifetime).
	 */
	public function set(string $key, mixed $value, mixed $options=null) : void {
		$this->data[$key] = $value;
		$this->data["$key:ttl"] = $options;
	}
}
/** Cache which always fails. */
class BrokenCache {
	/**
	 * Fail to return a data.
	 * @param	string	$key	Key of the data.
	 * @throws	\Temma\Exceptions\IO	Always.
	 */
	public function get(string $key) : mixed {
		throw new \Temma\Exceptions\IO("Unable to read.", \Temma\Exceptions\IO::UNREADABLE);
	}
	/**
	 * Fail to store a data.
	 * @param	string	$key		Key of the data.
	 * @param	mixed	$value		The data.
	 * @param	mixed	$options	Options.
	 * @throws	\Temma\Exceptions\IO	Always.
	 */
	public function set(string $key, mixed $value, mixed $options=null) : void {
		throw new \Temma\Exceptions\IO("Unable to write.", \Temma\Exceptions\IO::UNWRITABLE);
	}
}
/** Google provider whose token endpoint is the fake server. */
class TestGoogle extends \Temma\Auth\Sso\Providers\Google {
	/** @return	string	URL of the fake token endpoint. */
	protected function _getTokenEndpoint() : string {
		return (BASE_URL . '/token');
	}
}
/** Microsoft provider whose token endpoint is the fake server. */
class TestMicrosoft extends \Temma\Auth\Sso\Providers\Microsoft {
	/** @return	string	URL of the fake token endpoint. */
	protected function _getTokenEndpoint() : string {
		return (BASE_URL . '/token');
	}
}
/** LinkedIn provider whose token and UserInfo endpoints are the fake server. */
class TestLinkedIn extends \Temma\Auth\Sso\Providers\LinkedIn {
	/** @return	string	URL of the fake token endpoint. */
	protected function _getTokenEndpoint() : string {
		return (BASE_URL . '/token');
	}
	/** @return	?string	URL of the fake UserInfo endpoint. */
	protected function _getUserinfoEndpoint() : ?string {
		return (BASE_URL . '/userinfo');
	}
}
/** GitHub provider whose token endpoint and API are the fake server. */
class TestGitHub extends \Temma\Auth\Sso\Providers\GitHub {
	/** @return	string	URL of the fake token endpoint. */
	protected function _getTokenEndpoint() : string {
		return (BASE_URL . '/token');
	}
	/** @return	string	URL of the fake API. */
	protected function _getApiUrl() : string {
		return (BASE_URL . '/api');
	}
}
/** Class which is not a provider. */
class NotAProvider {
}

/* ********** TEST MICRO-FRAMEWORK ********** */
$count = 0;
$failed = 0;
/**
 * Check a condition.
 * @param	string	$label	Test label.
 * @param	bool	$ok	Condition.
 */
function check(string $label, bool $ok) : void {
	global $count, $failed;
	$count++;
	if (!$ok)
		$failed++;
	print(TµAnsi::faint(sprintf('%03d', $count)) . ' ' .
	      TµAnsi::color(($ok ? 'green' : 'red'), ($ok ? 'OK' : 'KO')) . ' ' .
	      "$label\n");
}
/**
 * Define the responses of the fake server.
 * @param	array	$routes	Associative array (path => ['code' => HTTP status, 'body' => array (JSON) or string (HTML)]).
 */
function scenario(array $routes) : void {
	file_put_contents(SERVER_PATH . '/scenario.json', json_encode($routes));
}
/**
 * Return the requests received by the fake server since the last call, and clear the list.
 * @return	array	List of requests.
 */
function requests() : array {
	$path = SERVER_PATH . '/requests.log';
	if (!file_exists($path))
		return ([]);
	$requests = array_map(fn($line) => json_decode($line, true), file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
	unlink($path);
	return ($requests);
}
/**
 * Generate an ID token (with a fake signature).
 * @param	array	$claims	Claims of the token.
 * @return	string	The token.
 */
function idToken(array $claims) : string {
	$encode = fn($data) => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
	return ($encode(['alg' => 'RS256', 'typ' => 'JWT']) . '.' . $encode($claims) . '.ZmFrZS1zaWduYXR1cmU');
}
/**
 * Return the claims of a valid ID token.
 * @param	array	$override	(optional) Claims to add or replace.
 * @param	array	$remove		(optional) Names of the claims to remove.
 * @return	array	The claims.
 */
function claims(array $override=[], array $remove=[]) : array {
	$claims = array_merge([
		'iss'            => ISSUER,
		'aud'            => CLIENT_ID,
		'exp'            => time() + 300,
		'iat'            => time(),
		'nonce'          => NONCE,
		'sub'            => 'user-1',
		'email'          => 'alice@example.com',
		'email_verified' => true,
		'name'           => 'Alice Liddell',
		'picture'        => 'https://cdn.example.com/alice.png',
	], $override);
	return (array_diff_key($claims, array_flip($remove)));
}
/**
 * Return the scenario of a successful token request.
 * @param	array	$claims	Claims of the ID token.
 * @param	array	$routes	(optional) Other routes of the scenario.
 * @return	array	The scenario.
 */
function tokenRoute(array $claims, array $routes=[]) : array {
	return (array_merge([
		'/token' => ['code' => 200, 'body' => ['token_type' => 'Bearer', 'access_token' => ACCESS_TOKEN, 'id_token' => idToken($claims)]],
	], $routes));
}
/**
 * Ask an identity to a provider, with the given scenario.
 * @param	\Temma\Auth\Sso\Provider	$provider	The provider.
 * @param	array				$routes		Scenario of the fake server.
 * @return	\Temma\Auth\Sso\Identity|\Throwable	The identity, or the thrown exception.
 */
function getIdentity(\Temma\Auth\Sso\Provider $provider, array $routes) : TµSsoIdentity|\Throwable {
	scenario($routes);
	try {
		return ($provider->getIdentity(CODE, REDIRECT_URI, NONCE, VERIFIER));
	} catch (\Throwable $e) {
		return ($e);
	}
}
/**
 * Tell if a result is an application exception with the given code.
 * @param	mixed	$result	The result.
 * @param	int	$code	The expected exception code.
 * @return	bool	True if the result is the expected exception.
 */
function isError(mixed $result, int $code) : bool {
	return ($result instanceof TµApplicationException && $result->getCode() === $code);
}
/**
 * Tell if an identity is refused by a provider (AUTHENTICATION exception).
 * @param	\Temma\Auth\Sso\Provider	$provider	The provider.
 * @param	array				$claims		Claims of the ID token.
 * @return	bool	True if the identity is refused.
 */
function isRefused(\Temma\Auth\Sso\Provider $provider, array $claims) : bool {
	return (isError(getIdentity($provider, tokenRoute($claims)), TµApplicationException::AUTHENTICATION));
}
/**
 * Tell if the creation of a provider throws a configuration exception.
 * @param	callable	$callback	Function which creates the provider.
 * @return	bool	True if a configuration exception was thrown.
 */
function isConfigError(callable $callback) : bool {
	try {
		$callback();
	} catch (TµFrameworkException $e) {
		return ($e->getCode() === TµFrameworkException::CONFIG);
	}
	return (false);
}
/**
 * Extract the query parameters of a URL.
 * @param	?string	$url	The URL.
 * @return	array	The parameters.
 */
function urlParams(?string $url) : array {
	parse_str((string)parse_url((string)$url, PHP_URL_QUERY), $params);
	return ($params);
}

/* ********** IDENTITY ********** */
print(TµAnsi::bold("Identity normalization\n"));
$identity = new TµSsoIdentity('idp', 'user-1', ' alice@example.com ', true, ' Alice ', 'https://cdn.example.com/a.png', ['sub' => 'user-1']);
check('valid identity: values kept (and trimmed)', $identity->provider === 'idp' && $identity->subject === 'user-1' && $identity->email === 'alice@example.com' &&
      $identity->emailVerified === true && $identity->name === 'Alice' && $identity->avatar === 'https://cdn.example.com/a.png' && $identity->claims === ['sub' => 'user-1']);
check('email address converted to lower case', (new TµSsoIdentity('idp', 'user-1', ' Alice.Liddell@Example.COM ', true))->email === 'alice.liddell@example.com');
$identity = new TµSsoIdentity('idp', 'user-1', 'not an email', true, '', 'javascript:alert(1)');
check('invalid email address: null, and not verified', $identity->email === null && $identity->emailVerified === false);
check('empty name: null', $identity->name === null);
check('avatar which is not an HTTP(S) URL: null', $identity->avatar === null);
$identity = new TµSsoIdentity('idp', 'user-1', 'élise@example.com', true);
check('email address with non-ASCII characters: null', $identity->email === null && $identity->emailVerified === false);
$identity = new TµSsoIdentity('idp', 'user-1');
check('identity without email address: not verified', $identity->email === null && $identity->emailVerified === false);
foreach (['empty' => '', 'too long' => str_repeat('a', 256), 'non-ASCII' => 'usér', 'with a line feed' => "user\n1", 'ending with a line feed' => "user-1\n",
          'starting with a space' => ' user-1', 'ending with a space' => 'user-1 ', 'space' => ' '] as $label => $subject) {
	$result = null;
	try {
		new TµSsoIdentity('idp', $subject);
	} catch (\Throwable $e) {
		$result = $e;
	}
	check("$label subject: refused", isError($result, TµApplicationException::AUTHENTICATION));
}
check('subject of 255 characters: accepted', (new TµSsoIdentity('idp', str_repeat('a', 255)))->subject === str_repeat('a', 255));
check('subject of one character, subject with an inner space: accepted', (new TµSsoIdentity('idp', 'a'))->subject === 'a' && (new TµSsoIdentity('idp', 'a b'))->subject === 'a b');

/* ********** SSO OBJECT: CONFIGURATION ********** */
print(TµAnsi::bold("Configuration of the providers\n"));
$credentials = ['clientId' => CLIENT_ID, 'clientSecret' => CLIENT_SECRET];
$config = new FakeConfig();
$session = (new \ReflectionClass(\Temma\Base\Session::class))->newInstanceWithoutConstructor();
$_SESSION = [];
$cache = new FakeCache();
$loader = new \Temma\Base\Loader(['config' => $config, 'session' => $session]);
$config->auth = ['sso' => [
	'google'    => $credentials,
	'microsoft' => $credentials + ['tenant' => 'contoso.com'],
	'linkedin'  => $credentials,
	'github'    => $credentials + ['label' => 'Octocat'],
	'staff'     => $credentials + ['type' => 'oidc', 'issuer' => ISSUER],
	'my-google' => $credentials + ['type' => 'google', 'hostedDomain' => 'example.com'],
	'custom'    => $credentials + ['type' => '\TestGitHub'],
]];
$sso = new \Temma\Auth\Sso($loader);
check('getProviders(): names and labels, in the order of the configuration', $sso->getProviders() === [
	'google' => 'Google', 'microsoft' => 'Microsoft', 'linkedin' => 'LinkedIn', 'github' => 'Octocat',
	'staff' => 'Staff', 'my-google' => 'Google', 'custom' => 'GitHub',
]);
check('hasProvider(): configured provider', $sso->hasProvider('staff') === true);
check('hasProvider(): unknown provider', $sso->hasProvider('facebook') === false);
check('type deduced from the provider name', $sso->getProvider('google') instanceof \Temma\Auth\Sso\Providers\Google);
check('type given in the configuration', $sso->getProvider('my-google') instanceof \Temma\Auth\Sso\Providers\Google &&
      $sso->getProvider('staff') instanceof \Temma\Auth\Sso\Providers\Oidc);
check('type given as a class name', $sso->getProvider('custom') instanceof TestGitHub);
check('the provider objects are created once', $sso->getProvider('google') === $sso->getProvider('google'));
check('unknown provider: configuration exception', isConfigError(fn() => $sso->getProvider('facebook')));
/**
 * Tell if a provider configuration is refused.
 * @param	string	$name	Name of the provider.
 * @param	mixed	$conf	Configuration of the provider.
 * @return	bool	True if a configuration exception is thrown.
 */
function isConfRefused(string $name, mixed $conf) : bool {
	$config = new FakeConfig();
	$config->auth = ['sso' => [$name => $conf]];
	$sso = new \Temma\Auth\Sso(new \Temma\Base\Loader(['config' => $config]));
	return (isConfigError(fn() => $sso->getProvider($name)));
}
check('invalid provider name (upper-case letter): refused', isConfRefused('Google', $credentials + ['type' => 'google']));
check('invalid provider name (slash): refused', isConfRefused('my/idp', $credentials + ['type' => 'google']));
check('invalid provider name (51 characters): refused', isConfRefused(str_repeat('a', 51), $credentials + ['type' => 'google']));
check('provider name of 50 characters: accepted', !isConfRefused(str_repeat('a', 50), $credentials + ['type' => 'google']));
check('configuration which is not an array: refused', isConfRefused('google', 'client-id'));
check('name which is not a type, without type: refused', isConfRefused('staff', $credentials));
check('unknown type: refused', isConfRefused('staff', $credentials + ['type' => 'facebook']));
check('class which is not a provider: refused', isConfRefused('staff', $credentials + ['type' => '\NotAProvider']));
check('unknown class: refused', isConfRefused('staff', $credentials + ['type' => '\Unknown\Provider']));
check('missing client identifier: refused', isConfRefused('google', ['clientSecret' => CLIENT_SECRET]));
check('missing client secret: refused', isConfRefused('google', ['clientId' => CLIENT_ID]));
check('scopes which are not a list of strings: refused', isConfRefused('google', $credentials + ['scopes' => 'openid']) &&
      isConfRefused('google', $credentials + ['scopes' => ['openid', 12]]));
check('invalid timeout: refused', isConfRefused('google', $credentials + ['timeout' => 0]) && isConfRefused('google', $credentials + ['timeout' => '10']));
check('invalid label: refused', isConfRefused('google', $credentials + ['label' => '']));
check('OIDC without issuer: refused', isConfRefused('staff', $credentials + ['type' => 'oidc']));
check('OIDC with an insecure issuer: refused', isConfRefused('staff', $credentials + ['type' => 'oidc', 'issuer' => 'http://sso.example.com']));
check('OIDC with a loopback issuer in HTTP: accepted', !isConfRefused('staff', $credentials + ['type' => 'oidc', 'issuer' => 'http://localhost:8080/idp']));
check('OIDC with an insecure endpoint: refused', isConfRefused('staff', $credentials + ['type' => 'oidc', 'issuer' => ISSUER, 'tokenEndpoint' => 'http://sso.example.com/token']));
check('OIDC with trustEmail which is not a boolean: refused', isConfRefused('staff', $credentials + ['type' => 'oidc', 'issuer' => ISSUER, 'trustEmail' => 'yes']));
check('Google with an invalid hosted domain: refused', isConfRefused('google', $credentials + ['hostedDomain' => '']) &&
      isConfRefused('google', $credentials + ['hostedDomain' => 12]));
check('Google with an invalid list of hosted domains: refused', isConfRefused('google', $credentials + ['hostedDomain' => []]) &&
      isConfRefused('google', $credentials + ['hostedDomain' => ['example.com', '']]) &&
      isConfRefused('google', $credentials + ['hostedDomain' => ['example.com', 12]]) &&
      isConfRefused('google', $credentials + ['hostedDomain' => ['main' => 'example.com']]));
check('Google with a list of hosted domains: accepted', !isConfRefused('google', $credentials + ['hostedDomain' => ['example.com', 'example.org']]));
check('Microsoft with an invalid tenant: refused', isConfRefused('microsoft', $credentials + ['tenant' => 'contoso/../common']) &&
      isConfRefused('microsoft', $credentials + ['tenant' => "common\n"]));
$wrongConfig = new FakeConfig();
$wrongConfig->auth = ['sso' => 'google'];
check('SSO configuration which is not an array: refused', isConfigError(fn() => (new \Temma\Auth\Sso(new \Temma\Base\Loader(['config' => $wrongConfig])))->getProviders()));
check('without SSO configuration: no provider', (new \Temma\Auth\Sso(new \Temma\Base\Loader(['config' => new FakeConfig()])))->getProviders() === []);

/* ********** SSO OBJECT: AUTHENTICATION FLOW ********** */
print(TµAnsi::bold("Authentication flow\n"));
$url = $sso->getAuthorizationUrl('staff', REDIRECT_URI);
$params = urlParams($url);
$flow = $_SESSION['ssoFlow'] ?? [];
check('authorization URL: endpoint of the discovery document', str_starts_with($url, BASE_URL . '/authorize?'));
check('authorization URL: standard parameters', ($params['response_type'] ?? null) === 'code' && ($params['client_id'] ?? null) === CLIENT_ID &&
      ($params['redirect_uri'] ?? null) === REDIRECT_URI && ($params['scope'] ?? null) === 'openid email profile');
check('authorization URL: no response mode (the callback is a GET request)', !isset($params['response_mode']));
check('pending flow stored in session', ($flow['provider'] ?? null) === 'staff' && ($flow['redirectUri'] ?? null) === REDIRECT_URI &&
      abs(($flow['expiration'] ?? 0) - time() - 600) <= 2);
check('state: 32 hexadecimal characters, sent in the URL', (bool)preg_match('/^[0-9a-f]{32}$/', ($flow['state'] ?? '')) && ($params['state'] ?? null) === $flow['state']);
check('nonce: 32 hexadecimal characters, sent in the URL', (bool)preg_match('/^[0-9a-f]{32}$/', ($flow['nonce'] ?? '')) && ($params['nonce'] ?? null) === $flow['nonce']);
check('state and nonce are different', ($flow['state'] ?? null) !== ($flow['nonce'] ?? null));
check('PKCE verifier: 43 base64url characters', (bool)preg_match('/^[A-Za-z0-9_-]{43}$/', ($flow['verifier'] ?? '')));
check('PKCE challenge: S256 hash of the verifier', ($params['code_challenge_method'] ?? null) === 'S256' &&
      ($params['code_challenge'] ?? null) === rtrim(strtr(base64_encode(hash('sha256', ($flow['verifier'] ?? ''), true)), '+/', '-_'), '='));
$url2 = $sso->getAuthorizationUrl('staff', REDIRECT_URI);
check('a new flow replaces the previous one, with other random values', ($_SESSION['ssoFlow']['state'] ?? null) !== $flow['state'] &&
      ($_SESSION['ssoFlow']['nonce'] ?? null) !== $flow['nonce'] && ($_SESSION['ssoFlow']['verifier'] ?? null) !== $flow['verifier']);
check('without session: configuration exception', isConfigError(fn() => (new \Temma\Auth\Sso(new \Temma\Base\Loader(['config' => $config])))->getAuthorizationUrl('staff', REDIRECT_URI)));
/**
 * Run the end of an authentication flow.
 * @param	?array	$flow	Pending flow stored in session (null for none).
 * @param	array	$params	Parameters received on the redirect URI.
 * @param	array	$claims	(optional) Claims of the ID token returned by the fake server.
 * @param	string	$name	(optional) Name of the provider.
 * @return	\Temma\Auth\Sso\Identity|\Throwable	The identity, or the thrown exception.
 */
function authenticate(?array $flow, array $params, array $claims=[], string $name='staff') : TµSsoIdentity|\Throwable {
	global $sso;
	$_SESSION = $flow ? ['ssoFlow' => $flow] : [];
	scenario(tokenRoute($claims ?: claims(['nonce' => ($flow['nonce'] ?? '')])));
	try {
		return ($sso->authenticate($name, $params));
	} catch (\Throwable $e) {
		return ($e);
	}
}
$flow = ['provider' => 'staff', 'state' => 'state-123', 'nonce' => 'nonce-456', 'verifier' => VERIFIER, 'redirectUri' => REDIRECT_URI, 'expiration' => time() + 600];
requests();
$result = authenticate($flow, ['code' => CODE, 'state' => 'state-123']);
$tokenRequest = requests()[0] ?? [];
check('valid flow: identity returned', $result instanceof TµSsoIdentity && $result->provider === 'staff' && $result->subject === 'user-1');
check('valid flow: code, redirect URI and verifier of the flow sent to the token endpoint', ($tokenRequest['post']['code'] ?? null) === CODE &&
      ($tokenRequest['post']['redirect_uri'] ?? null) === REDIRECT_URI && ($tokenRequest['post']['code_verifier'] ?? null) === VERIFIER &&
      ($tokenRequest['post']['grant_type'] ?? null) === 'authorization_code');
check('valid flow: removed from the session', !isset($_SESSION['ssoFlow']));
check('nonce of the flow checked in the ID token', isError(authenticate($flow, ['code' => CODE, 'state' => 'state-123'], claims(['nonce' => 'other'])), TµApplicationException::AUTHENTICATION));
requests();
check('no pending flow: refused', isError(authenticate(null, ['code' => CODE, 'state' => 'state-123']), TµApplicationException::AUTHENTICATION));
check('expired flow: refused', isError(authenticate(['expiration' => time() - 1] + $flow, ['code' => CODE, 'state' => 'state-123']), TµApplicationException::AUTHENTICATION));
check('flow of another provider: refused', isError(authenticate(['provider' => 'google'] + $flow, ['code' => CODE, 'state' => 'state-123']), TµApplicationException::AUTHENTICATION));
check('wrong state: refused', isError(authenticate($flow, ['code' => CODE, 'state' => 'state-124']), TµApplicationException::AUTHENTICATION));
check('missing state: refused', isError(authenticate($flow, ['code' => CODE]), TµApplicationException::AUTHENTICATION));
check('state given as an array: refused', isError(authenticate($flow, ['code' => CODE, 'state' => ['state-123']]), TµApplicationException::AUTHENTICATION));
check('empty state, even with an empty state in the flow: refused', isError(authenticate(['state' => ''] + $flow, ['code' => CODE, 'state' => '']), TµApplicationException::AUTHENTICATION));
$result = authenticate($flow, ['error' => 'access_denied', 'error_description' => "The user\ndenied", 'state' => 'state-123']);
check('error returned by the provider: refused, with a cleaned message', isError($result, TµApplicationException::AUTHENTICATION) &&
      str_contains($result->getMessage(), 'access_denied') && str_contains($result->getMessage(), 'The user?denied'));
check('missing code: refused', isError(authenticate($flow, ['state' => 'state-123']), TµApplicationException::AUTHENTICATION));
check('code given as an array: refused', isError(authenticate($flow, ['code' => [CODE], 'state' => 'state-123']), TµApplicationException::AUTHENTICATION));
check('invalid flows: no request sent to the provider', requests() === []);
authenticate($flow, ['code' => CODE, 'state' => 'wrong']);
check('refused flow: removed from the session (single use)', !isset($_SESSION['ssoFlow']));

/* ********** OPENID CONNECT ********** */
print(TµAnsi::bold("OpenID Connect: token request\n"));
/**
 * Create an OIDC provider.
 * @param	array	$conf	(optional) Configuration keys added to the credentials.
 * @param	string	$class	(optional) Class of the provider.
 * @return	\Temma\Auth\Sso\Provider	The provider.
 */
function provider(array $conf=[], string $class='\Temma\Auth\Sso\Providers\Oidc') : \Temma\Auth\Sso\Provider {
	global $loader;
	if ($class == '\Temma\Auth\Sso\Providers\Oidc')
		$conf += ['issuer' => ISSUER];
	return (new $class('idp', $conf + ['clientId' => CLIENT_ID, 'clientSecret' => CLIENT_SECRET], $loader));
}
$oidc = provider();
requests();
$identity = getIdentity($oidc, tokenRoute(claims()));
$received = requests();
check('valid ID token: identity built from the claims', $identity instanceof TµSsoIdentity && $identity->subject === 'user-1' && $identity->email === 'alice@example.com' &&
      $identity->emailVerified === true && $identity->name === 'Alice Liddell' && $identity->avatar === 'https://cdn.example.com/alice.png' &&
      ($identity->claims['iss'] ?? null) === ISSUER);
check('discovery document fetched, then token endpoint called', count($received) == 2 && $received[0]['path'] === '/idp/.well-known/openid-configuration' &&
      $received[1]['path'] === '/token' && $received[1]['method'] === 'POST');
check('default client authentication: HTTP Basic, with form-urlencoded credentials',
      $received[1]['auth'] === 'Basic ' . base64_encode(urlencode(CLIENT_ID) . ':' . urlencode(CLIENT_SECRET)) && !isset($received[1]['post']['client_secret']));
check('request headers: JSON accepted, Temma user agent', $received[1]['accept'] === 'application/json' && str_starts_with((string)$received[1]['agent'], 'Temma/'));
getIdentity($oidc, tokenRoute(claims()));
check('discovery document fetched once per provider object', array_column(requests(), 'path') === ['/token']);
getIdentity(provider(['issuer' => BASE_URL . '/idp-post']), tokenRoute(claims(['iss' => BASE_URL . '/idp-post'])));
$tokenRequest = requests()[1] ?? [];
check('provider announcing only "client_secret_post": credentials in the body', ($tokenRequest['auth'] ?? null) === null &&
      ($tokenRequest['post']['client_id'] ?? null) === CLIENT_ID && ($tokenRequest['post']['client_secret'] ?? null) === CLIENT_SECRET);
getIdentity(provider(['issuer' => BASE_URL . '/idp-both']), tokenRoute(claims(['iss' => BASE_URL . '/idp-both'])));
check('provider announcing both methods: HTTP Basic', str_starts_with((string)(requests()[1]['auth'] ?? ''), 'Basic '));
check('error returned by the token endpoint (HTTP 400): authentication error', isError(getIdentity($oidc, [
	'/token' => ['code' => 400, 'body' => ['error' => 'invalid_grant', 'error_description' => 'Code expired']],
]), TµApplicationException::AUTHENTICATION));
check('error returned by the token endpoint (HTTP 200): authentication error', isError(getIdentity($oidc, [
	'/token' => ['code' => 200, 'body' => ['error' => 'bad_verification_code']],
]), TµApplicationException::AUTHENTICATION));
check('HTTP 500 from the token endpoint: dependency error', isError(getIdentity($oidc, ['/token' => ['code' => 500, 'body' => '<html>Error</html>']]), TµApplicationException::DEPENDENCY));
check('response which is not JSON: dependency error', isError(getIdentity($oidc, ['/token' => ['code' => 200, 'body' => '<html>OK</html>']]), TµApplicationException::DEPENDENCY));
check('response which is a JSON list: dependency error', isError(getIdentity($oidc, ['/token' => ['code' => 200, 'body' => ['a', 'b']]]), TµApplicationException::DEPENDENCY));
check('token endpoint not found: dependency error', isError(getIdentity($oidc, []), TµApplicationException::DEPENDENCY));
requests();
$result = getIdentity($oidc, ['/token' => ['code' => 307, 'location' => '/token2', 'body' => ''], '/token2' => tokenRoute(claims())['/token']]);
check('redirection returned by the token endpoint: not followed, dependency error', isError($result, TµApplicationException::DEPENDENCY) && array_column(requests(), 'path') === ['/token']);
check('response larger than 1 MiB: dependency error', isError(getIdentity($oidc, ['/token' => ['code' => 200, 'body' => ['id_token' => idToken(claims()), 'padding' => str_repeat('a', 1100000)]]]), TµApplicationException::DEPENDENCY));
check('response of 500 KiB: accepted', getIdentity($oidc, ['/token' => ['code' => 200, 'body' => ['id_token' => idToken(claims()), 'padding' => str_repeat('a', 512000)]]]) instanceof TµSsoIdentity);
check('response without ID token: authentication error', isError(getIdentity($oidc, ['/token' => ['code' => 200, 'body' => ['access_token' => ACCESS_TOKEN]]]), TµApplicationException::AUTHENTICATION));
foreach (['two parts' => 'abc.def', 'payload which is not base64url' => 'abc.d*f.ghi', 'payload which is not JSON' => 'abc.' . base64_encode('text') . '.ghi',
          'payload which is a JSON list' => 'abc.' . base64_encode('[1,2]') . '.ghi'] as $label => $token)
	check("malformed ID token ($label): authentication error", isError(getIdentity($oidc, ['/token' => ['code' => 200, 'body' => ['id_token' => $token]]]), TµApplicationException::AUTHENTICATION));
requests();

print(TµAnsi::bold("OpenID Connect: ID token validation\n"));
check('valid claims: accepted', !isRefused($oidc, claims()));
check('wrong issuer: refused', isRefused($oidc, claims(['iss' => ISSUER . '/'])));
check('missing issuer: refused', isRefused($oidc, claims([], ['iss'])));
check('wrong audience: refused', isRefused($oidc, claims(['aud' => 'other-client'])));
check('missing audience: refused', isRefused($oidc, claims([], ['aud'])));
check('audience given as a list with the client: accepted', !isRefused($oidc, claims(['aud' => [CLIENT_ID]])));
check('audience with another client: refused', isRefused($oidc, claims(['aud' => [CLIENT_ID, 'other-client']])));
check('empty audience list: refused', isRefused($oidc, claims(['aud' => []])));
check('authorized party equal to the client: accepted', !isRefused($oidc, claims(['azp' => CLIENT_ID])));
check('other authorized party: refused', isRefused($oidc, claims(['azp' => 'other-client'])));
check('expired token: refused', isRefused($oidc, claims(['exp' => time() - 120])));
check('token expired for less than the tolerance: accepted', !isRefused($oidc, claims(['exp' => time() - 30])));
check('missing expiration: refused', isRefused($oidc, claims([], ['exp'])));
check('expiration given as a string: refused', isRefused($oidc, claims(['exp' => (string)(time() + 300)])));
check('token issued in the future: refused', isRefused($oidc, claims(['iat' => time() + 300])));
check('token issued in the future, within the tolerance: accepted', !isRefused($oidc, claims(['iat' => time() + 30])));
check('token without issue date: accepted', !isRefused($oidc, claims([], ['iat'])));
check('wrong nonce: refused', isRefused($oidc, claims(['nonce' => 'other-nonce'])));
check('missing nonce: refused', isRefused($oidc, claims([], ['nonce'])));
check('nonce which is not a string: refused', isRefused($oidc, claims(['nonce' => 12])));
check('missing subject: refused', isRefused($oidc, claims([], ['sub'])));
check('subject which is not a string: refused', isRefused($oidc, claims(['sub' => 12])));
check('subject with non-ASCII characters: refused', isRefused($oidc, claims(['sub' => 'usér'])));
$identity = getIdentity($oidc, tokenRoute(claims(['email_verified' => 'true'])));
check('"email_verified" given as the "true" string: verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === true);
foreach (['false' => false, 'the "false" string' => 'false', '1' => 1, 'the "yes" string' => 'yes'] as $label => $value) {
	$identity = getIdentity($oidc, tokenRoute(claims(['email_verified' => $value])));
	check("\"email_verified\" equal to $label: not verified", $identity instanceof TµSsoIdentity && $identity->emailVerified === false && $identity->email === 'alice@example.com');
}
$identity = getIdentity($oidc, tokenRoute(claims([], ['email_verified'])));
check('no "email_verified" claim: not verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === false);
$trusting = provider(['trustEmail' => true]);
$identity = getIdentity($trusting, tokenRoute(claims([], ['email_verified'])));
check('trustEmail, no "email_verified" claim: verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === true);
$identity = getIdentity($trusting, tokenRoute(claims(['email_verified' => false])));
check('trustEmail, "email_verified" claim equal to false: not verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === false);
requests();

print(TµAnsi::bold("OpenID Connect: discovery document\n"));
check('issuer of the document different from the configured one: dependency error',
      isError(getIdentity(provider(['issuer' => BASE_URL . '/idp-wrong']), tokenRoute(claims())), TµApplicationException::DEPENDENCY));
check('document without token endpoint: dependency error',
      isError(getIdentity(provider(['issuer' => BASE_URL . '/idp-partial']), tokenRoute(claims())), TµApplicationException::DEPENDENCY));
check('unknown discovery document: dependency error',
      isError(getIdentity(provider(['issuer' => BASE_URL . '/idp-down']), tokenRoute(claims())), TµApplicationException::DEPENDENCY));
requests();
$result = getIdentity(provider(['issuer' => BASE_URL . '/idp-insecure']), tokenRoute(claims()));
check('insecure token endpoint in the document: dependency error, no request sent to it',
      isError($result, TµApplicationException::DEPENDENCY) && array_column(requests(), 'path') === ['/idp-insecure/.well-known/openid-configuration']);
$result = null;
try {
	provider(['issuer' => BASE_URL . '/idp-down'])->getAuthorizationUrl(REDIRECT_URI, 'state', 'nonce', 'challenge');
} catch (\Throwable $e) {
	$result = $e;
}
check('authorization URL of an unreachable provider: dependency error', isError($result, TµApplicationException::DEPENDENCY));
requests();
$explicit = provider(['authorizationEndpoint' => BASE_URL . '/explicit/authorize', 'tokenEndpoint' => BASE_URL . '/token']);
$url = $explicit->getAuthorizationUrl(REDIRECT_URI, 'state', 'nonce', 'challenge');
$identity = getIdentity($explicit, tokenRoute(claims()));
check('endpoints given in the configuration: used, without discovery', str_starts_with($url, BASE_URL . '/explicit/authorize?') &&
      $identity instanceof TµSsoIdentity && array_column(requests(), 'path') === ['/token']);
$queryEndpoint = provider(['authorizationEndpoint' => BASE_URL . '/authorize?tenant=abc', 'tokenEndpoint' => BASE_URL . '/token']);
check('authorization endpoint with a query string: parameters appended', str_starts_with($queryEndpoint->getAuthorizationUrl(REDIRECT_URI, 's', 'n', 'c'), BASE_URL . '/authorize?tenant=abc&response_type=code&'));
// cache
$cachedLoader = new \Temma\Base\Loader(['config' => $config, 'dataSources' => ['cache' => $cache]]);
$cached = new \Temma\Auth\Sso\Providers\Oidc('idp', $credentials + ['issuer' => ISSUER], $cachedLoader);
getIdentity($cached, tokenRoute(claims()));
$cacheKey = 'temma-sso-discovery:' . hash('sha256', ISSUER);
check('discovery document stored in the "cache" data source, for 24 hours', ($cache->data[$cacheKey]['token_endpoint'] ?? null) === BASE_URL . '/token' &&
      ($cache->data["$cacheKey:ttl"] ?? null) === ['expiration' => 86400]);
requests();
$cached = new \Temma\Auth\Sso\Providers\Oidc('idp', $credentials + ['issuer' => ISSUER], $cachedLoader);
$identity = getIdentity($cached, tokenRoute(claims()));
check('cached discovery document: used without request', $identity instanceof TµSsoIdentity && array_column(requests(), 'path') === ['/token']);
$cache->data[$cacheKey] = 'garbage';
$cached = new \Temma\Auth\Sso\Providers\Oidc('idp', $credentials + ['issuer' => ISSUER], $cachedLoader);
$identity = getIdentity($cached, tokenRoute(claims()));
check('invalid cached document: fetched again', $identity instanceof TµSsoIdentity && count(requests()) == 2 && is_array($cache->data[$cacheKey]));
$cache->data[$cacheKey]['expiration'] = time() - 1;
$cached = new \Temma\Auth\Sso\Providers\Oidc('idp', $credentials + ['issuer' => ISSUER], $cachedLoader);
$identity = getIdentity($cached, tokenRoute(claims()));
check('expired cached document (data source without lifetime): fetched again', $identity instanceof TµSsoIdentity && count(requests()) == 2 && $cache->data[$cacheKey]['expiration'] > time());
// cached document of an HTTPS issuer, with a loopback endpoint in HTTP: the cache is not used (and the real provider can't be reached)
$cache->data['temma-sso-discovery:' . hash('sha256', 'https://sso.example.com')] = ['authorization_endpoint' => BASE_URL . '/authorize', 'token_endpoint' => BASE_URL . '/token', 'expiration' => time() + 600];
$cached = new \Temma\Auth\Sso\Providers\Oidc('idp', $credentials + ['issuer' => 'https://sso.example.com'], $cachedLoader);
check('HTTP endpoints cached for an HTTPS issuer: refused, no request sent to them', isError(getIdentity($cached, tokenRoute(claims(['iss' => 'https://sso.example.com']))), TµApplicationException::DEPENDENCY) && requests() === []);
// cache which can't be used
$brokenLoader = new \Temma\Base\Loader(['config' => $config, 'dataSources' => ['cache' => new BrokenCache()]]);
$identity = getIdentity(new \Temma\Auth\Sso\Providers\Oidc('idp', $credentials + ['issuer' => ISSUER], $brokenLoader), tokenRoute(claims()));
check('failing cache: ignored, discovery document fetched', $identity instanceof TµSsoIdentity && count(requests()) == 2);
// real data source
$fileCache = \Temma\Base\Datasource::factory('file://' . SERVER_PATH . '/cache');
$fileLoader = new \Temma\Base\Loader(['config' => $config, 'dataSources' => ['cache' => $fileCache]]);
$identity = getIdentity(new \Temma\Auth\Sso\Providers\Oidc('idp', $credentials + ['issuer' => ISSUER], $fileLoader), tokenRoute(claims()));
$identity2 = getIdentity(new \Temma\Auth\Sso\Providers\Oidc('idp', $credentials + ['issuer' => BASE_URL . '/idp-both'], $fileLoader), tokenRoute(claims(['iss' => BASE_URL . '/idp-both'])));
requests();
$identity3 = getIdentity(new \Temma\Auth\Sso\Providers\Oidc('idp', $credentials + ['issuer' => ISSUER], $fileLoader), tokenRoute(claims()));
check('file data source used as cache: documents of two issuers stored, then read without request', $identity instanceof TµSsoIdentity && $identity2 instanceof TµSsoIdentity &&
      $identity3 instanceof TµSsoIdentity && array_column(requests(), 'path') === ['/token']);

print(TµAnsi::bold("OpenID Connect: UserInfo endpoint\n"));
$userinfo = ['sub' => 'user-1', 'email' => 'alice@example.com', 'email_verified' => true, 'name' => 'Alice from UserInfo', 'picture' => 'https://cdn.example.com/alice.png'];
requests();
getIdentity($oidc, tokenRoute(claims(), ['/userinfo' => ['code' => 200, 'body' => $userinfo]]));
check('ID token with an email address: UserInfo endpoint not called', array_column(requests(), 'path') === ['/token']);
$identity = getIdentity($oidc, tokenRoute(claims([], ['email', 'email_verified']), ['/userinfo' => ['code' => 200, 'body' => $userinfo]]));
$received = requests();
check('ID token without email address: UserInfo endpoint called with the access token', ($received[1]['path'] ?? null) === '/userinfo' &&
      $received[1]['method'] === 'GET' && $received[1]['auth'] === 'Bearer ' . ACCESS_TOKEN);
check('UserInfo claims added to the identity, without replacing the ones of the ID token', $identity instanceof TµSsoIdentity &&
      $identity->email === 'alice@example.com' && $identity->emailVerified === true && $identity->name === 'Alice Liddell');
check('UserInfo response about another user: refused', isError(getIdentity($oidc, tokenRoute(claims([], ['email', 'email_verified']), [
	'/userinfo' => ['code' => 200, 'body' => ['sub' => 'user-2'] + $userinfo],
])), TµApplicationException::AUTHENTICATION));
check('UserInfo response without subject: refused', isError(getIdentity($oidc, tokenRoute(claims([], ['email', 'email_verified']), [
	'/userinfo' => ['code' => 200, 'body' => array_diff_key($userinfo, ['sub' => true])],
])), TµApplicationException::AUTHENTICATION));
$identity = getIdentity($oidc, tokenRoute(claims([], ['email']), ['/userinfo' => ['code' => 200, 'body' => array_diff_key($userinfo, ['email_verified' => true])]]));
check('email address given by the UserInfo endpoint, "email_verified" only in the ID token: not verified', $identity instanceof TµSsoIdentity &&
      $identity->email === 'alice@example.com' && $identity->emailVerified === false);
scenario(['/token' => ['code' => 200, 'body' => ['access_token' => "token\r\nX-Injected: yes", 'id_token' => idToken(claims([], ['email', 'email_verified']))]], '/userinfo' => ['code' => 200, 'body' => $userinfo]]);
requests();
$identity = $oidc->getIdentity(CODE, REDIRECT_URI, NONCE, VERIFIER);
check('access token with line feeds: UserInfo endpoint not called', $identity->email === null && array_column(requests(), 'path') === ['/token']);
$identity = getIdentity($oidc, tokenRoute(claims([], ['email', 'email_verified']), ['/userinfo' => ['code' => 500, 'body' => '<html>Error</html>']]));
check('failure of the UserInfo request: ignored, identity without email address', $identity instanceof TµSsoIdentity && $identity->email === null && $identity->emailVerified === false);
requests();
scenario(['/token' => ['code' => 200, 'body' => ['id_token' => idToken(claims([], ['email', 'email_verified']))]], '/userinfo' => ['code' => 200, 'body' => $userinfo]]);
$identity = $oidc->getIdentity(CODE, REDIRECT_URI, NONCE, VERIFIER);
check('no access token: UserInfo endpoint not called', $identity->email === null && array_column(requests(), 'path') === ['/token']);
$identity = getIdentity(provider(['issuer' => BASE_URL . '/idp-noinfo']), tokenRoute(claims(['iss' => BASE_URL . '/idp-noinfo'], ['email', 'email_verified']), ['/userinfo' => ['code' => 200, 'body' => $userinfo]]));
check('provider without UserInfo endpoint: not called', $identity instanceof TµSsoIdentity && $identity->email === null && !in_array('/userinfo', array_column(requests(), 'path')));

/* ********** GOOGLE ********** */
print(TµAnsi::bold("Google\n"));
$google = provider([], '\TestGoogle');
$googleClaims = fn(array $override=[], array $remove=[]) => claims($override + ['iss' => 'https://accounts.google.com', 'email' => 'alice@gmail.com'], $remove);
$url = (new \Temma\Auth\Sso\Providers\Google('google', $credentials, $loader))->getAuthorizationUrl(REDIRECT_URI, 'state', 'nonce', 'challenge');
$params = urlParams($url);
check('authorization URL: Google endpoint, PKCE and nonce', str_starts_with($url, 'https://accounts.google.com/o/oauth2/v2/auth?') &&
      ($params['code_challenge'] ?? null) === 'challenge' && ($params['nonce'] ?? null) === 'nonce' && ($params['scope'] ?? null) === 'openid email profile' && !isset($params['hd']));
requests();
$identity = getIdentity($google, tokenRoute($googleClaims()));
$tokenRequest = requests()[0] ?? [];
check('token request: credentials in the body, no discovery', ($tokenRequest['path'] ?? null) === '/token' && ($tokenRequest['post']['client_secret'] ?? null) === CLIENT_SECRET && $tokenRequest['auth'] === null);
check('issuer "https://accounts.google.com": accepted', $identity instanceof TµSsoIdentity);
check('issuer "accounts.google.com": accepted', !isRefused($google, $googleClaims(['iss' => 'accounts.google.com'])));
check('other issuer: refused', isRefused($google, $googleClaims(['iss' => ISSUER])));
check('"@gmail.com" address, verified: verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === true);
$identity = getIdentity($google, tokenRoute($googleClaims(['email' => 'Alice@GMAIL.com', 'email_verified' => 'true'])));
check('"@gmail.com" address in upper case, "email_verified" as a string: verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === true);
$identity = getIdentity($google, tokenRoute($googleClaims(['email' => 'alice@yahoo.com'])));
check('third-party address without hosted domain: not verified', $identity instanceof TµSsoIdentity && $identity->email === 'alice@yahoo.com' && $identity->emailVerified === false);
$identity = getIdentity($google, tokenRoute($googleClaims(['email' => 'alice@notgmail.com'])));
check('address whose domain ends with "gmail.com": not verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === false);
$identity = getIdentity($google, tokenRoute($googleClaims(['email' => 'alice@example.com', 'hd' => 'example.com'])));
check('Workspace account (hosted domain): verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === true);
$identity = getIdentity($google, tokenRoute($googleClaims(['email_verified' => false])));
check('"@gmail.com" address, not verified by Google: not verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === false);
$workspace = provider(['hostedDomain' => 'Example.com'], '\TestGoogle');
check('hostedDomain: sent in the authorization URL', (urlParams($workspace->getAuthorizationUrl(REDIRECT_URI, 's', 'n', 'c'))['hd'] ?? null) === 'Example.com');
check('hostedDomain: account of the domain accepted (case-insensitive)', !isRefused($workspace, $googleClaims(['email' => 'alice@example.com', 'hd' => 'example.COM'])));
check('hostedDomain: account of another domain refused', isRefused($workspace, $googleClaims(['email' => 'alice@other.com', 'hd' => 'other.com'])));
check('hostedDomain: account without hosted domain refused', isRefused($workspace, $googleClaims()));
$workspaces = provider(['hostedDomain' => ['Example.com', 'example.org']], '\TestGoogle');
check('hostedDomain (list): asterisk sent in the authorization URL', (urlParams($workspaces->getAuthorizationUrl(REDIRECT_URI, 's', 'n', 'c'))['hd'] ?? null) === '*');
check('hostedDomain (list): account of the first domain accepted (case-insensitive)', !isRefused($workspaces, $googleClaims(['email' => 'alice@example.com', 'hd' => 'example.COM'])));
check('hostedDomain (list): account of the second domain accepted', !isRefused($workspaces, $googleClaims(['email' => 'alice@example.org', 'hd' => 'example.org'])));
check('hostedDomain (list): account of another domain refused', isRefused($workspaces, $googleClaims(['email' => 'alice@other.com', 'hd' => 'other.com'])));
check('hostedDomain (list): account without hosted domain refused', isRefused($workspaces, $googleClaims()));
check('hostedDomain (list): asterisk as hosted domain refused', isRefused($workspaces, $googleClaims(['hd' => '*'])));
$oneWorkspace = provider(['hostedDomain' => ['example.com']], '\TestGoogle');
check('hostedDomain (list of one domain): domain sent in the authorization URL', (urlParams($oneWorkspace->getAuthorizationUrl(REDIRECT_URI, 's', 'n', 'c'))['hd'] ?? null) === 'example.com');
requests();

/* ********** MICROSOFT ********** */
print(TµAnsi::bold("Microsoft\n"));
$tenantId = '72f988bf-86f1-41af-91ab-2d7cd011db47';
$consumerTenantId = '9188040d-6c67-4c5b-b112-36a304b66dad';
$microsoftClaims = fn(array $override=[], array $remove=[]) => claims($override + ['iss' => "https://login.microsoftonline.com/$tenantId/v2.0", 'tid' => $tenantId], array_merge($remove, ['email_verified']));
$microsoft = provider([], '\TestMicrosoft');
$url = (new \Temma\Auth\Sso\Providers\Microsoft('microsoft', $credentials, $loader))->getAuthorizationUrl(REDIRECT_URI, 'state', 'nonce', 'challenge');
check('authorization URL: "common" tenant by default, PKCE and nonce', str_starts_with($url, 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize?') &&
      (urlParams($url)['code_challenge'] ?? null) === 'challenge' && (urlParams($url)['nonce'] ?? null) === 'nonce');
$url = (new \Temma\Auth\Sso\Providers\Microsoft('microsoft', $credentials + ['tenant' => 'contoso.com'], $loader))->getAuthorizationUrl(REDIRECT_URI, 's', 'n', 'c');
check('authorization URL: configured tenant', str_starts_with($url, 'https://login.microsoftonline.com/contoso.com/oauth2/v2.0/authorize?'));
requests();
$identity = getIdentity($microsoft, tokenRoute($microsoftClaims()));
check('token request: credentials in the body, no discovery', array_column(requests(), 'path') === ['/token']);
check('issuer built from the tenant of the user: accepted', $identity instanceof TµSsoIdentity && $identity->subject === 'user-1');
check('issuer of another tenant than the "tid" claim: refused', isRefused($microsoft, $microsoftClaims(['iss' => "https://login.microsoftonline.com/$consumerTenantId/v2.0"])));
check('"tid" claim which is not a GUID: refused', isRefused($microsoft, $microsoftClaims(['iss' => 'https://login.microsoftonline.com/common/v2.0', 'tid' => 'common'])));
check('missing "tid" claim: refused', isRefused($microsoft, $microsoftClaims([], ['tid'])));
check('multi-tenant, work account without "xms_edov": email address not verified', $identity instanceof TµSsoIdentity && $identity->email === 'alice@example.com' && $identity->emailVerified === false);
foreach (['true' => true, 'the "true" string' => 'true', '1' => 1, 'the "1" string' => '1'] as $label => $value) {
	$identity = getIdentity($microsoft, tokenRoute($microsoftClaims(['xms_edov' => $value])));
	check("multi-tenant, \"xms_edov\" equal to $label: verified", $identity instanceof TµSsoIdentity && $identity->emailVerified === true);
}
$identity = getIdentity($microsoft, tokenRoute($microsoftClaims(['xms_edov' => false])));
check('multi-tenant, "xms_edov" equal to false: not verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === false);
$identity = getIdentity($microsoft, tokenRoute($microsoftClaims(['email_verified' => true])));
check('multi-tenant, "email_verified" claim (not a Microsoft claim): ignored', $identity instanceof TµSsoIdentity && $identity->emailVerified === false);
$identity = getIdentity($microsoft, tokenRoute($microsoftClaims(['iss' => "https://login.microsoftonline.com/$consumerTenantId/v2.0", 'tid' => $consumerTenantId])));
check('multi-tenant, personal account: verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === true);
$identity = getIdentity($microsoft, tokenRoute($microsoftClaims(['xms_edov' => true], ['email'])));
check('account without email address: no email address, not verified', $identity instanceof TµSsoIdentity && $identity->email === null && $identity->emailVerified === false);
$singleTenant = provider(['tenant' => mb_strtoupper($tenantId)], '\TestMicrosoft');
$identity = getIdentity($singleTenant, tokenRoute($microsoftClaims()));
check('tenant ID: account of the tenant accepted (case-insensitive), email address verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === true);
check('tenant ID: account of another tenant refused', isRefused($singleTenant, $microsoftClaims(['iss' => "https://login.microsoftonline.com/$consumerTenantId/v2.0", 'tid' => $consumerTenantId])));
$identity = getIdentity(provider(['tenant' => 'contoso.com'], '\TestMicrosoft'), tokenRoute($microsoftClaims()));
check('tenant domain: email address verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === true);
foreach (['Common', 'ORGANIZATIONS'] as $tenant) {
	$identity = getIdentity(provider(['tenant' => $tenant], '\TestMicrosoft'), tokenRoute($microsoftClaims()));
	check("\"$tenant\" tenant (other case), without \"xms_edov\": not verified", $identity instanceof TµSsoIdentity && $identity->emailVerified === false);
}
check('"Consumers" tenant (other case): work account refused', isRefused(provider(['tenant' => 'Consumers'], '\TestMicrosoft'), $microsoftClaims()));
$consumers = provider(['tenant' => 'consumers'], '\TestMicrosoft');
check('"consumers" tenant: work account refused', isRefused($consumers, $microsoftClaims()));
$identity = getIdentity($consumers, tokenRoute($microsoftClaims(['iss' => "https://login.microsoftonline.com/$consumerTenantId/v2.0", 'tid' => $consumerTenantId])));
check('"consumers" tenant: personal account accepted, email address verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === true);
$identity = getIdentity(provider(['tenant' => 'organizations'], '\TestMicrosoft'), tokenRoute($microsoftClaims()));
check('"organizations" tenant, without "xms_edov": not verified', $identity instanceof TµSsoIdentity && $identity->emailVerified === false);
requests();

/* ********** LINKEDIN ********** */
print(TµAnsi::bold("LinkedIn\n"));
$linkedin = provider([], '\TestLinkedIn');
$linkedinClaims = fn(array $override=[], array $remove=[]) => claims($override + ['iss' => 'https://www.linkedin.com/oauth'], $remove);
$url = (new \Temma\Auth\Sso\Providers\LinkedIn('linkedin', $credentials, $loader))->getAuthorizationUrl(REDIRECT_URI, 'state', 'nonce', 'challenge');
$params = urlParams($url);
check('authorization URL: LinkedIn endpoint, nonce, no PKCE', str_starts_with($url, 'https://www.linkedin.com/oauth/v2/authorization?') &&
      ($params['nonce'] ?? null) === 'nonce' && !isset($params['code_challenge']) && !isset($params['code_challenge_method']));
requests();
$identity = getIdentity($linkedin, tokenRoute($linkedinClaims()));
$tokenRequest = requests()[0] ?? [];
check('token request: credentials in the body, no PKCE verifier', ($tokenRequest['post']['client_secret'] ?? null) === CLIENT_SECRET && !isset($tokenRequest['post']['code_verifier']));
check('issuer of the discovery document: accepted', $identity instanceof TµSsoIdentity && $identity->emailVerified === true);
check('issuer of the documentation: accepted', !isRefused($linkedin, $linkedinClaims(['iss' => 'https://www.linkedin.com'])));
check('other issuer: refused', isRefused($linkedin, $linkedinClaims(['iss' => ISSUER])));
check('ID token without nonce: accepted', !isRefused($linkedin, $linkedinClaims([], ['nonce'])));
check('ID token with another nonce: refused', isRefused($linkedin, $linkedinClaims(['nonce' => 'other-nonce'])));
requests();
$identity = getIdentity($linkedin, tokenRoute($linkedinClaims([], ['email', 'email_verified', 'name', 'picture']), [
	'/userinfo' => ['code' => 200, 'body' => $userinfo],
]));
check('claims read from the UserInfo endpoint', $identity instanceof TµSsoIdentity && $identity->email === 'alice@example.com' && $identity->emailVerified === true &&
      $identity->name === 'Alice from UserInfo' && array_column(requests(), 'path') === ['/token', '/userinfo']);
$identity = getIdentity($linkedin, tokenRoute($linkedinClaims([], ['email', 'email_verified']), [
	'/userinfo' => ['code' => 200, 'body' => array_diff_key($userinfo, ['email_verified' => true])],
]));
check('email address without "email_verified": not verified', $identity instanceof TµSsoIdentity && $identity->email === 'alice@example.com' && $identity->emailVerified === false);
$identity = getIdentity(provider(['trustEmail' => true], '\TestLinkedIn'), tokenRoute($linkedinClaims([], ['email_verified'])));
check('the trustEmail key is ignored', $identity instanceof TµSsoIdentity && $identity->emailVerified === false);
requests();

/* ********** GITHUB ********** */
print(TµAnsi::bold("GitHub\n"));
$github = provider([], '\TestGitHub');
$githubUser = ['id' => 583231, 'login' => 'octocat', 'name' => 'The Octocat', 'avatar_url' => 'https://avatars.example.com/u/583231'];
$githubEmails = [
	['email' => 'old@example.com', 'primary' => false, 'verified' => true],
	['email' => 'octocat@example.com', 'primary' => true, 'verified' => true],
];
$githubRoutes = fn(array $user, mixed $emails) => [
	'/token'           => ['code' => 200, 'body' => ['access_token' => ACCESS_TOKEN, 'token_type' => 'bearer', 'scope' => 'user:email']],
	'/api/user'        => ['code' => 200, 'body' => $user],
	'/api/user/emails' => ['code' => 200, 'body' => $emails],
];
$url = (new \Temma\Auth\Sso\Providers\GitHub('github', $credentials, $loader))->getAuthorizationUrl(REDIRECT_URI, 'state', 'nonce', 'challenge');
$params = urlParams($url);
check('authorization URL: GitHub endpoint, "user:email" scope, PKCE, no nonce', str_starts_with($url, 'https://github.com/login/oauth/authorize?') &&
      ($params['scope'] ?? null) === 'user:email' && ($params['code_challenge'] ?? null) === 'challenge' && ($params['code_challenge_method'] ?? null) === 'S256' && !isset($params['nonce']));
requests();
$identity = getIdentity($github, $githubRoutes($githubUser, $githubEmails));
$received = requests();
check('identity read from the API', $identity instanceof TµSsoIdentity && $identity->subject === '583231' && $identity->name === 'The Octocat' &&
      $identity->avatar === 'https://avatars.example.com/u/583231' && ($identity->claims['login'] ?? null) === 'octocat');
check('email address: the primary one, verified', $identity instanceof TµSsoIdentity && $identity->email === 'octocat@example.com' && $identity->emailVerified === true);
check('token request: credentials and PKCE verifier in the body, JSON accepted', ($received[0]['post']['client_secret'] ?? null) === CLIENT_SECRET &&
      ($received[0]['post']['code_verifier'] ?? null) === VERIFIER && $received[0]['accept'] === 'application/json');
check('API requests: user, then email addresses (100 per page)', ($received[1]['path'] ?? null) === '/api/user' && ($received[2]['path'] ?? null) === '/api/user/emails' &&
      ($received[2]['query']['per_page'] ?? null) === '100');
check('API requests: access token, GitHub media type, API version and user agent', $received[1]['auth'] === 'Bearer ' . ACCESS_TOKEN &&
      $received[1]['accept'] === 'application/vnd.github+json' && $received[1]['version'] === '2026-03-10' && str_starts_with((string)$received[1]['agent'], 'Temma/') &&
      $received[2]['auth'] === 'Bearer ' . ACCESS_TOKEN);
$identity = getIdentity($github, $githubRoutes(['name' => null] + $githubUser, $githubEmails));
check('user without name: the login is used', $identity instanceof TµSsoIdentity && $identity->name === 'octocat');
$identity = getIdentity($github, $githubRoutes($githubUser, [['email' => 'octocat@example.com', 'primary' => true, 'verified' => false], ['email' => 'old@example.com', 'primary' => false, 'verified' => true]]));
check('primary email address not verified: no email address', $identity instanceof TµSsoIdentity && $identity->email === null && $identity->emailVerified === false);
$identity = getIdentity($github, $githubRoutes($githubUser, []));
check('no email address: identity without email address', $identity instanceof TµSsoIdentity && $identity->email === null);
check('error returned by the token endpoint with HTTP 200: authentication error', isError(getIdentity($github, [
	'/token' => ['code' => 200, 'body' => ['error' => 'bad_verification_code', 'error_description' => 'The code passed is incorrect or expired.']],
]), TµApplicationException::AUTHENTICATION));
check('response without access token: authentication error', isError(getIdentity($github, ['/token' => ['code' => 200, 'body' => ['token_type' => 'bearer']]]), TµApplicationException::AUTHENTICATION));
check('user request refused by the API: dependency error', isError(getIdentity($github, ['/api/user' => ['code' => 401, 'body' => ['message' => 'Bad credentials']]] + $githubRoutes($githubUser, $githubEmails)), TµApplicationException::DEPENDENCY));
check('email request refused by the API: dependency error', isError(getIdentity($github, ['/api/user/emails' => ['code' => 403, 'body' => ['message' => 'Forbidden']]] + $githubRoutes($githubUser, $githubEmails)), TµApplicationException::DEPENDENCY));
check('user without identifier: dependency error', isError(getIdentity($github, $githubRoutes(['login' => 'octocat'], $githubEmails)), TµApplicationException::DEPENDENCY));
check('user identifier which is not an integer: dependency error', isError(getIdentity($github, $githubRoutes(['id' => ' 12 '] + $githubUser, $githubEmails)), TµApplicationException::DEPENDENCY));
requests();
$result = getIdentity($github, ['/token' => ['code' => 200, 'body' => ['access_token' => "token\r\nX-Injected: yes"]]] + $githubRoutes($githubUser, $githubEmails));
check('access token with line feeds: dependency error, API not called', isError($result, TµApplicationException::DEPENDENCY) && array_column(requests(), 'path') === ['/token']);
requests();

/* ********** CONTROLLER ********** */
/**
 * Run a complete authentication flow through the controller.
 * @param	\Temma\Web\Test	$test		Test object of the application.
 * @param	string		$provider	Name of the provider.
 * @param	callable	$routes		Function which receives the nonce and returns the scenario of the fake server.
 * @param	?array		$params		(optional) Parameters of the callback. By default, the code and the state of the flow.
 * @param	?string		$sessionId	(optional) Identifier of an existing session.
 * @return	array	Associative array with the 'url' (authorization URL), 'query' (its parameters), 'sessionId', 'redirect'
 *			(redirection of the callback), 'status' (authentication status) and 'userId' (authenticated user) keys.
 */
function ssoFlow(\Temma\Web\Test $test, string $provider, callable $routes, ?array $params=null, ?string $sessionId=null) : array {
	$response = $test->execResponse("/auth/sso/$provider", 'GET', null, ($sessionId ? ['TemmaSession' => $sessionId] : null));
	$url = $response->getRedirection();
	$query = urlParams($url);
	$sessionId = $test->getLoader()->session->getSessionId();
	scenario($routes($query['nonce'] ?? ''));
	$params ??= ['code' => CODE, 'state' => ($query['state'] ?? '')];
	$response = $test->execResponse("/auth/callback/$provider", 'GET', $params, ['TemmaSession' => $sessionId]);
	$session = $test->getLoader()->session;
	return ([
		'url'       => $url,
		'query'     => $query,
		'sessionId' => $sessionId,
		'redirect'  => $response->getRedirection(),
		'status'    => $session->get('__authStatus'),
		'userId'    => $session->get('currentUserId'),
	]);
}
/**
 * Return the scenario generator of an OIDC login.
 * @param	array	$override	(optional) Claims to add or replace.
 * @param	array	$remove		(optional) Names of the claims to remove.
 * @return	callable	The generator.
 */
function oidcLogin(array $override=[], array $remove=[]) : callable {
	return (fn(string $nonce) => tokenRoute(claims(['nonce' => $nonce] + $override, $remove)));
}
/**
 * Return the calls of the SSO extension point since the last call, and clear the list.
 * @return	array	List of calls.
 */
function hookCalls() : array {
	global $appPath;
	$path = "$appPath/tmp/hook.log";
	if (!file_exists($path))
		return ([]);
	$calls = array_map(fn($line) => json_decode($line, true), file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
	unlink($path);
	return ($calls);
}
/**
 * Return the HTTP error of a request.
 * @param	\Temma\Web\Test	$test	Test object of the application.
 * @param	string		$url	Requested URL.
 * @return	?int	The HTTP error code, or null.
 */
function httpError(\Temma\Web\Test $test, string $url) : ?int {
	try {
		return ($test->execResponse($url)->getHttpError());
	} catch (\Temma\Exceptions\Http $e) {
		return ($e->getCode());
	}
}

print(TµAnsi::bold("Controller: authentication of a new user\n"));
$open = new \Temma\Web\Test($appPath, "$appPath/etc/registration.php");
$closed = new \Temma\Web\Test($appPath, "$appPath/etc/closed.php");
$data = $open->execData('/auth/login');
check('login page: providers given to the template', ($data['ssoProviders'] ?? null) === ['idp' => 'Idp', 'github' => 'GitHub', 'down' => 'Unreachable']);
check('unknown provider: 404 on the "sso" action', httpError($open, '/auth/sso/facebook') === 404);
check('unknown provider: 404 on the "callback" action', httpError($open, '/auth/callback/facebook') === 404);
$result = ssoFlow($open, 'idp', oidcLogin());
check('"sso" action: redirection to the provider, with the redirect URI built from the base URL', str_starts_with((string)$result['url'], BASE_URL . '/authorize?') &&
      ($result['query']['redirect_uri'] ?? null) === 'https://www.example.com/auth/callback/idp');
$users = $db->queryAll('SELECT * FROM User');
$identities = $db->queryAll('SELECT * FROM AuthIdentity');
check('unknown identity, registration enabled: user created with the email address and the name', count($users) == 1 &&
      $users[0]['email'] === 'alice@example.com' && $users[0]['name'] === 'Alice Liddell' && !empty($users[0]['date_creation']));
check('identity linked to the user', count($identities) == 1 && $identities[0]['provider'] === 'idp' && $identities[0]['subject'] === 'user-1' &&
      $identities[0]['user_id'] == $users[0]['id'] && $identities[0]['email'] === 'alice@example.com');
check('user authenticated and redirected to the home page', $result['userId'] == $users[0]['id'] && $result['redirect'] === '/' && $result['status'] === null);
check('last login date updated', !empty($users[0]['date_last_login']));
check('extension point called, for a created user', hookCalls() === [['userId' => (int)$users[0]['id'], 'subject' => 'user-1', 'created' => true]]);
$aliceId = $users[0]['id'];
$response = $open->execResponse('/auth/sso/idp', 'GET', null, ['TemmaSession' => $result['sessionId']]);
check('authenticated user: "sso" action redirects to the home page', $response->getRedirection() === '/');

print(TµAnsi::bold("Controller: known identity\n"));
$result = ssoFlow($open, 'idp', oidcLogin(['email' => 'alice@new-address.com', 'email_verified' => false, 'name' => 'Alice Hargreaves']));
$users = $db->queryAll('SELECT * FROM User');
$identities = $db->queryAll('SELECT * FROM AuthIdentity');
check('known identity with another (unverified) email address: same user authenticated', $result['userId'] == $aliceId && $result['status'] === null && count($users) == 1);
check('email address and name of the user not modified', $users[0]['email'] === 'alice@example.com' && $users[0]['name'] === 'Alice Liddell');
check('email address of the identity updated', count($identities) == 1 && $identities[0]['email'] === 'alice@new-address.com');
check('extension point called, for an existing user', hookCalls() === [['userId' => (int)$aliceId, 'subject' => 'user-1', 'created' => false]]);
$result = ssoFlow($open, 'idp', oidcLogin([], ['email', 'email_verified']));
check('known identity without email address: authenticated, email address of the identity kept', $result['userId'] == $aliceId &&
      $db->queryOne('SELECT email FROM AuthIdentity WHERE subject = ' . $db->quote('user-1'), 'email') === 'alice@new-address.com');
$db->exec('INSERT INTO User (email, name) VALUES (' . $db->quote('alice@new-address.com') . ', ' . $db->quote('Other Alice') . ')');
$result = ssoFlow($open, 'idp', oidcLogin(['email' => 'alice@new-address.com']));
check('known identity whose email address belongs to another user: the identity wins', $result['userId'] == $aliceId);
$db->exec('DELETE FROM User WHERE email = ' . $db->quote('alice@new-address.com'));
hookCalls();

print(TµAnsi::bold("Controller: link by email address\n"));
$db->exec('INSERT INTO User (email, name) VALUES (' . $db->quote('bob@example.com') . ', ' . $db->quote('Bob') . ')');
$bobId = $db->queryOne('SELECT id FROM User WHERE email = ' . $db->quote('bob@example.com'), 'id');
$result = ssoFlow($closed, 'idp', oidcLogin(['sub' => 'user-bob', 'email' => 'bob@example.com', 'name' => 'Robert']));
check('unknown identity, existing user (registration disabled): identity linked', $result['userId'] == $bobId && $result['status'] === null &&
      $db->queryOne('SELECT user_id FROM AuthIdentity WHERE subject = ' . $db->quote('user-bob'), 'user_id') == $bobId);
check('existing user: name not modified', $db->queryOne("SELECT name FROM User WHERE id = $bobId", 'name') === 'Bob');
check('configured redirection used after the login', $result['redirect'] === '/account');
check('extension point called, for an existing user', hookCalls() === [['userId' => (int)$bobId, 'subject' => 'user-bob', 'created' => false]]);
$result = ssoFlow($closed, 'idp', oidcLogin(['sub' => 'user-bob-2', 'email' => 'bob@example.com']));
check('other identity of the same provider with the same email address: linked too', $result['userId'] == $bobId &&
      (int)$db->queryOne("SELECT COUNT(*) AS nb FROM AuthIdentity WHERE provider = 'idp' AND user_id = $bobId", 'nb') === 2);
$result = ssoFlow($closed, 'github', fn() => $githubRoutes(['id' => 42, 'login' => 'bob'], [['email' => 'bob@example.com', 'primary' => true, 'verified' => true]]));
check('identity of another provider (GitHub) with the same email address: linked', $result['userId'] == $bobId &&
      $db->queryOne("SELECT user_id FROM AuthIdentity WHERE provider = 'github' AND subject = '42'", 'user_id') == $bobId);
$result = ssoFlow($closed, 'idp', oidcLogin(['sub' => 'user-bob-3', 'email' => 'BOB@Example.com']));
check('email address given with another case: linked to the existing user, stored in lower case', $result['userId'] == $bobId &&
      $db->queryOne('SELECT email FROM AuthIdentity WHERE subject = ' . $db->quote('user-bob-3'), 'email') === 'bob@example.com');
$result = ssoFlow($open, 'idp', oidcLogin(['sub' => 'user-upper', 'email' => 'New.User@Example.COM']));
check('registration: email address of the user stored in lower case', $result['userId'] !== null &&
      $db->queryOne('SELECT email FROM User WHERE id = ' . (int)$result['userId'], 'email') === 'new.user@example.com');
hookCalls();
$result = ssoFlow($closed, 'idp', oidcLogin(['sub' => 'user-carol', 'email' => 'carol@example.com']));
check('unknown identity, unknown user, registration disabled: refused with the "ssoNoAccount" status', $result['userId'] === null && $result['status'] === 'ssoNoAccount' &&
      $result['redirect'] === '/auth/login' && (int)$db->queryOne('SELECT COUNT(*) AS nb FROM User WHERE email = ' . $db->quote('carol@example.com'), 'nb') === 0);
$result = ssoFlow($open, 'idp', oidcLogin(['sub' => 'user-dave', 'email' => 'dave@example.com', 'email_verified' => false]));
check('unknown identity, email address not verified: refused with the "ssoEmail" status', $result['userId'] === null && $result['status'] === 'ssoEmail' &&
      (int)$db->queryOne('SELECT COUNT(*) AS nb FROM User WHERE email = ' . $db->quote('dave@example.com'), 'nb') === 0);
$result = ssoFlow($closed, 'idp', oidcLogin(['sub' => 'user-mallory', 'email' => 'bob@example.com', 'email_verified' => false]));
check('unknown identity, unverified email address of an existing user: refused, not linked', $result['userId'] === null && $result['status'] === 'ssoEmail' &&
      (int)$db->queryOne('SELECT COUNT(*) AS nb FROM AuthIdentity WHERE subject = ' . $db->quote('user-mallory'), 'nb') === 0);
$result = ssoFlow($open, 'idp', oidcLogin(['sub' => 'user-erin'], ['email', 'email_verified']));
check('unknown identity without email address: refused with the "ssoEmail" status', $result['userId'] === null && $result['status'] === 'ssoEmail');
check('refused identities: extension point not called', hookCalls() === []);
$result = ssoFlow($open, 'idp', oidcLogin(['sub' => 'user-long', 'email' => 'long@example.com', 'name' => str_repeat('é', 200)]));
check('name longer than 255 bytes: truncated on a character boundary', $db->queryOne('SELECT name FROM User WHERE email = ' . $db->quote('long@example.com'), 'name') === str_repeat('é', 127));
// identity whose user has been removed
$db->exec("INSERT INTO AuthIdentity (provider, subject, user_id, email) VALUES ('idp', 'user-ghost', 9999, 'ghost@example.com')");
$result = ssoFlow($open, 'idp', oidcLogin(['sub' => 'user-ghost', 'email' => 'ghost@example.com']));
$ghostId = $db->queryOne('SELECT id FROM User WHERE email = ' . $db->quote('ghost@example.com'), 'id');
check('identity whose user does not exist anymore: removed, then processed as an unknown identity', $ghostId && $result['userId'] == $ghostId &&
      $db->queryAll('SELECT user_id FROM AuthIdentity WHERE subject = ' . $db->quote('user-ghost')) == [['user_id' => $ghostId]]);
hookCalls();

print(TµAnsi::bold("Controller: refused flows\n"));
$nbUsers = (int)$db->queryOne('SELECT COUNT(*) AS nb FROM User', 'nb');
$result = ssoFlow($open, 'idp', oidcLogin(['sub' => 'user-frank', 'email' => 'frank@example.com']), ['code' => CODE, 'state' => 'wrong-state']);
check('wrong state: "ssoError" status, redirection to the login page', $result['userId'] === null && $result['status'] === 'ssoError' && $result['redirect'] === '/auth/login');
$result = ssoFlow($open, 'idp', oidcLogin(), ['error' => 'access_denied', 'state' => 'whatever']);
check('authentication cancelled by the user: "ssoCancelled" status', $result['userId'] === null && $result['status'] === 'ssoCancelled' && $result['redirect'] === '/auth/login');
$result = ssoFlow($open, 'idp', oidcLogin(), ['error' => 'server_error', 'state' => 'whatever']);
check('other error returned by the provider: "ssoError" status', $result['status'] === 'ssoError');
$result = ssoFlow($open, 'idp', oidcLogin(['aud' => 'other-client', 'sub' => 'user-frank', 'email' => 'frank@example.com']));
check('invalid ID token: "ssoError" status', $result['userId'] === null && $result['status'] === 'ssoError');
$result = ssoFlow($open, 'idp', fn() => ['/token' => ['code' => 400, 'body' => ['error' => 'invalid_grant']]]);
check('code refused by the provider: "ssoError" status', $result['userId'] === null && $result['status'] === 'ssoError');
$result = ssoFlow($open, 'idp', oidcLogin(['sub' => 'user-frank', 'email' => 'frank@example.com']), null);
$replay = $open->execResponse('/auth/callback/idp', 'GET', ['code' => CODE, 'state' => $result['query']['state']]);
check('callback replayed in another session: "ssoError" status', $open->getLoader()->session->get('__authStatus') === 'ssoError' && $replay->getRedirection() === '/auth/login');
$response = $open->execResponse('/auth/callback/idp', 'GET', ['code' => CODE, 'state' => 'state']);
check('callback without pending flow: "ssoError" status', $open->getLoader()->session->get('__authStatus') === 'ssoError' && $response->getRedirection() === '/auth/login');
$response = $open->execResponse('/auth/callback/github', 'GET', ['code' => CODE, 'state' => $result['query']['state']]);
check('callback of another provider than the one of the flow: "ssoError" status', $open->getLoader()->session->get('__authStatus') === 'ssoError');
$response = $open->execResponse('/auth/sso/down');
check('unreachable provider: "ssoError" status on the "sso" action, redirection to the login page', $open->getLoader()->session->get('__authStatus') === 'ssoError' &&
      $response->getRedirection() === '/auth/login');
check('refused flows: only the valid one created a user', (int)$db->queryOne('SELECT COUNT(*) AS nb FROM User', 'nb') === $nbUsers + 1);
hookCalls();

print(TµAnsi::bold("Controller: redirections and configuration\n"));
$response = $open->execResponse('/secret/page');
$sessionId = $open->getLoader()->session->getSessionId();
check('protected page: redirection to the login page', $response->getRedirection() === '/auth/login');
$result = ssoFlow($open, 'idp', oidcLogin(), null, $sessionId);
check('user redirected to the requested page after the login', $result['userId'] == $aliceId && rtrim((string)$result['redirect'], '/') === '/secret/page');
$_SERVER['HTTP_HOST'] = 'app.example.com:8443';
$_SERVER['HTTPS'] = 'on';
$host = new \Temma\Web\Test($appPath, "$appPath/etc/host.php");
check('no base URL: redirect URI built from the current host, in HTTPS', (urlParams($host->execResponse('/auth/sso/idp')->getRedirection())['redirect_uri'] ?? null) === 'https://app.example.com:8443/auth/callback/idp');
unset($_SERVER['HTTPS']);
check('no base URL, no HTTPS: redirect URI in HTTP', (urlParams($host->execResponse('/auth/sso/github')->getRedirection())['redirect_uri'] ?? null) === 'http://app.example.com:8443/auth/callback/github');
unset($_SERVER['HTTP_HOST']);
$custom = new \Temma\Web\Test($appPath, "$appPath/etc/custom.php");
$result = ssoFlow($custom, 'idp', oidcLogin(['sub' => 'user-custom', 'email' => 'bob@example.com']));
$rows = $db->queryAll('SELECT * FROM tIdentity');
check('custom table and field names: identity stored and user authenticated', $result['userId'] == $bobId && count($rows) == 1 && $rows[0]['prov'] === 'idp' &&
      $rows[0]['subj'] === 'user-custom' && $rows[0]['uid'] == $bobId && $rows[0]['mail'] === 'bob@example.com');
$result = ssoFlow($custom, 'idp', oidcLogin(['sub' => 'user-custom', 'email' => 'robert@example.com']));
$rows = $db->queryAll('SELECT * FROM tIdentity');
check('custom table and field names: known identity found, its email address updated', $result['userId'] == $bobId && count($rows) == 1 && $rows[0]['mail'] === 'robert@example.com');

/* ********** SECRETS ********** */
print(TµAnsi::bold("Secrets\n"));
$allLogs = implode("\n", $logs);
foreach (glob("$appPath/log/*") as $logFile)
	$allLogs .= "\n" . file_get_contents($logFile);
check('log messages were captured', str_contains($allLogs, 'SSO provider'));
foreach (['client secret' => CLIENT_SECRET, 'authorization code' => CODE, 'access token' => ACCESS_TOKEN, 'ID token' => '.ZmFrZS1zaWduYXR1cmU', 'PKCE verifier' => VERIFIER] as $label => $secret)
	check("the logs don't contain the $label", !str_contains($allLogs, $secret) && !str_contains($allLogs, urlencode($secret)));

/* ********** RESULT ********** */
print("\n");
if ($failed) {
	print(TµAnsi::color('red', "$failed test(s) failed out of $count.") . "\n");
	exit(1);
}
print(TµAnsi::color('green', "All tests passed ($count).") . "\n");

