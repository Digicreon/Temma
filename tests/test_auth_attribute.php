#!/usr/bin/php
<?php

/**
 * Validation script for the Auth attribute.
 * Builds a dummy application whose actions are protected by Auth attributes, and requests them with several users
 * (defined by a pre-plugin) and several configurations.
 * - apply(): an authorized user reaches the action; a refused user gets an application exception, or is redirected
 *   when a redirection URL is defined (by the attribute, a template variable or the configuration), the error and
 *   the requested URL being stored in session.
 * - isAuthorized(): gives the same answer as apply() for every combination of configuration, user and attribute,
 *   without throwing an exception, defining a redirection, writing in the session nor in the log.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;
use \Temma\Exceptions\Application as TµApplicationException;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
// the log messages are kept, to check the ones written by the attribute
$logs = [];
\Temma\Base\Log::addCallback(function($requestId, $message, $priority, $class) use (&$logs) {
	$logs[] = $message;
});

/* ********** DUMMY APPLICATION ********** */
$appPath = sys_get_temp_dir() . '/temma-auth-attribute-test-' . getmypid();
foreach (['controllers', 'etc', 'log', 'tmp/sessions', 'templates'] as $dir)
	mkdir("$appPath/$dir", 0755, true);
register_shutdown_function(function() use ($appPath) {
	exec('rm -rf ' . escapeshellarg($appPath));
});

// protected actions, with their attributes
$actions = [
	'plain'             => '#[Auth]',
	'anonymous'         => '#[Auth(authenticated: false)]',
	'anyAdmin'          => "#[Auth('admin', authenticated: null)]",
	'admin'             => "#[Auth('admin')]",
	'managers'          => "#[Auth(role: ['manager', 'writer'])]",
	'noRookie'          => "#[Auth('-rookie')]",
	'managerNoRookie'   => "#[Auth(['manager', '-rookie'])]",
	'noRookieManager'   => "#[Auth(['-rookie', 'manager'])]",
	'image'             => "#[Auth(service: 'image')]",
	'noVideo'           => "#[Auth(service: '-video')]",
	'noVideoImage'      => "#[Auth(service: ['-video', 'image'])]",
	'writerMedia'       => "#[Auth(role: 'writer', service: ['text', 'image'])]",
	'writerReviewer'    => "#[Auth('writer')]\n\t#[Auth('reviewer')]",
	'redirect'          => "#[Auth(redirect: '/login')]",
	'adminRedirect'     => "#[Auth('admin', redirect: '/unauthorized')]",
	'noRookieRedirect'  => "#[Auth(['-rookie', 'manager'], redirect: '/nope')]",
	'noVideoRedirect'   => "#[Auth(service: ['-video', 'image'], redirect: '/nope')]",
	'store'             => "#[Auth(storeUrl: true)]",
	'storeRedirect'     => "#[Auth(redirect: '/login', storeUrl: true)]",
	'redirectVariable'  => "#[Auth(redirectVar: 'loginUrl')]",
];
$code = "<?php\n\nuse \\Temma\\Attributes\\Auth;\n\nclass Target extends \\Temma\\Web\\Controller {\n";
foreach ($actions as $name => $attributes)
	$code .= "\t$attributes\n\tpublic function $name() {\n\t\t\$this['reached'] = true;\n\t}\n";
$code .= "}\n";
file_put_contents("$appPath/controllers/Target.php", $code);
// pre-plugin which defines the user (and the redirection URL) from the GET parameters
file_put_contents("$appPath/controllers/SetUser.php", <<<'EOT'
	<?php

	class SetUser extends \Temma\Web\Plugin {
		public function preplugin() {
			if (isset($_GET['user']))
				$this[($_GET['variable'] ?? 'currentUser')] = json_decode($_GET['user'], true);
			if (isset($_GET['loginUrl']))
				$this['loginUrl'] = $_GET['loginUrl'];
		}
	}

	EOT);
// controller which tells if an action of the Target controller is accessible, without executing it
file_put_contents("$appPath/controllers/Probe.php", <<<'EOT'
	<?php

	class Probe extends \Temma\Web\Controller {
		public function check(string $action) {
			$method = new \ReflectionMethod('Target', $action);
			$authorized = true;
			foreach ($method->getAttributes(\Temma\Attributes\Auth::class) as $attribute) {
				$instance = $attribute->newInstance();
				$instance->init($this->_loader);
				if (!$instance->isAuthorized())
					$authorized = false;
			}
			$this['authorized'] = $authorized;
		}
	}

	EOT);
// users
$users = [
	'nobody'         => null,
	'withoutId'      => ['roles' => ['admin' => true]],
	'basic'          => ['id' => 1],
	'admin'          => ['id' => 1, 'roles' => ['admin' => true]],
	'manager'        => ['id' => 1, 'roles' => ['manager' => true]],
	'rookie'         => ['id' => 1, 'roles' => ['rookie' => true]],
	'managerRookie'  => ['id' => 1, 'roles' => ['manager' => true, 'rookie' => true]],
	'writer'         => ['id' => 1, 'roles' => ['writer' => true]],
	'writerText'     => ['id' => 1, 'roles' => ['writer' => true], 'services' => ['text' => true]],
	'writerReviewer' => ['id' => 1, 'roles' => ['writer' => true, 'reviewer' => true]],
	'image'          => ['id' => 1, 'services' => ['image' => true]],
	'video'          => ['id' => 1, 'services' => ['video' => true]],
	'imageVideo'     => ['id' => 1, 'services' => ['image' => true, 'video' => true]],
	'notAnArray'     => 'someone',
];
// configurations
$sessions = [
	'enableSessions' => true,
	'dataSources'    => ['sess' => "file://$appPath/tmp/sessions"],
	'sessionSource'  => 'sess',
];
$configs = [
	'plain'             => ['application' => $sessions],
	'redirect'          => ['application' => $sessions, 'x-security' => ['redirect' => '/general']],
	'authRedirect'      => ['application' => $sessions, 'x-security' => ['redirect' => '/general', 'authRedirect' => '/specific']],
	'redirectNoSession' => ['application' => ['enableSessions' => false], 'x-security' => ['redirect' => '/general']],
	'authVariable'      => ['application' => $sessions, 'x-security' => ['authVariable' => 'me']],
];
foreach ($configs as $configName => $config) {
	$config['loglevels'] = 'NOTE';
	$config['plugins'] = ['_pre' => ['SetUser']];
	file_put_contents("$appPath/etc/temma-$configName.php", "<?php\n\nreturn " . var_export($config, true) . ";\n");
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
// executes a request with the given user, and returns an associative array:
// - result:  'ok' if the action was reached, 'redirect:<url>' if the user was redirected,
//            'application:<exception code>:<message>' if an application exception was thrown
// - session: session variables written by the attribute ('__authError', '__authErrorData', 'authRequestedUrl')
// - logs:    log messages written by the attribute about the user
// - data:    template variables
function request(string $url, ?string $user, string $config='plain', array $parameters=[]) : array {
	global $appPath, $users, $logs;
	if (isset($users[$user]))
		$parameters['user'] = json_encode($users[$user]);
	$logs = [];
	$answer = ['result' => null, 'session' => [], 'logs' => [], 'data' => null];
	try {
		$test = new \Temma\Web\Test($appPath, "$appPath/etc/temma-$config.php");
		$loader = $test->execLoader($url, 'GET', $parameters);
		$redirection = $loader->response->getRedirection();
		$answer['data'] = $loader->response->getData();
		$answer['result'] = $redirection ? "redirect:$redirection" : 'ok';
		$session = $loader->get('session', null, false);
		foreach (['__authError', '__authErrorData', 'authRequestedUrl'] as $key) {
			if ($session && $session[$key] !== null)
				$answer['session'][$key] = $session[$key];
		}
	} catch (TµApplicationException $e) {
		$answer['result'] = 'application:' . $e->getCode() . ':' . $e->getMessage();
	}
	foreach ($logs as $message) {
		if (str_contains($message, 'User '))
			$answer['logs'][] = $message;
	}
	return ($answer);
}
// requests a protected action, and returns its result
function access(string $action, ?string $user, string $config='plain', array $parameters=[]) : string {
	return (request("/target/$action", $user, $config, $parameters)['result']);
}
// tells if a protected action is accessible, with isAuthorized()
function isAuthorized(string $action, ?string $user, string $config='plain', array $parameters=[]) : ?bool {
	return (request("/probe/check/$action", $user, $config, $parameters)['data']['authorized'] ?? null);
}

/* ********** TESTS ********** */
$notAuthenticated = 'application:' . TµApplicationException::AUTHENTICATION . ':User is not authenticated.';
$authenticated = 'application:' . TµApplicationException::AUTHENTICATION . ':User is authenticated.';
$noRole = 'application:' . TµApplicationException::UNAUTHORIZED . ':User has no matching role.';
$noService = 'application:' . TµApplicationException::UNAUTHORIZED . ':User has no matching access.';
$forbiddenRole = 'application:' . TµApplicationException::UNAUTHORIZED . ":User has the forbidden role 'rookie'.";

print(TµAnsi::bold("apply(): authentication\n"));
check("authenticated user expected, no user: exception", access('plain', 'nobody') === $notAuthenticated);
check("authenticated user expected, user without identifier: exception", access('plain', 'withoutId') === $notAuthenticated);
check("authenticated user expected, user which is not an array: exception", access('plain', 'notAnArray') === $notAuthenticated);
check("authenticated user expected, authenticated user: access", access('plain', 'basic') === 'ok');
check("unauthenticated user expected, no user: access", access('anonymous', 'nobody') === 'ok');
check("unauthenticated user expected, authenticated user: exception", access('anonymous', 'basic') === $authenticated);
check("authentication not checked, role of a user without identifier: access", access('anyAdmin', 'withoutId') === 'ok');

print(TµAnsi::bold("apply(): roles and services\n"));
check("role: user with the role: access", access('admin', 'admin') === 'ok');
check("role: user with another role: exception", access('admin', 'manager') === $noRole);
check("role: user without role: exception", access('admin', 'basic') === $noRole);
check("list of roles: user with one of the roles: access", access('managers', 'writer') === 'ok');
check("list of roles: user with none of the roles: exception", access('managers', 'admin') === $noRole);
check("forbidden role then expected role: user with the expected role only: access", access('noRookieManager', 'manager') === 'ok');
check("forbidden role then expected role: user with both roles: exception", access('noRookieManager', 'managerRookie') === $forbiddenRole);
check("service: user with the service: access", access('image', 'image') === 'ok');
check("service: user without the service: exception", access('image', 'video') === $noService);
check("forbidden service then expected service: user with the expected service only: access", access('noVideoImage', 'image') === 'ok');
check("forbidden service then expected service: user with both services: exception",
      access('noVideoImage', 'imageVideo') === 'application:' . TµApplicationException::UNAUTHORIZED . ":User has access to the forbidden service 'video'.");
check("role and services: user with the role and one of the services: access", access('writerMedia', 'writerText') === 'ok');
check("role and services: user with the role only: exception", access('writerMedia', 'writer') === $noService);
check("two attributes: user who matches both: access", access('writerReviewer', 'writerReviewer') === 'ok');
check("two attributes: user who matches the first one only: exception", access('writerReviewer', 'writer') === $noRole);

print(TµAnsi::bold("apply(): redirection\n"));
$answer = request('/target/redirect', 'nobody');
check("redirection of the attribute: the user is redirected", $answer['result'] === 'redirect:/login');
check("redirection of the attribute: the error is stored in session", $answer['session'] === ['__authError' => 'not_authenticated']);
check("redirection of the attribute: authorized user: access", access('redirect', 'basic') === 'ok');
$answer = request('/target/noRookieRedirect', 'managerRookie');
check("forbidden role: the user is redirected", $answer['result'] === 'redirect:/nope');
check("forbidden role: the error and the role are stored in session",
      $answer['session'] === ['__authError' => 'forbidden_role', '__authErrorData' => 'rookie']);
$answer = request('/target/noVideoRedirect', 'imageVideo');
check("forbidden service: the error and the service are stored in session",
      $answer['session'] === ['__authError' => 'forbidden_service', '__authErrorData' => 'video']);
check("missing role: the error is stored in session",
      request('/target/adminRedirect', 'basic')['session'] === ['__authError' => 'no_role']);
$answer = request('/target/storeRedirect', 'nobody');
check("'storeUrl' parameter: the requested URL is stored in session",
      $answer['session'] === ['__authError' => 'not_authenticated', 'authRequestedUrl' => '/target/storeRedirect']);
check("'storeUrl' parameter without redirection URL: exception", access('store', 'nobody') === $notAuthenticated);
check("redirection given by a template variable", access('redirectVariable', 'nobody', 'plain', ['loginUrl' => '/from-variable']) === 'redirect:/from-variable');
check("redirection variable not defined, no other redirection: exception", access('redirectVariable', 'nobody') === $notAuthenticated);
check("general redirection of the configuration", access('plain', 'nobody', 'redirect') === 'redirect:/general');
check("authentication redirection of the configuration, preferred to the general one", access('plain', 'nobody', 'authRedirect') === 'redirect:/specific');
check("redirection of the attribute, preferred to the configuration", access('redirect', 'nobody', 'authRedirect') === 'redirect:/login');
check("redirection given by a template variable, preferred to the configuration",
      access('redirectVariable', 'nobody', 'authRedirect', ['loginUrl' => '/from-variable']) === 'redirect:/from-variable');
$answer = request('/target/storeRedirect', 'nobody', 'redirectNoSession');
check("sessions disabled: the user is redirected, nothing is stored", $answer['result'] === 'redirect:/login' && $answer['session'] === []);

print(TµAnsi::bold("apply(): log and configuration\n"));
$answer = request('/target/plain', 'nobody');
check("a refusal is written in the log", count($answer['logs']) == 1 && str_contains($answer['logs'][0], 'User is not authenticated'));
check("the log message tells that it comes from apply()", str_contains(($answer['logs'][0] ?? ''), 'Auth->apply()'));
check("an access is not written in the log", request('/target/plain', 'basic')['logs'] === []);
check("'authVariable' configuration: user defined in the configured variable: access",
      access('plain', 'basic', 'authVariable', ['variable' => 'me']) === 'ok');
check("'authVariable' configuration: user defined in the default variable: exception", access('plain', 'basic', 'authVariable') === $notAuthenticated);

print(TµAnsi::bold("isAuthorized()\n"));
check("authenticated user expected, no user: false", isAuthorized('plain', 'nobody') === false);
check("authenticated user expected, authenticated user: true", isAuthorized('plain', 'basic') === true);
check("unauthenticated user expected, authenticated user: false", isAuthorized('anonymous', 'basic') === false);
check("role: user with another role: false", isAuthorized('admin', 'manager') === false);
check("forbidden role: user with the forbidden role: false", isAuthorized('noRookieManager', 'managerRookie') === false);
check("service: user with the service: true", isAuthorized('image', 'image') === true);
check("two attributes: user who matches the first one only: false", isAuthorized('writerReviewer', 'writer') === false);
check("'authVariable' configuration: user defined in the configured variable: true",
      isAuthorized('plain', 'basic', 'authVariable', ['variable' => 'me']) === true);
$answer = request('/probe/check/storeRedirect', 'nobody', 'authRedirect');
check("refused user with a redirection URL: false, without redirection", ($answer['data']['authorized'] ?? null) === false && $answer['result'] === 'ok');
check("refused user: nothing is written in session", $answer['session'] === []);
check("refused user: nothing is written in the log", $answer['logs'] === []);

print(TµAnsi::bold("isAuthorized() and apply() give the same answer\n"));
foreach (array_keys($configs) as $configName) {
	$different = [];
	$sideEffects = [];
	foreach (array_keys($users) as $userName) {
		foreach (array_keys($actions) as $action) {
			$parameters = ($configName == 'authVariable') ? ['variable' => 'me'] : [];
			$reached = (access($action, $userName, $configName, $parameters) === 'ok');
			$answer = request("/probe/check/$action", $userName, $configName, $parameters);
			if (($answer['data']['authorized'] ?? null) !== $reached)
				$different[] = "$userName/$action";
			if ($answer['result'] !== 'ok' || $answer['session'] || $answer['logs'])
				$sideEffects[] = "$userName/$action";
		}
	}
	$total = count($users) * count($actions);
	check("configuration '$configName': same answer for the $total combinations of user and attribute" .
	      ($different ? (' (different: ' . implode(', ', $different) . ')') : ''), !$different);
	check("configuration '$configName': isAuthorized() has no side effect" .
	      ($sideEffects ? (' (side effects: ' . implode(', ', $sideEffects) . ')') : ''), !$sideEffects);
}

// summary
print("\n");
if ($failed) {
	print(TµAnsi::color('red', "$failed test(s) failed out of $count.") . "\n");
	exit(1);
}
print(TµAnsi::color('green', "All tests passed ($count).") . "\n");

