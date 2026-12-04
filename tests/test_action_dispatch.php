#!/usr/bin/php
<?php

/**
 * Validation script for the action dispatch of controllers.
 * Builds a dummy application and checks which methods are callable as actions through the URL:
 * - public methods declared by the application are callable;
 * - framework helpers (_redirect(), _view(), _httpCode(), _subProcess()...), magic methods (__sleep()...), plugin
 *   methods (whatever their case), methods declared by the framework's base classes (offsetSet()...) and protected
 *   methods are not (no open redirect through "/controller/_redirect/<url>");
 * - the root action, the default action (__call) and the proxy action (__proxy) keep working;
 * - errors raised by an action give a 500 error, HTTP and application exceptions are not converted, and URL
 *   parameters which don't match the action's signature give a 404 error (also through a nested sub-process, and for
 *   unknown named parameters, named parameters which overwrite positional ones, or missing parameters when named
 *   parameters are given);
 * - the message of the HTTP and application exceptions thrown by the controllers is prefixed with the names of the
 *   controller and of the method (they are logged by the bootloader); log levels: NOTE for the client errors detected
 *   by the framework, ERROR for the other errors;
 * - log levels of the bootloader (NOTE for the client errors, ERROR for the other errors);
 * - action names whose case differs from the method name are refused (404, NOTE);
 * - classes which are not controllers, and abstract controllers, are refused (404, NOTE);
 * - KebabCaseUrl plugin: kebab case names converted (also with digits and dashes, and the namespaced controller set by
 *   the Api plugin), camel case names and names which are not in canonical kebab case refused (dash at the beginning or
 *   at the end, double dash, dash followed by a digit, underscore, non-ASCII character, also after the namespace set by
 *   the Api plugin), no
 *   deprecation without action, template variables updated with the converted names; with the Language plugin, a URL
 *   without language is redirected (a pre-plugin which returns EXEC_HALT goes straight to the response, the
 *   controller is not checked);
 * - pre-plugins specific to a controller or an action: listed with the names rewritten by the global pre-plugins
 *   (KebabCaseUrl, Language, Api), also when a controller-specific pre-plugin restarts the pre-plugins; keys of the
 *   configuration given as object names (with or without leading backslash, also for the default controller and for
 *   the inverse keys);
 * - Referer attribute: the regular expressions (domainRegex, urlRegex, pathRegex) refuse the referers which don't match;
 * - attributes without session (sessions disabled): no warning; a note when an attribute would store a value in the
 *   session;
 * - all the chunks of the URL are url-decoded ('+' characters are spaces) and not trimmed: controller and action
 *   names with spaces or '+' characters around them don't lead to the same controller or action, the data given in
 *   the first two chunks (default action, proxy action) and the parameters keep their spaces;
 * - URLs with dot segments ("." or "..", also URL-encoded, also between encoded slashes) are refused (404, NOTE): the
 *   web server resolves them before applying its rules;
 * - Test::execResponse() and execLoader() return on a redirection (the script is not stopped);
 * - controller and action names containing control characters are refused (404, NOTE log without line feed), also
 *   when the Language plugin shifts the URL;
 * - controller and action names containing a namespace are refused on the URL (a URL like "/%5CTemma%5CCli%5CUser/..."
 *   gives a 404 error), also when the Language plugin shifts the URL; the Api plugin refuses a namespaced controller
 *   name, or a name starting with an upper-case character; a namespaced controller set by the code keeps working
 *   after a reboot;
 * - default controller given without namespace: the default namespace is added;
 * - the configuration adds the controllers directory to the include paths, except for the command-line
 *   executions; a single include path given as a string is used.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
\Temma\Base\Log::disable();

/* ********** DUMMY APPLICATION ********** */
$appPath = sys_get_temp_dir() . '/temma-action-dispatch-test-' . getmypid();
foreach (['controllers', 'etc', 'log', 'tmp', 'templates'] as $dir)
	mkdir("$appPath/$dir", 0755, true);
register_shutdown_function(function() use ($appPath) {
	exec('rm -rf ' . escapeshellarg($appPath));
});

$classes = [
	// plugin placed in the controllers directory (its plugin methods are not actions)
	'Pluginctrl' => <<<'EOT'
		class Pluginctrl extends \Temma\Web\Plugin {
			public function preplugin() { $this['trace'] = 'preplugin'; }
		}
		EOT,
	// plugin placed in the controllers directory, with a proxy action (the framework refuses the plugin methods
	// before the proxy action is called)
	'Pluginproxy' => <<<'EOT'
		class Pluginproxy extends \Temma\Web\Plugin {
			public function preplugin() { $this['trace'] = 'preplugin'; }
			public function __proxy($action, $params) { $this['trace'] = "proxy:$action"; }
		}
		EOT,
	// regular controller: root action, a public action, a protected method
	'Direct' => <<<'EOT'
		class Direct extends \Temma\Web\Controller {
			public function __invoke() { $this['trace'] = 'root'; }
			public function hello() { $this['trace'] = 'hello'; }
			public function say(string $text) { $this['trace'] = "say:[$text]"; }
			public function sub() { $this->_subProcess('Direct'); }
			public function unavailable() { $this->_httpError(503); }
			protected function internal() { $this['trace'] = 'internal'; }
		}
		EOT,
	// controller with a default action
	'Fallback' => <<<'EOT'
		class Fallback extends \Temma\Web\Controller {
			public function __call($name, $args) { $this['trace'] = "call:$name"; }
		}
		EOT,
	// controller with a proxy action
	'Proxied' => <<<'EOT'
		class Proxied extends \Temma\Web\Controller {
			public function __proxy($action, $params) { $this['trace'] = "proxy:$action"; }
		}
		EOT,
	// controller without root action nor default action
	'Norooted' => <<<'EOT'
		class Norooted extends \Temma\Web\Controller {
			public function hello() { $this['trace'] = 'hello'; }
		}
		EOT,
	// controller whose actions raise errors
	'Failing' => <<<'EOT'
		class Failing extends \Temma\Web\Controller {
			public function show(int $id) { $this['trace'] = "show:$id"; }
			public function pair(int $first, int $second) { $this['trace'] = "pair:$first:$second"; }
			public function internalMissing() {
				// error raised inside the action, with the message of a missing parameter (not a client error)
				$function = fn(int $first, int $second) => $first;
				$function(...['second' => 1]);
			}
			public function internalNamed() {
				// error raised inside the action, with the message of an unknown named parameter (not a client error)
				$function = fn(int $value) => $value;
				$function(...['other' => 1]);
			}
			public function named(string $kind) {
				// named parameters given to an action, like the options of the command line
				$parameters = ($kind == 'unknown') ? ['ident' => 12] :
				              (($kind == 'overwrite') ? [12, 'id' => 13] :
				               (($kind == 'missing') ? ['second' => 2] : ['id' => 12]));
				try {
					$this->_subProcess('Failing', (($kind == 'missing') ? 'pair' : 'show'), $parameters);
				} catch (\Temma\Exceptions\Http $e) {
					$this['trace'] = 'http:' . $e->getCode();
				}
			}
			public function database() {
				throw new \Temma\Exceptions\Database('SQL error.', \Temma\Exceptions\Database::QUERY);
			}
			public function forbidden() {
				throw new \Temma\Exceptions\Http('Forbidden.', 403);
			}
			public function gone() {
				throw new \Temma\Exceptions\Http('Gone.', 410);
			}
			public function unauthorized() {
				throw new \Temma\Exceptions\Application('Unauthorized.', \Temma\Exceptions\Application::UNAUTHORIZED);
			}
			public function badRequest() {
				throw new \Temma\Exceptions\Application('Bad request.', \Temma\Exceptions\Application::API);
			}
			public function internalType() { strlen([]); }
			public function internalCount() { $this->helper(); }
			public function helper(int $a) { }
			public function nestedType() { $this->_subProcess('Failing', 'show', ['abc']); }
			public function nestedCount() { $this->_subProcess('Failing', 'show', []); }
			public function nestedOk() { $this->_subProcess('Failing', 'show', ['7']); }
			public function nestedGone() { $this->_subProcess('Failing', 'gone', []); }
		}
		EOT,
	// controller which changes the controller to a namespaced one and reboots the processing
	'Rebooter' => <<<'EOT'
		class Rebooter extends \Temma\Web\Controller {
			public function go() {
				$this->_request->setController('\NsCtrl\Target');
				$this->_request->setAction('hello');
				return (self::EXEC_REBOOT);
			}
		}
		EOT,
	// abstract controller (base class of other controllers)
	'Basectrl' => <<<'EOT'
		abstract class Basectrl extends \Temma\Web\Controller {
			public function hello() { $this['trace'] = 'hello'; }
		}
		EOT,
	// pre-plugin which refuses the access (configured for a controller or an action)
	'Guardplugin' => <<<'EOT'
		class Guardplugin extends \Temma\Web\Plugin {
			public function preplugin() { throw new \Temma\Exceptions\Http('Guarded.', 403); }
		}
		EOT,
	// controller with a kebab case name (KebabCaseUrl plugin)
	'MyCtrl' => <<<'EOT'
		class MyCtrl extends \Temma\Web\Controller {
			public function someAction() { $this['trace'] = 'someAction'; }
			public function hello() { $this['trace'] = 'hello'; }
			public function show2fa() { $this['trace'] = 'show2fa'; }
			public function tab2Edit() { $this['trace'] = 'tab2Edit'; }
			public function showStats() { $this['trace'] = 'showStats'; }
			public function userInfo() { $this['trace'] = 'userInfo'; }
			public function showVars() { $this['trace'] = $this['CONTROLLER'] . '/' . $this['ACTION']; }
		}
		EOT,
	// controller with a camel case name (non-ASCII check of the KebabCaseUrl plugin on the controller name)
	'ShowStats' => <<<'EOT'
		class ShowStats extends \Temma\Web\Controller {
			public function hello() { $this['trace'] = 'stats-hello'; }
		}
		EOT,
	// controller which redirects
	'Redirector' => <<<'EOT'
		class Redirector extends \Temma\Web\Controller {
			public function go() { $this->_redirect('/target'); }
		}
		EOT,
	// pre-plugin which replaces the controller by "direct" and the action by "hello", then restarts the pre-plugins
	'Restarter' => <<<'EOT'
		class Restarter extends \Temma\Web\Plugin {
			public function preplugin() {
				$this->_request->setController('direct');
				$this->_request->setAction('hello');
				return (self::EXEC_RESTART);
			}
		}
		EOT,
	// controller whose actions check the HTTP referer with regular expressions
	'Refctrl' => <<<'EOT'
		class Refctrl extends \Temma\Web\Controller {
			#[\Temma\Attributes\Referer(domainRegex: '/^www\.example\.com$/')]
			public function domain() { $this['trace'] = 'domain'; }
			#[\Temma\Attributes\Referer(urlRegex: '/^https:\/\/www\.example\.com\//')]
			public function url() { $this['trace'] = 'url'; }
			#[\Temma\Attributes\Referer(pathRegex: '/^\/form\//')]
			public function path() { $this['trace'] = 'path'; }
		}
		EOT,
	// controller whose actions have attributes (the sessions are disabled)
	'Attrctrl' => <<<'EOT'
		class Attrctrl extends \Temma\Web\Controller {
			#[\Temma\Attributes\Methods\Get]
			public function show() { $this['trace'] = 'show'; }
			#[\Temma\Attributes\Auth(redirect: '/login', storeUrl: true)]
			public function restricted() { $this['trace'] = 'restricted'; }
		}
		EOT,
	// controller whose init method throws an HTTP exception
	'Guarded' => <<<'EOT'
		class Guarded extends \Temma\Web\Controller {
			public function __wakeup() { throw new \Temma\Exceptions\Http('Unauthorized.', 401); }
			public function hello() { $this['trace'] = 'hello'; }
		}
		EOT,
];
foreach ($classes as $name => $code)
	file_put_contents("$appPath/controllers/$name.php", "<?php\n\n$code\n");
// namespaced controller (reachable only through the code, the configuration or a route)
mkdir("$appPath/controllers/NsCtrl");
file_put_contents("$appPath/controllers/NsCtrl/Target.php", "<?php\n\nnamespace NsCtrl;\n\n" .
                  "class Target extends \\Temma\\Web\\Controller {\n\tpublic function hello() { \$this['trace'] = 'target'; }\n}\n");
// API controllers (version namespace), reachable through the Api plugin
mkdir("$appPath/controllers/v1/Admin", 0777, true);
file_put_contents("$appPath/controllers/v1/User.php", "<?php\n\nnamespace v1;\n\n" .
                  "class User extends \\Temma\\Web\\Controller {\n\tpublic function list() { \$this['trace'] = 'api-user'; }\n}\n");
file_put_contents("$appPath/controllers/v1/MyThing.php", "<?php\n\nnamespace v1;\n\n" .
                  "class MyThing extends \\Temma\\Web\\Controller {\n\tpublic function someAction() { \$this['trace'] = 'api-mything'; }\n" .
                  "\tpublic function showVars() { \$this['trace'] = \$this['CONTROLLER'] . '/' . \$this['ACTION']; }\n}\n");
file_put_contents("$appPath/controllers/MyThing.php", "<?php\n\n" .
                  "class MyThing extends \\Temma\\Web\\Controller {\n\tpublic function someAction() { \$this['trace'] = 'web-mything'; }\n}\n");
mkdir("$appPath/controllers/v1/sub");
file_put_contents("$appPath/controllers/v1/sub/Thing.php", "<?php\n\nnamespace v1\\sub;\n\n" .
                  "class Thing extends \\Temma\\Web\\Controller {\n\tpublic function list() { \$this['trace'] = 'api-sub'; }\n}\n");
file_put_contents("$appPath/controllers/v1/Admin/Secret.php", "<?php\n\nnamespace v1\\Admin;\n\n" .
                  "class Secret extends \\Temma\\Web\\Controller {\n\tpublic function list() { \$this['trace'] = 'api-secret'; }\n}\n");
// configuration with the Language and Api plugins (the Language plugin shifts the URL, then the Api plugin uses the
// version as namespace of the controller)
file_put_contents("$appPath/etc/temma-api.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
			'dataSources'    => ['db' => 'sqlite::memory:'],
		],
		'loglevels' => 'CRIT',
		'plugins'   => [
			'_pre' => ['\Temma\Plugins\Language', '\Temma\Plugins\Api'],
		],
		'x-language' => [
			'default'             => 'fr',
			'supported'           => ['fr', 'en'],
			'readTranslationFile' => false,
		],
	];
	EOT);
// configuration with the Language and Api plugins, which writes all the log messages
file_put_contents("$appPath/etc/temma-api-logs.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
			'dataSources'    => ['db' => 'sqlite::memory:'],
		],
		'loglevels' => 'DEBUG',
		'plugins'   => [
			'_pre' => ['\Temma\Plugins\Language', '\Temma\Plugins\Api'],
		],
		'x-language' => [
			'default'             => 'fr',
			'supported'           => ['fr', 'en'],
			'readTranslationFile' => false,
		],
	];
	EOT);
// configuration with the Language plugin (the first URL chunk is the language, the other chunks are shifted)
file_put_contents("$appPath/etc/temma-language.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
		],
		'loglevels' => 'CRIT',
		'plugins'   => [
			'_pre' => ['\Temma\Plugins\Language'],
		],
		'x-language' => [
			'default'             => 'fr',
			'supported'           => ['fr', 'en'],
			'readTranslationFile' => false,
		],
	];
	EOT);

// configuration with a route to a command-line controller of the framework
file_put_contents("$appPath/etc/temma-cli-route.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
		],
		'loglevels' => 'CRIT',
		'routes'    => [
			'users' => '\Temma\Cli\User',
		],
	];
	EOT);
// configuration with the KebabCaseUrl plugin
file_put_contents("$appPath/etc/temma-kebab.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
		],
		'loglevels' => 'CRIT',
		'plugins'   => [
			'_pre'   => ['\Temma\Plugins\KebabCaseUrl'],
			'myCtrl' => [
				'hello' => ['_pre' => ['Guardplugin']],
			],
		],
	];
	EOT);
// configuration with the Api and KebabCaseUrl plugins (the KebabCaseUrl plugin converts the names set by the Api plugin)
file_put_contents("$appPath/etc/temma-api-kebab.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
			'dataSources'    => ['db' => 'sqlite::memory:'],
		],
		'loglevels' => 'CRIT',
		'plugins'   => [
			'_pre' => ['\Temma\Plugins\Api', '\Temma\Plugins\KebabCaseUrl'],
		],
	];
	EOT);
// configuration with pre-plugins specific to controllers, whose keys are object names (with or without leading
// backslash), and a default controller
file_put_contents("$appPath/etc/temma-plugin-keys.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions'    => false,
			'defaultController' => 'Fallback',
		],
		'loglevels' => 'CRIT',
		'plugins'   => [
			'Direct'    => ['_pre' => ['Guardplugin']],
			'\Fallback' => [
				'secret' => ['_pre' => ['Guardplugin']],
			],
		],
	];
	EOT);
// configuration with a pre-plugin specific to all the controllers except one (object name as key)
file_put_contents("$appPath/etc/temma-plugin-inverse.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
		],
		'loglevels' => 'CRIT',
		'plugins'   => [
			'-Direct' => ['_pre' => ['Guardplugin']],
		],
	];
	EOT);
// configuration with the Language and KebabCaseUrl plugins
file_put_contents("$appPath/etc/temma-language-kebab.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
		],
		'loglevels' => 'CRIT',
		'plugins'   => [
			'_pre' => ['\Temma\Plugins\Language', '\Temma\Plugins\KebabCaseUrl'],
		],
		'x-language' => [
			'default'             => 'fr',
			'supported'           => ['fr', 'en'],
			'readTranslationFile' => false,
		],
	];
	EOT);
// configuration with the Router plugin and a route whose variable is the second chunk of the URL
file_put_contents("$appPath/etc/temma-router.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
		],
		'loglevels' => 'CRIT',
		'plugins'   => [
			'_pre' => ['\Temma\Plugins\Router'],
		],
		'x-router' => [
			'GET:/tag/[name:string]' => '\Direct::say($name)',
		],
	];
	EOT);
// configuration with a default namespace and a default controller given without namespace
file_put_contents("$appPath/etc/temma-default-namespace.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions'    => false,
			'defaultNamespace'  => '\NsCtrl',
			'defaultController' => 'Target',
		],
		'loglevels' => 'CRIT',
	];
	EOT);
// configuration with a controller-specific pre-plugin which restarts the pre-plugins after changing the controller
file_put_contents("$appPath/etc/temma-restart.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
		],
		'loglevels' => 'CRIT',
		'plugins'   => [
			'fallback' => ['_pre' => ['Restarter']],
			'direct'   => ['_pre' => ['Guardplugin']],
		],
	];
	EOT);
// configuration with the KebabCaseUrl plugin, which writes all the log messages
file_put_contents("$appPath/etc/temma-kebab-logs.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
		],
		'loglevels' => 'DEBUG',
		'plugins'   => [
			'_pre' => ['\Temma\Plugins\KebabCaseUrl'],
		],
	];
	EOT);
// configuration with the Language and Api plugins, and a pre-plugin specific to an API action
file_put_contents("$appPath/etc/temma-api-guard.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
			'dataSources'    => ['db' => 'sqlite::memory:'],
		],
		'loglevels' => 'CRIT',
		'plugins'   => [
			'_pre'      => ['\Temma\Plugins\Language', '\Temma\Plugins\Api'],
			'\v1\User' => [
				'list' => ['_pre' => ['Guardplugin']],
			],
		],
		'x-language' => [
			'default'             => 'fr',
			'supported'           => ['fr', 'en'],
			'readTranslationFile' => false,
		],
	];
	EOT);
// configuration with the Language plugin and pre-plugins specific to a controller and to an action
file_put_contents("$appPath/etc/temma-language-guard.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
		],
		'loglevels' => 'CRIT',
		'plugins'   => [
			'_pre'     => ['\Temma\Plugins\Language'],
			'direct'   => ['_pre' => ['Guardplugin']],
			'fallback' => [
				'secret' => ['_pre' => ['Guardplugin']],
			],
		],
		'x-language' => [
			'default'             => 'fr',
			'supported'           => ['fr', 'en'],
			'readTranslationFile' => false,
		],
	];
	EOT);
// configuration which writes all the log messages
file_put_contents("$appPath/etc/temma-logs.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
		],
		'loglevels' => 'DEBUG',
	];
	EOT);
file_put_contents("$appPath/etc/temma.php", <<<'EOT'
	<?php

	return [
		'application' => [
			'enableSessions' => false,
		],
		'loglevels' => 'CRIT',
	];
	EOT);

/* ********** TEST MICRO-FRAMEWORK ********** */
$count = 0;
$failed = 0;
// the script must reach its end (a call to exit() in the tested code would stop it silently)
$scriptEnded = false;
register_shutdown_function(function() {
	global $scriptEnded;
	if (!$scriptEnded) {
		print(TµAnsi::color('red', "The script was stopped before its end.\n"));
		// (the exit code is set after the other shutdown functions, which remove the temporary directories)
		register_shutdown_function(function() {
			exit(1);
		});
	}
});
function check(string $label, bool $ok) : void {
	global $count, $failed;
	$count++;
	if (!$ok)
		$failed++;
	print(TµAnsi::faint(sprintf('%02d', $count)) . ' ' .
	      TµAnsi::color(($ok ? 'green' : 'red'), ($ok ? 'OK' : 'KO')) . ' ' .
	      "$label\n");
}
// executes a request and returns the produced trace, or "http:<code>" if an HTTP exception was thrown,
// or "app:<code>" if an application exception was thrown
function trace(string $url, string $configFile='temma.php') : ?string {
	global $appPath;
	$test = new \Temma\Web\Test($appPath, "$appPath/etc/$configFile");
	try {
		$test->execData($url);
	} catch (\Temma\Exceptions\Http $e) {
		while (ob_get_level())
			ob_end_clean();
		return ('http:' . $e->getCode());
	} catch (\Temma\Exceptions\Application $e) {
		while (ob_get_level())
			ob_end_clean();
		return ('app:' . $e->getCode());
	}
	return ($test->getLoader()->response['trace']);
}

// executes a request and returns the redirection URL, or "http:<code>" if an HTTP exception was thrown, or null
function redirection(string $url, string $configFile='temma.php') : ?string {
	global $appPath;
	$test = new \Temma\Web\Test($appPath, "$appPath/etc/$configFile");
	$_SERVER['REQUEST_URI'] = $url;
	try {
		$result = $test->execData($url);
	} catch (\Temma\Exceptions\Http $e) {
		while (ob_get_level())
			ob_end_clean();
		return ('http:' . $e->getCode());
	} finally {
		unset($_SERVER['REQUEST_URI']);
	}
	return (is_string($result) ? $result : null);
}
// executes a request and returns the message (or the file and the line) of the thrown HTTP or application exception
function exceptionMessage(string $url, bool $file=false, string $configFile='temma.php') : ?string {
	global $appPath;
	$test = new \Temma\Web\Test($appPath, "$appPath/etc/$configFile");
	try {
		$test->execData($url);
	} catch (\Temma\Exceptions\Http|\Temma\Exceptions\Application $e) {
		while (ob_get_level())
			ob_end_clean();
		return ($file ? ($e->getFile() . ':' . $e->getLine()) : $e->getMessage());
	}
	return (null);
}
// executes a request and returns the log messages of the given level (of the 'Temma/Web' class, or of all the classes)
$capturedLogs = null;
\Temma\Base\Log::addCallback(function($traceId, $message, $level, $class) {
	global $capturedLogs;
	if (is_array($capturedLogs))
		$capturedLogs[] = ['level' => $level, 'class' => $class, 'message' => $message];
});
\Temma\Base\Log::disable();
function logs(string $url, string $level, bool $allClasses=false, string $configFile='temma-logs.php') : array {
	global $capturedLogs;
	$capturedLogs = [];
	\Temma\Base\Log::enable();
	try {
		trace($url, $configFile);
	} finally {
		\Temma\Base\Log::disable();
	}
	$result = array_values(array_filter($capturedLogs, fn($log) => (($log['level'] === $level) && ($allClasses || ($log['class'] === 'Temma/Web')))));
	$capturedLogs = null;
	return ($result);
}

/* ********** TESTS ********** */
print(TµAnsi::bold("Callable actions\n"));
check("public action declared by the application", trace('/direct/hello') === 'hello');
check("root action (__invoke) when no action is given", trace('/direct') === 'root');
check("root action through a sub-process without action name", trace('/direct/sub') === 'root');
check("default action (__call) handles unknown actions", trace('/fallback/anything') === 'call:anything');
check("default action (__call) handles the root action", trace('/fallback') === 'call:__invoke');
check("proxy action (__proxy) receives the raw action name", trace('/proxied/anything') === 'proxy:anything');

print("\n" . TµAnsi::bold("Framework methods are not actions\n"));
check("plugin method called as an action gives a 404", trace('/pluginctrl/preplugin') === 'http:404');
check("plugin method called as an action with another case gives a 404",
      (trace('/pluginctrl/prePlugin') === 'http:404') && (trace('/pluginctrl/pREPLUGIN') === 'http:404') &&
      (trace('/pluginctrl/postPlugin') === 'http:404') && (trace('/pluginctrl/Plugin') === 'http:404'));
check("plugin method called as an action with another case gives a 404, also with a proxy action",
      (trace('/pluginproxy/prePlugin') === 'http:404') && (trace('/pluginproxy/other') === 'proxy:other'));
check("_httpCode() is not callable", trace('/direct/_httpCode/201') === 'http:404');
check("_redirect() is not callable (open redirect)", trace('/direct/_redirect/https:%2F%2Fevil.example') === 'http:404');
check("_view() is not callable", trace('/direct/_view/Foo') === 'http:404');
check("_subProcess() is not callable", trace('/direct/_subProcess/Direct/hello') === 'http:404');
check("_loadDao() is not callable", trace('/direct/_loadDao') === 'http:404');
check("__sleep() is not callable", trace('/direct/__sleep') === 'http:404');
check("__wakeup() is not callable", trace('/direct/__wakeup') === 'http:404');
check("offsetSet() (declared by the framework) is not callable", trace('/direct/offsetSet/foo/bar') === 'http:404');
check("offsetGet() (declared by the framework) is not callable", trace('/direct/offsetGet/foo') === 'http:404');
check("offsetSet() is not callable even with a default action", trace('/fallback/offsetSet/foo/bar') === 'http:404');
check("underscore-prefixed names don't reach the default action", trace('/fallback/_anything') === 'http:404');

print("\n" . TµAnsi::bold("Other rejected actions\n"));
check("protected method declared by the application", trace('/direct/internal') === 'http:404');
check("action starting with an upper-case letter", trace('/direct/Hello') === 'http:404');
check("unknown action without default action", trace('/direct/unknown') === 'http:404');
check("root action without __invoke() nor __call()", trace('/norooted') === 'http:404');

print("\n" . TµAnsi::bold("Errors raised by actions\n"));
check("action with a typed parameter", trace('/failing/show/12') === 'show:12');
check("parameter of the wrong type gives a 404", trace('/failing/show/abc') === 'http:404');
check("missing parameter gives a 404", trace('/failing/show') === 'http:404');
check("database exception gives a 500", trace('/failing/database') === 'http:500');
check("HTTP exception keeps its code", trace('/failing/forbidden') === 'http:403');
check("type error inside the action gives a 500", trace('/failing/internalType') === 'http:500');
check("argument count error inside the action gives a 500", trace('/failing/internalCount') === 'http:500');
check("nested sub-process with valid parameters", trace('/failing/nestedOk') === 'show:7');
check("nested sub-process with a parameter of the wrong type gives a 404", trace('/failing/nestedType') === 'http:404');
check("nested sub-process with a missing parameter gives a 404", trace('/failing/nestedCount') === 'http:404');
check("HTTP exception thrown by __wakeup() keeps its code", trace('/guarded/hello') === 'http:401');
check("HTTP exception with a code 410 keeps its code", trace('/failing/gone') === 'http:410');
check("application exception is not converted to a 500 error", trace('/failing/unauthorized') === 'app:' . \Temma\Exceptions\Application::UNAUTHORIZED);

print("\n" . TµAnsi::bold("Names with control characters are refused (no forged line in the logs)\n"));
check("action name with a line feed", trace('/direct/hel%0Alo') === 'http:404');
check("action name with an escape character, handled by __call() or __proxy()",
      (trace('/fallback/any%1Bthing') === 'http:404') && (trace('/proxied/any%0Athing') === 'http:404'));
check("controller name with a line feed (refused by the framework, NOTE log)",
      (trace('/dir%0Aect/hello') === 'http:404') &&
      (bool)array_filter(logs('/dir%0Aect/hello', 'NOTE'), fn($log) => str_contains($log['message'], 'control characters are not allowed')));
check("action name with a line feed, shifted by the Language plugin (no line feed in the exception message)",
      (trace('/fr/direct/hel%0Alo', 'temma-language.php') === 'http:404') &&
      !str_contains((string)exceptionMessage('/fr/direct/hel%0Alo', false, 'temma-language.php'), "\n"));
$refusalLogs = array_merge(logs('/direct/hel%0Alo', 'NOTE'), logs('/fallback/any%0Athing', 'NOTE'), logs('/dir%0Aect/hello', 'NOTE'));
check("the refusals are logged at NOTE level, without line feed",
      $refusalLogs && !array_filter($refusalLogs, fn($log) => str_contains($log['message'], "\n")));

print("\n" . TµAnsi::bold("Log levels of the bootloader\n"));
// second application, which writes all the log messages (same controllers), whose entry point runs the real bootloader
// and prints the levels of the 'Temma/Web' log messages
$bootPath = "$appPath-boot";
foreach (['etc', 'log', 'tmp', 'www'] as $dir)
	mkdir("$bootPath/$dir", 0755, true);
symlink("$appPath/controllers", "$bootPath/controllers");
register_shutdown_function(function() use ($bootPath) {
	exec('rm -rf ' . escapeshellarg($bootPath));
});
file_put_contents("$bootPath/etc/temma.php", "<?php return ['application' => ['enableSessions' => false], 'loglevels' => 'DEBUG'];");
file_put_contents("$bootPath/www/index.php", '<?php
	require_once(' . var_export(__DIR__ . '/../lib/Temma/Base/Autoload.php', true) . ');
	\Temma\Base\Autoload::autoload(' . var_export(__DIR__ . '/../lib', true) . ');
	$_SERVER["REQUEST_URI"] = $argv[1];
	$_SERVER["SCRIPT_FILENAME"] = __FILE__;
	$_SERVER["SCRIPT_NAME"] = "/index.php";
	$_SERVER["REQUEST_METHOD"] = "GET";
	\Temma\Base\Log::addCallback(function($traceId, $message, $level, $class) {
		if ($class === "Temma/Web")
			fwrite(STDERR, "$level\n");
	});
	\Temma\Web\Bootloader::bootloader();
');
// executes a request with the bootloader and returns the levels of the log messages
function bootLevels(string $url) : array {
	global $bootPath;
	$process = proc_open(['php', "$bootPath/www/index.php", $url], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['pipe', 'w']], $pipes);
	$levels = array_filter(explode("\n", stream_get_contents($pipes[2])));
	fclose($pipes[2]);
	proc_close($process);
	return (array_values(array_unique($levels)));
}
$goneLevels = bootLevels('/failing/gone');
check("HTTP 410 exception thrown by an action: logged at NOTE level by the bootloader, no ERROR",
      in_array('NOTE', $goneLevels) && !in_array('ERROR', $goneLevels) && !in_array('WARN', $goneLevels));
check("database exception thrown by an action: ERROR", in_array('ERROR', bootLevels('/failing/database')));

print("\n" . TµAnsi::bold("Objects which are not controllers\n"));
check("a class which is not a controller, or an abstract controller, gives a 404 (NOTE, no ERROR)",
      (trace('/arrayObject/count') === 'http:404') && (trace('/basectrl/hello') === 'http:404') &&
      logs('/arrayObject/count', 'NOTE') && !logs('/arrayObject/count', 'ERROR') && !logs('/basectrl/hello', 'ERROR'));

print("\n" . TµAnsi::bold("Case of the action names\n"));
check("action name with a case different from the method name gives a 404",
      (trace('/direct/hELLO') === 'http:404') && (trace('/failing/sHow/12') === 'http:404') && (trace('/direct/hello') === 'hello'));
check("action name with a different case: NOTE, no ERROR", logs('/direct/hELLO', 'NOTE') && !logs('/direct/hELLO', 'ERROR'));

print("\n" . TµAnsi::bold("KebabCaseUrl plugin\n"));
check("kebab case controller and action names are converted", trace('/my-ctrl/some-action', 'temma-kebab.php') === 'someAction');
check("camel case names are refused (404)",
      (trace('/myCtrl/hello', 'temma-kebab.php') === 'http:404') && (trace('/my-ctrl/someAction', 'temma-kebab.php') === 'http:404'));
check("names which are not in canonical kebab case are refused (404)",
      (trace('/my-ctrl-/some-action', 'temma-kebab.php') === 'http:404') && (trace('/my-ctrl/some--action', 'temma-kebab.php') === 'http:404') &&
      (trace('/-my-ctrl/some-action', 'temma-kebab.php') === 'http:404'));
check("a dash must be followed by a letter (only one URL for a name with a digit)",
      (trace('/my-ctrl/show-2fa', 'temma-kebab.php') === 'http:404') && (trace('/my-ctrl/show2fa', 'temma-kebab.php') === 'show2fa') &&
      (trace('/my-ctrl/tab2-edit', 'temma-kebab.php') === 'tab2Edit'));
check("names with non-ASCII characters are refused (\"ſ\" and \"ı\" would become \"S\" and \"I\")",
      (trace('/my-ctrl/show-%C5%BFtats', 'temma-kebab.php') === 'http:404') && (trace('/my-ctrl/user-%C4%B1nfo', 'temma-kebab.php') === 'http:404') &&
      (trace('/my-ctrl/show-stats', 'temma-kebab.php') === 'showStats') && (trace('/my-ctrl/user-info', 'temma-kebab.php') === 'userInfo') &&
      (trace('/show-%C5%BFtats/hello', 'temma-kebab.php') === 'http:404') && (trace('/show-stats/hello', 'temma-kebab.php') === 'stats-hello'));
check("names with non-ASCII characters: NOTE, no ERROR",
      (bool)array_filter(logs('/my-ctrl/show-%C5%BFtats', 'NOTE', false, 'temma-kebab-logs.php'), fn($log) => str_contains($log['message'], 'non-ASCII')) &&
      !logs('/my-ctrl/show-%C5%BFtats', 'ERROR', false, 'temma-kebab-logs.php'));
check("spaces are accepted in the names (data of the default action keep their spaces)", trace('/fallback/a+b', 'temma-kebab.php') === 'call:a b');
check("names with an underscore are refused (only one URL for a name)",
      (trace('/my_ctrl/some-action', 'temma-kebab.php') === 'http:404') && (trace('/my-ctrl/some_action', 'temma-kebab.php') === 'http:404') &&
      (trace('/my_ctrl/hello', 'temma-kebab.php') === 'http:404') && (trace('/my-ctrl/some-act_ion', 'temma-kebab.php') === 'http:404'));
check("the template variables receive the converted names", trace('/my-ctrl/show-vars', 'temma-kebab.php') === 'myCtrl/showVars');
check("URL without action: the root action is executed", trace('/direct', 'temma-kebab.php') === 'root');
check("with the Language plugin, a kebab case URL without language is redirected (EXEC_HALT goes straight to the response)",
      (redirection('/my-ctrl/some-action', 'temma-language-kebab.php') === '/fr/my-ctrl/some-action') &&
      (trace('/fr/my-ctrl/some-action', 'temma-language-kebab.php') === 'someAction'));
// (the Api plugin sends HTTP headers: the warnings due to the output of the tests are silenced)
check("with the Api plugin, a dash at the beginning of the controller name (after the version) is refused",
      @trace('/v1/-my-thing/some-action', 'temma-api-kebab.php') === 'http:404');
check("with the Api plugin, the template variables receive the converted names without the version",
      @trace('/v1/my-thing/show-vars', 'temma-api-kebab.php') === 'myThing/showVars');
check("with the Api plugin, the namespaced controller is converted (not replaced by the web controller)",
      (@trace('/v1/my-thing/some-action', 'temma-api-kebab.php') === 'api-mything') && (@trace('/v1/user/list', 'temma-api-kebab.php') === 'api-user'));
$deprecations = [];
set_error_handler(function($errno, $errstr) use (&$deprecations) {
	$deprecations[] = $errstr;
	return (true);
}, E_DEPRECATED);
trace('/direct', 'temma-kebab.php');
trace('/', 'temma-kebab.php');
restore_error_handler();
check("URL without action or controller: no deprecation", !$deprecations);
check("HTTP 5xx error set by an action: 'HTTP error' message at ERROR level",
      (bool)array_filter(logs('/direct/unavailable', 'ERROR'), fn($log) => str_contains($log['message'], "HTTP error '503'")) &&
      !logs('/direct/unavailable', 'NOTE'));
check("HTTP error set by a plugin (camel case refused): 'HTTP error' message at NOTE level, no ERROR",
      (bool)array_filter(logs('/myCtrl/hello', 'NOTE', false, 'temma-kebab-logs.php'), fn($log) => str_contains($log['message'], "HTTP error '404'")) &&
      !logs('/myCtrl/hello', 'ERROR', false, 'temma-kebab-logs.php'));
check("Text::hasUpper() and hasLower() ignore the characters without case (digits, dashes) and manage Unicode",
      !\Temma\Utils\Text::hasUpper('my-ctrl-2') && \Temma\Utils\Text::hasUpper('éÉ') && !\Temma\Utils\Text::hasLower('ÉTÉ-2') &&
      \Temma\Utils\Text::hasLower('Éé'));

print("\n" . TµAnsi::bold("Pre-plugins specific to a controller or an action, with a plugin which rewrites the URL\n"));
check("action-specific pre-plugin executed with the names converted by KebabCaseUrl", trace('/my-ctrl/hello', 'temma-kebab.php') === 'http:403');
check("controller-specific pre-plugin executed with the names shifted by Language",
      (trace('/fr/direct/hello', 'temma-language-guard.php') === 'http:403') && (trace('/fr/fallback/x', 'temma-language-guard.php') === 'call:x'));
check("action-specific pre-plugin executed with the names shifted by Language", trace('/fr/fallback/secret', 'temma-language-guard.php') === 'http:403');
// (the Api plugin sends HTTP headers: the warnings due to the output of the tests are silenced)
check("action-specific pre-plugin executed with the namespaced controller set by the Api plugin (after Language)",
      @trace('/fr/v1/user/list', 'temma-api-guard.php') === 'http:403');

check("pre-plugins restarted by a controller-specific pre-plugin: the specific pre-plugins of the new controller are executed",
      trace('/fallback/x', 'temma-restart.php') === 'http:403');

print("\n" . TµAnsi::bold("Keys of the controller-specific plugins configuration\n"));
check("object name without leading backslash", (trace('/direct/hello', 'temma-plugin-keys.php') === 'http:403'));
check("object name with leading backslash, also when the default controller is used",
      (trace('/fallback/secret', 'temma-plugin-keys.php') === 'http:403') && (trace('/unknownctrl/secret', 'temma-plugin-keys.php') === 'http:403') &&
      (trace('/fallback/other', 'temma-plugin-keys.php') === 'call:other'));
check("default controller given without namespace: the default namespace is added",
      trace('/unknownctrl/hello', 'temma-default-namespace.php') === 'target');
check("inverse key with an object name", (trace('/direct/hello', 'temma-plugin-inverse.php') === 'hello') &&
      (trace('/fallback/x', 'temma-plugin-inverse.php') === 'http:403'));

print("\n" . TµAnsi::bold("Referer attribute with regular expressions\n"));
// returns the traces of the given action with an authorized and with a refused referer
function refererTraces(string $action, string $goodReferer, string $badReferer) : array {
	$_SERVER['HTTP_REFERER'] = $goodReferer;
	$good = trace("/refctrl/$action");
	$_SERVER['HTTP_REFERER'] = $badReferer;
	$bad = trace("/refctrl/$action");
	unset($_SERVER['HTTP_REFERER']);
	return ([$good, $bad]);
}
check("domainRegex: a referer whose domain doesn't match is refused",
      refererTraces('domain', 'https://www.example.com/form/', 'https://evil.net/form/') === ['domain', 'app:' . \Temma\Exceptions\Application::UNAUTHORIZED]);
check("urlRegex: a referer which doesn't match is refused",
      refererTraces('url', 'https://www.example.com/form/', 'https://evil.net/form/') === ['url', 'app:' . \Temma\Exceptions\Application::UNAUTHORIZED]);
check("pathRegex: a referer whose path doesn't match is refused",
      refererTraces('path', 'https://www.example.com/form/', 'https://www.example.com/other/') === ['path', 'app:' . \Temma\Exceptions\Application::UNAUTHORIZED]);

print("\n" . TµAnsi::bold("Attributes without session\n"));
check("an attribute doesn't log any warning when the sessions are disabled",
      (trace('/attrctrl/show', 'temma-logs.php') === 'show') && !logs('/attrctrl/show', 'WARN', true));
$sessionNotes = array_filter(logs('/attrctrl/restricted', 'NOTE'), fn($log) => str_contains($log['message'], 'No session'));
check("an attribute which would store data in the session logs a note when the sessions are disabled, and redirects",
      (count($sessionNotes) === 1) && !logs('/attrctrl/restricted', 'WARN') && (trace('/attrctrl/restricted', 'temma-logs.php') === null));

print("\n" . TµAnsi::bold("Messages of the exceptions thrown by the controllers\n"));
check("HTTP exception thrown by an action: message prefixed with the controller and the action",
      exceptionMessage('/failing/gone') === 'Failing::gone: Gone.');
check("application exception thrown by an action: message prefixed with the controller and the action",
      exceptionMessage('/failing/badRequest') === 'Failing::badRequest: Bad request.');
check("HTTP exception thrown by __wakeup(): message prefixed with the controller and the method",
      exceptionMessage('/guarded/hello') === 'Guarded::__wakeup: Unauthorized.');
check("HTTP exception thrown by a nested sub-process: both controllers in the message",
      exceptionMessage('/failing/nestedGone') === 'Failing::nestedGone: Failing::gone: Gone.');
// (line of the "Gone." exception in the generated file)
$goneLine = array_key_first(array_filter(file("$appPath/controllers/Failing.php"), fn($line) => str_contains($line, "'Gone.'"))) + 1;
$test = new \Temma\Web\Test($appPath, "$appPath/etc/temma.php");
try {
	$test->execData('/failing/database');
	$previous = null;
} catch (\Temma\Exceptions\Http $e) {
	while (ob_get_level())
		ob_end_clean();
	$previous = $e->getPrevious();
}
check("an error converted to a 500 error keeps the original exception as previous exception",
      ($previous instanceof \Temma\Exceptions\Database) && ($previous->getMessage() === 'SQL error.'));
check("the file and the line of the exception are kept", exceptionMessage('/failing/gone', true) === "$appPath/controllers/Failing.php:$goneLine");

print("\n" . TµAnsi::bold("Log levels\n"));
check("invalid URL: NOTE, no WARN nor ERROR", logs('/direct/unknown', 'NOTE') && !logs('/direct/unknown', 'WARN') && !logs('/direct/unknown', 'ERROR'));
check("namespaced controller: NOTE, no WARN nor ERROR", logs('/%5CNsCtrl%5CTarget/hello', 'NOTE') && !logs('/%5CNsCtrl%5CTarget/hello', 'WARN') && !logs('/%5CNsCtrl%5CTarget/hello', 'ERROR'));
check("unknown named parameter, named parameter which overwrites a positional one, or missing parameter with named parameters: 404",
      (trace('/failing/named/unknown') === 'http:404') && (trace('/failing/named/overwrite') === 'http:404') &&
      (trace('/failing/named/missing') === 'http:404') &&
      (trace('/failing/named/valid') === 'show:12'));
check("the message of the 404 error starts with the controller name without leading backslash",
      str_starts_with((string)exceptionMessage('/failing/show/abc'), 'Failing::show: '));
check("error raised inside the action with the message of an unknown named parameter: 500", trace('/failing/internalNamed') === 'http:500');
check("error raised inside the action with the message of a missing parameter: 500", trace('/failing/internalMissing') === 'http:500');
check("unknown named parameter: NOTE, no ERROR", logs('/failing/named/unknown', 'NOTE') && !logs('/failing/named/unknown', 'ERROR'));
check("parameter of the wrong type: NOTE, no ERROR", logs('/failing/show/abc', 'NOTE') && !logs('/failing/show/abc', 'ERROR'));
check("HTTP and application exceptions thrown by a controller are not logged by the controller (but by the bootloader)",
      !logs('/failing/gone', 'WARN') && !logs('/failing/gone', 'ERROR') && !logs('/failing/badRequest', 'WARN') &&
      !logs('/failing/badRequest', 'ERROR') && !logs('/guarded/hello', 'WARN'));
check("database exception thrown by an action: ERROR", (bool)logs('/failing/database', 'ERROR'));

print("\n" . TµAnsi::bold("URL decoding: spaces and '+' characters\n"));
check("spaces around the controller or action name: 404",
      (trace('/%20direct/hello') === 'http:404') && (trace('/direct%20/hello') === 'http:404') &&
      (trace('/direct/%20hello') === 'http:404') && (trace('/%09direct/hello') === 'http:404'));
check("'+' characters around the controller or action name don't lead to the same controller or action",
      (trace('/+direct/hello') === 'http:404') && (trace('/direct+/hello') === 'http:404') && (trace('/direct/hello+') !== 'hello'));
check("the first two chunks of the URL are url-decoded when they are data (default action, proxy action)",
      (trace('/fallback/a+b') === 'call:a b') && (trace('/fallback/%20x%20') === 'call: x ') &&
      (trace('/fallback/caf%C3%A9') === 'call:café') && (trace('/proxied/a+b') === 'proxy:a b'));
check("the parameters are url-decoded and not trimmed", trace('/direct/say/%20a+b%20') === 'say:[ a b ]');
check("a route variable in the second chunk of the URL is url-decoded like the parameters",
      (trace('/tag/new+york', 'temma-router.php') === 'say:[new york]') && (trace('/tag/new%20york', 'temma-router.php') === 'say:[new york]'));
check("the empty chunks of the URL are removed", trace('/failing/show//12') === 'show:12');
check("a chunk made of a space is kept", trace('/direct/say/%20') === 'say:[ ]');
check("URL with a dot segment (\".\" or \"..\", also URL-encoded): 404",
      (trace('/direct/hello/../../pub') === 'http:404') && (trace('/direct/hello/%2e%2e/%2E%2E/pub') === 'http:404') &&
      (trace('/direct/hello/./x') === 'http:404') && (trace('/direct/../hello') === 'http:404') &&
      (trace('/direct/say/...') === 'say:[...]') && (trace('/fallback/../x') === 'http:404'));
check("URL with a dot segment between encoded slashes (\"..%2F\"): 404",
      (trace('/direct/hello/..%2F..%2Fpub') === 'http:404') && (trace('/direct/hello/%2e%2e%2f%2e%2e%2fpub') === 'http:404') &&
      (trace('/direct/hello/x%2F..%2F..%2Fpub') === 'http:404') && (trace('/direct/hello/.%2e%2f.%2E%2Fpub') === 'http:404') &&
      (trace('/direct/say/a%2Fb') === 'say:[a/b]') && (trace('/direct/say/report.pdf') === 'say:[report.pdf]') &&
      (trace('/direct/say/a..b') === 'say:[a..b]') && (trace('/direct/say/..pdf') === 'say:[..pdf]'));
check("URL with a dot segment: NOTE, no ERROR",
      (bool)array_filter(logs('/direct/hello/../../pub', 'NOTE'), fn($log) => str_contains($log['message'], 'dot segments')) &&
      !logs('/direct/hello/../../pub', 'ERROR'));

print("\n" . TµAnsi::bold("Test helpers and redirections\n"));
$test = new \Temma\Web\Test($appPath, "$appPath/etc/temma.php");
check("execResponse() on a redirection returns the response (the script is not stopped)",
      $test->execResponse('/redirector/go')->getRedirection() === '/target');
check("execLoader() on a redirection returns the loader (the script is not stopped)",
      $test->execLoader('/redirector/go')->response->getRedirection() === '/target');
check("execOutput() on a redirection returns an empty output (the script is not stopped)", $test->execOutput('/redirector/go') === '');

print("\n" . TµAnsi::bold("Controller names with a namespace are refused\n"));
check("namespaced controller (URL-encoded backslashes)", trace('/%5CNsCtrl%5CTarget/hello') === 'http:404');
check("namespaced controller (lower-case URL encoding)", trace('/%5cNsCtrl%5cTarget/hello') === 'http:404');
check("namespaced controller (raw backslashes)", trace('/\\NsCtrl\\Target/hello') === 'http:404');
check("namespaced controller without leading backslash", trace('/NsCtrl%5Ctarget/hello') === 'http:404');
check("framework command-line controller", trace('/%5CTemma%5CCli%5CUser/list') === 'http:404');
check("namespaced name in the action, used as controller by the Language plugin", trace('/fr/%5CNsCtrl%5CTarget/hello', 'temma-language.php') === 'http:404');
check("the Language plugin still works", trace('/fr/direct/hello', 'temma-language.php') === 'hello');
// (the Api plugin sends HTTP headers: the warnings due to the output of the tests are silenced)
check("namespaced API controller name, with the Language and Api plugins", @trace('/fr/v1/Admin%5CSecret/list', 'temma-api.php') === 'http:404');
check("the Api plugin still works", @trace('/fr/v1/user/list', 'temma-api.php') === 'api-user');
check("API controller name starting with an upper-case character gives a 404", @trace('/fr/v1/User/list', 'temma-api.php') === 'http:404');
$apiWarnings = [];
set_error_handler(function($errno, $errstr) use (&$apiWarnings) {
	$apiWarnings[] = $errstr;
	return (true);
}, E_WARNING | E_DEPRECATED);
$apiRoot = trace('/', 'temma-api-kebab.php');
restore_error_handler();
// (the warnings about the HTTP headers sent by the Api plugin come from the output of the tests)
check("API root URL (no version): 400 error, without PHP warning nor deprecation",
      ($apiRoot === 'http:400') && !array_filter($apiWarnings, fn($w) => !str_contains($w, 'headers already sent')));
check("API controller name starting with an upper-case character: NOTE, no ERROR",
      (bool)array_filter(@logs('/fr/v1/User/list', 'NOTE', false, 'temma-api-logs.php'), fn($log) => str_contains($log['message'], 'Incorrect API controller name')) &&
      !@logs('/fr/v1/User/list', 'ERROR', false, 'temma-api-logs.php'));
check("namespaced API controller name starting with a lower-case character gives a 404",
      @trace('/fr/v1/sub%5Cthing/list', 'temma-api.php') === 'http:404');
check("namespaced controller set by the code, with a reboot of the processing", trace('/rebooter/go') === 'target');
check("command-line controller of the framework set by a route", trace('/users/list', 'temma-cli-route.php') === 'http:404');

print("\n" . TµAnsi::bold("Include paths of the configuration\n"));
// returns the include paths added by a configuration object
function configPaths(\Temma\Web\Config $config, array $conf=[]) : array {
	global $appPath;
	$config->readConfigurationFile("$appPath/etc/temma.php", $conf);
	return ((new \ReflectionProperty($config, '_pathsToInclude'))->getValue($config));
}
check("the controllers directory is added to the include paths", in_array("$appPath/controllers", configPaths(new \Temma\Web\Config($appPath))));
check("the controllers directory is not added for the command-line executions",
      !in_array("$appPath/controllers", configPaths(new \Temma\Web\Config($appPath, includeControllers: false))));
check("a single include path can be given as a string",
      in_array('/some/path', configPaths(new \Temma\Web\Config($appPath), ['includePaths' => '/some/path'])));

// command-line execution with bin/comma, in the dummy application (copy of bin/comma, link to the lib directory)
mkdir("$appPath/bin");
mkdir("$appPath/cli");
copy(__DIR__ . '/../bin/comma', "$appPath/bin/comma");
symlink(realpath(__DIR__ . '/../lib'), "$appPath/lib");
file_put_contents("$appPath/cli/CliTest.php", "<?php\n\nclass CliTest extends \\Temma\\Web\\Controller {\n\tpublic function __invoke() { print('cli-ok'); }\n}\n");
// executes a command with bin/comma, and returns its output and its exit code
function comma(string $object) : array {
	global $appPath;
	$command = ['php', "$appPath/bin/comma", 'nostderr', "conf=$appPath/etc/temma.php", $object];
	$process = proc_open($command, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
	$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	return ([$output, proc_close($process)]);
}
[$cliOutput, $cliCode] = comma('CliTest');
[$controllerOutput, $controllerCode] = comma('Direct/hello');
check("bin/comma executes the objects of the cli directory", ($cliCode === 0) && str_contains($cliOutput, 'cli-ok'));
check("bin/comma doesn't load the objects of the controllers directory", ($controllerCode !== 0) && str_contains($controllerOutput, "doesn't exists"));

print("\n" . TµAnsi::bold("Proxy action: the dispatch is up to the proxy\n"));
check("underscore-prefixed name is given to the proxy", trace('/proxied/_anything') === 'proxy:_anything');
check("framework method name is given to the proxy", trace('/proxied/offsetSet') === 'proxy:offsetSet');

// summary
print("\n");
$scriptEnded = true;
if ($failed) {
	print(TµAnsi::color('red', "$failed test(s) failed out of $count.") . "\n");
	exit(1);
}
print(TµAnsi::color('green', "All tests passed ($count).") . "\n");

