#!/usr/bin/php
<?php

/**
 * Validation script for the attributes skipped by Controller::_subProcess().
 * Builds a dummy application whose attributes and actions trace their execution in the 'trace' template variable.
 * A main controller executes an action of a sub-controller through _subProcess(), with a list of attributes to
 * skip, and the produced trace is checked for each scenario:
 * - without list, every attribute of the action is applied;
 * - the attributes of the action which are instances of a listed class, or of a class which extends it, are
 *   neither instantiated nor applied; the other ones are applied;
 * - the attributes of the sub-controller's class are always applied;
 * - the attributes of a default action (__call) and of a proxy action (__proxy) are skipped the same way.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Utils\Ansi as TµAnsi;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
\Temma\Base\Log::disable();

/* ********** DUMMY APPLICATION ********** */
$appPath = sys_get_temp_dir() . '/temma-subprocess-attributes-test-' . getmypid();
foreach (['controllers', 'etc', 'log', 'tmp', 'templates', 'lib/SkipTest'] as $dir)
	mkdir("$appPath/$dir", 0755, true);
register_shutdown_function(function() use ($appPath) {
	exec('rm -rf ' . escapeshellarg($appPath));
});

// attributes: each one adds its letter to the trace when it is applied
$attribute = <<<'EOT'
	namespace SkipTest;

	#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
	class %s extends %s {
		public function apply(\Reflector $context) : void {
			$this['trace'] = ($this['trace'] ?? '') . '%s';
		}
	}
	EOT;
$files = [
	'lib/SkipTest/OnClass.php' => sprintf($attribute, 'OnClass', '\Temma\Web\Attribute', 'K'),
	'lib/SkipTest/First.php'   => sprintf($attribute, 'First', '\Temma\Web\Attribute', 'A'),
	// attribute which extends the previous one
	'lib/SkipTest/Second.php'  => sprintf($attribute, 'Second', '\SkipTest\First', 'B'),
	'lib/SkipTest/Third.php'   => sprintf($attribute, 'Third', '\Temma\Web\Attribute', 'C'),
	// attribute which can't be instantiated
	'lib/SkipTest/Broken.php'  => <<<'EOT'
		namespace SkipTest;

		#[\Attribute(\Attribute::TARGET_METHOD)]
		class Broken extends \Temma\Web\Attribute {
			public function __construct() {
				throw new \Temma\Exceptions\Application("Broken attribute.");
			}
		}
		EOT,
	// sub-controllers
	'controllers/Sub.php' => <<<'EOT'
		use \SkipTest\OnClass;
		use \SkipTest\First;
		use \SkipTest\Second;
		use \SkipTest\Third;
		use \SkipTest\Broken;

		#[OnClass]
		class Sub extends \Temma\Web\Controller {
			#[First]
			#[Second]
			#[Third]
			public function run() {
				$this['trace'] = ($this['trace'] ?? '') . 'R';
			}
			#[Third]
			#[Third]
			public function twice() {
				$this['trace'] = ($this['trace'] ?? '') . 'R';
			}
			#[First]
			#[Broken]
			public function broken() {
				$this['trace'] = ($this['trace'] ?? '') . 'R';
			}
		}
		EOT,
	'controllers/SubDefault.php' => <<<'EOT'
		class SubDefault extends \Temma\Web\Controller {
			#[\SkipTest\First]
			#[\SkipTest\Third]
			public function __call($name, $arguments) {
				$this['trace'] = ($this['trace'] ?? '') . 'D';
			}
		}
		EOT,
	'controllers/SubProxy.php' => <<<'EOT'
		class SubProxy extends \Temma\Web\Controller {
			#[\SkipTest\First]
			#[\SkipTest\Third]
			public function __proxy($action, $parameters) {
				$this['trace'] = ($this['trace'] ?? '') . 'P';
			}
		}
		EOT,
	// main controller: executes the requested sub-controller, with the list of skipped attributes of the scenario
	'controllers/Main.php' => <<<'EOT'
		class Main extends \Temma\Web\Controller {
			const SCENARIOS = [
				'third'          => ['\SkipTest\Third'],
				'thirdNoSlash'   => ['SkipTest\Third'],
				'first'          => ['\SkipTest\First'],
				'second'         => ['\SkipTest\Second'],
				'firstAndThird'  => ['\SkipTest\First', '\SkipTest\Third'],
				'onClass'        => ['\SkipTest\OnClass'],
				'all'            => ['\Temma\Web\Attribute'],
				'unknown'        => ['\SkipTest\Unknown'],
				'broken'         => ['\SkipTest\Broken'],
				'empty'          => [],
			];
			public function exec(string $controller, string $action, ?string $scenario=null) {
				if (!isset($scenario))
					return ($this->_subProcess($controller, $action, []));
				return ($this->_subProcess($controller, $action, [], self::SCENARIOS[$scenario]));
			}
		}
		EOT,
];
foreach ($files as $path => $code)
	file_put_contents("$appPath/$path", "<?php\n\n$code\n");
file_put_contents("$appPath/etc/temma.php", "<?php\n\nreturn " . var_export([
	'application' => ['enableSessions' => false],
	'loglevels'   => 'CRIT',
], true) . ";\n");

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
// executes an action of a sub-controller with the skipped attributes of the given scenario (none if null), and
// returns the produced trace, 'http:<code>' if an HTTP error was raised or 'application' for an application exception
function getTrace(string $controller, string $action, ?string $scenario=null) : ?string {
	global $appPath;
	$url = "/main/exec/$controller/$action" . (isset($scenario) ? "/$scenario" : '');
	try {
		$test = new \Temma\Web\Test($appPath, "$appPath/etc/temma.php");
		$data = $test->execData($url);
	} catch (\Temma\Exceptions\Http $e) {
		return ('http:' . $e->getCode());
	} catch (\Temma\Exceptions\Application $e) {
		return ('application');
	}
	return (is_array($data) ? ($data['trace'] ?? null) : null);
}

/* ********** TESTS ********** */
print(TµAnsi::bold("Without skipped attribute\n"));
check("no list: every attribute is applied (KABCR)", getTrace('Sub', 'run') === 'KABCR');
check("empty list: every attribute is applied (KABCR)", getTrace('Sub', 'run', 'empty') === 'KABCR');
check("class which doesn't exist: every attribute is applied (KABCR)", getTrace('Sub', 'run', 'unknown') === 'KABCR');

print(TµAnsi::bold("Skipped attributes\n"));
check("one attribute is skipped (KABR)", getTrace('Sub', 'run', 'third') === 'KABR');
check("class name given without leading backslash (KABR)", getTrace('Sub', 'run', 'thirdNoSlash') === 'KABR');
check("the attributes which extend a skipped attribute are skipped (KCR)", getTrace('Sub', 'run', 'first') === 'KCR');
check("the parent of a skipped attribute is applied (KACR)", getTrace('Sub', 'run', 'second') === 'KACR');
check("several attributes are skipped (KR)", getTrace('Sub', 'run', 'firstAndThird') === 'KR');
check("base class of the attributes: all the attributes of the action are skipped (KR)", getTrace('Sub', 'run', 'all') === 'KR');
check("repeated attribute: every occurrence is skipped (KR)", getTrace('Sub', 'twice', 'third') === 'KR');
check("repeated attribute, not skipped (KCCR)", getTrace('Sub', 'twice') === 'KCCR');

print(TµAnsi::bold("Attributes of the sub-controller's class\n"));
check("an attribute of the class is applied even when it is listed (KABCR)", getTrace('Sub', 'run', 'onClass') === 'KABCR');

print(TµAnsi::bold("Instantiation\n"));
check("control: an attribute which can't be instantiated raises its exception", getTrace('Sub', 'broken') === 'application');
check("a skipped attribute is not instantiated (KAR)", getTrace('Sub', 'broken', 'broken') === 'KAR');

print(TµAnsi::bold("Default and proxy actions\n"));
check("default action, no list (ACD)", getTrace('SubDefault', 'anything') === 'ACD');
check("default action: its attributes are skipped (AD)", getTrace('SubDefault', 'anything', 'third') === 'AD');
check("proxy action, no list (ACP)", getTrace('SubProxy', 'anything') === 'ACP');
check("proxy action: its attributes are skipped (CP)", getTrace('SubProxy', 'anything', 'first') === 'CP');

// summary
print("\n");
if ($failed) {
	print(TµAnsi::color('red', "$failed test(s) failed out of $count.") . "\n");
	exit(1);
}
print(TµAnsi::color('green', "All tests passed ($count).") . "\n");

