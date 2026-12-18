#!/usr/bin/php
<?php

/**
 * Validation script for the choice of the method executed on a plugin.
 * Builds a dummy application whose plugins trace their execution in the 'trace' template variable, then checks
 * the trace produced by each scenario:
 * - a pre-plugin executes its preplugin() method, a post-plugin its postplugin() method, and both execute the
 *   generic plugin() method when they don't have the dedicated one;
 * - these methods may be inherited from a parent object (directly, from a grandparent, or through a trait used
 *   by the parent); an inherited dedicated method takes precedence over a generic method defined by the plugin;
 * - the empty methods of \Temma\Web\Plugin are never executed: a plugin without usable method raises a 500 error;
 * - a plugin can be designated by a class alias.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
\Temma\Base\Log::disable();

/* ********** DUMMY APPLICATION ********** */
$appPath = sys_get_temp_dir() . '/temma-plugin-methods-test-' . getmypid();
foreach (['controllers', 'etc', 'log', 'tmp', 'templates'] as $dir)
	mkdir("$appPath/$dir", 0755, true);
register_shutdown_function(function() use ($appPath) {
	exec('rm -rf ' . escapeshellarg($appPath));
});

$classes = [
	// controller: the action traces 'C'
	'Main' => <<<'EOT'
		class Main extends \Temma\Web\Controller {
			public function run() {
				$this['trace'] = ($this['trace'] ?? '') . 'C';
			}
		}
		EOT,
	// plugins which define their own methods
	'OwnDedicated' => <<<'EOT'
		class OwnDedicated extends \Temma\Web\Plugin {
			public function preplugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'p';
			}
			public function postplugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'q';
			}
		}
		EOT,
	'OwnGeneric' => <<<'EOT'
		class OwnGeneric extends \Temma\Web\Plugin {
			public function plugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'g';
			}
		}
		EOT,
	'OwnAll' => <<<'EOT'
		class OwnAll extends \Temma\Web\Plugin {
			public function preplugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'p';
			}
			public function postplugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'q';
			}
			public function plugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'g';
			}
		}
		EOT,
	// parent plugins
	'ParentPre' => <<<'EOT'
		class ParentPre extends \Temma\Web\Plugin {
			public function preplugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'p';
			}
		}
		EOT,
	'ParentPost' => <<<'EOT'
		class ParentPost extends \Temma\Web\Plugin {
			public function postplugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'q';
			}
		}
		EOT,
	'ParentGeneric' => <<<'EOT'
		class ParentGeneric extends \Temma\Web\Plugin {
			public function plugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'g';
			}
		}
		EOT,
	'PreTrait' => <<<'EOT'
		trait PreTrait {
			public function preplugin() {
				$this['trace'] = ($this['trace'] ?? '') . 't';
			}
		}
		EOT,
	'ParentWithTrait' => <<<'EOT'
		class ParentWithTrait extends \Temma\Web\Plugin {
			use PreTrait;
		}
		EOT,
	'ParentHalt' => <<<'EOT'
		class ParentHalt extends \Temma\Web\Plugin {
			public function preplugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'h';
				return (self::EXEC_HALT);
			}
		}
		EOT,
	// plugins which inherit their methods
	'ChildOfPre' => 'class ChildOfPre extends ParentPre {' . "\n}",
	'ChildOfPost' => 'class ChildOfPost extends ParentPost {' . "\n}",
	'ChildOfGeneric' => 'class ChildOfGeneric extends ParentGeneric {' . "\n}",
	'GrandChildOfPre' => 'class GrandChildOfPre extends ChildOfPre {' . "\n}",
	'ChildOfTrait' => 'class ChildOfTrait extends ParentWithTrait {' . "\n}",
	'ChildOfHalt' => 'class ChildOfHalt extends ParentHalt {' . "\n}",
	'ChildWithGeneric' => <<<'EOT'
		class ChildWithGeneric extends ParentPre {
			public function plugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'G';
			}
		}
		EOT,
	'ChildOverriding' => <<<'EOT'
		class ChildOverriding extends ParentPre {
			public function preplugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'P';
			}
		}
		EOT,
	'ChildWithDedicated' => <<<'EOT'
		class ChildWithDedicated extends ParentGeneric {
			public function postplugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'Q';
			}
		}
		EOT,
	// plugin without method, and plugin designated by an alias
	'NoMethod' => 'class NoMethod extends \Temma\Web\Plugin {' . "\n}",
	'AliasedPlugin' => <<<'EOT'
		class RealPlugin extends \Temma\Web\Plugin {
			public function preplugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'a';
			}
		}
		class_alias('RealPlugin', 'AliasedPlugin');
		EOT,
	'NotAPlugin' => <<<'EOT'
		class NotAPlugin extends \Temma\Web\Controller {
			public function preplugin() {
				$this['trace'] = ($this['trace'] ?? '') . 'x';
			}
		}
		EOT,
];
foreach ($classes as $name => $code)
	file_put_contents("$appPath/controllers/$name.php", "<?php\n\n$code\n");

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
// executes a request with the given pre-plugins and post-plugins, and returns the produced trace (or the HTTP error)
function getTrace(array $prePlugins, array $postPlugins=[]) : ?string {
	global $appPath;
	static $configNumber = 0;
	// each scenario has its own configuration file
	$configNumber++;
	$config = [
		'application' => ['enableSessions' => false],
		'loglevels'   => 'CRIT',
		'plugins'     => ['_pre' => $prePlugins, '_post' => $postPlugins],
	];
	$configPath = "$appPath/etc/temma-$configNumber.php";
	file_put_contents($configPath, "<?php\n\nreturn " . var_export($config, true) . ";\n");
	try {
		$test = new \Temma\Web\Test($appPath, $configPath);
		$data = $test->execData('/main/run');
	} catch (\Temma\Exceptions\Http $e) {
		return ('http:' . $e->getCode());
	}
	return (is_array($data) ? ($data['trace'] ?? null) : null);
}

/* ********** TESTS ********** */
print(TµAnsi::bold("Methods defined by the plugin\n"));
check("control: no plugin (C)", getTrace([]) === 'C');
check("pre-plugin and post-plugin with dedicated methods: preplugin() and postplugin() are executed (pCq)",
      getTrace(['OwnDedicated'], ['OwnDedicated']) === 'pCq');
check("plugin with the generic method only: plugin() is executed as pre-plugin and as post-plugin (gCg)",
      getTrace(['OwnGeneric'], ['OwnGeneric']) === 'gCg');
check("plugin with the three methods: the dedicated methods take precedence over plugin() (pCq)",
      getTrace(['OwnAll'], ['OwnAll']) === 'pCq');

print("\n" . TµAnsi::bold("Methods inherited from a parent object\n"));
check("preplugin() inherited from the parent (pC)", getTrace(['ChildOfPre']) === 'pC');
check("postplugin() inherited from the parent (Cq)", getTrace([], ['ChildOfPost']) === 'Cq');
check("plugin() inherited from the parent, as pre-plugin and as post-plugin (gCg)",
      getTrace(['ChildOfGeneric'], ['ChildOfGeneric']) === 'gCg');
check("preplugin() inherited from the grandparent (pC)", getTrace(['GrandChildOfPre']) === 'pC');
check("preplugin() coming from a trait used by the parent (tC)", getTrace(['ChildOfTrait']) === 'tC');
check("the execution status returned by an inherited method is used (h)", getTrace(['ChildOfHalt']) === 'h');
check("preplugin() of the parent and plugin() of the plugin: preplugin() as pre-plugin, plugin() as post-plugin (pCG)",
      getTrace(['ChildWithGeneric'], ['ChildWithGeneric']) === 'pCG');
check("plugin() of the parent and postplugin() of the plugin: plugin() as pre-plugin, postplugin() as post-plugin (gCQ)",
      getTrace(['ChildWithDedicated'], ['ChildWithDedicated']) === 'gCQ');
check("preplugin() overridden by the plugin: the method of the plugin is executed (PC)", getTrace(['ChildOverriding']) === 'PC');
check("several plugins, with their own methods and inherited ones (pgpCqg)",
      getTrace(['OwnDedicated', 'ChildOfGeneric', 'GrandChildOfPre'], ['ChildOfPost', 'OwnGeneric']) === 'pgpCqg');

print("\n" . TµAnsi::bold("Plugins without usable method\n"));
check("plugin without method, as pre-plugin: 500 error", getTrace(['NoMethod']) === 'http:500');
check("plugin without method, as post-plugin: 500 error", getTrace([], ['NoMethod']) === 'http:500');
check("plugin with preplugin() only (own method), as post-plugin: 500 error", getTrace([], ['ParentPre']) === 'http:500');
check("plugin with preplugin() only (inherited), as post-plugin: 500 error", getTrace([], ['ChildOfPre']) === 'http:500');
check("plugin with postplugin() only (inherited), as pre-plugin: 500 error", getTrace(['ChildOfPost']) === 'http:500');

print("\n" . TµAnsi::bold("Other cases\n"));
check("plugin designated by a class alias (aC)", getTrace(['AliasedPlugin']) === 'aC');
check("object which is not a plugin: 500 error", getTrace(['NotAPlugin']) === 'http:500');
check("plugin which doesn't exist: 500 error", getTrace(['UnknownPlugin']) === 'http:500');

// summary
print("\n");
if ($failed) {
	print(TµAnsi::color('red', "$failed test(s) failed out of $count.") . "\n");
	exit(1);
}
print(TµAnsi::color('green', "All tests passed ($count).") . "\n");

