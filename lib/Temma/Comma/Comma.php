<?php

/**
 * Comma
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2024-2026, Amaury Bouchard
 */

namespace Temma\Comma;

use \Temma\Base\Log as TµLog;
use \Temma\Utils\Ansi as TµAnsi;

/**
 * Comma execution object.
 *
 * @see		\Temma\Web\Framework
 */
class Comma {
	/** Path to the project root. */
	private string $_rootPath;
	/** Name of the executed object. */
	private ?string $_objectName = null;
	/** Name of the executed method. */
	private ?string $_methodName = null;
	/** List of parameters given to the method. */
	private array $_params = [];
	/** Path to the configuration file, if forced on the command line. */
	private ?string $_forcedConfigPath = null;
	/** True if the log messages are written on the error output (false with the "nostderr" option). */
	private bool $_logToStdErr = true;
	/** Configured log levels. */
	private null|string|array $_usedLogLevels = null;
	/** Configuration object. */
	private ?\Temma\Web\Config $_config = null;
	/** Request object. */
	private ?\Temma\Web\Request $_request = null;
	/** Response object. */
	private ?\Temma\Web\Response $_response = null;
	/** Loader object. */
	private ?\Temma\Base\Loader $_loader = null;

	/**
	 * Constructor.
	 * @param	string	$rootPath	Path to the project root.
	 */
	public function __construct(string $rootPath) {
		$this->_rootPath = realpath($rootPath);
	}
	/**
	 * Comma execution.
	 * The status returned by the action is the exit code of the command; a flow control exception (FlowHalt,
	 * FlowStop...) ends the command the same way, with its status as exit code, without message nor log.
	 * An exception or an error raised by the command which stops it is logged (except the HTTP 500 error created by the
	 * controller, already logged by it) and displayed, and the exit code is 1; its stack trace is also written on the
	 * error output when the log level of the 'Temma/Cli' class is DEBUG (single log level, level of the class, or
	 * default level).
	 * An error raised when a data source or a log manager is created (invalid DSN, error in a constructor...) is
	 * processed the same way.
	 * The messages which can't be written in the log file (full disk...) are lost, without stopping the command. If a
	 * log manager raises an error when the error of the command is logged, the error of the command is displayed
	 * anyway.
	 */
	public function exec() : void {
		global $temma;

		$temma = null;
		// log configuration
		TµLog::logToStdErr();

		/* *** Options management. *** */
		$this->_getParameters();

		/* *** Read configuration file. *** */
		$this->_manageConfiguration();

		/* *** Create Loader object (dependency injection container). *** */
		$this->_initLoader();

		/* *** Configure the log outputs (log file and log managers). *** */
		try {
			$this->_configureLog();
		} catch (\Temma\Exceptions\Framework $e) {
			// log manager which doesn't exist or is not valid: the error is logged (in the log file, if it is configured),
			// and displayed
			try {
				TµLog::log('Temma/Base', 'ERROR', $e->getMessage());
			} catch (\Throwable) {
				// a log manager raised an error: the error is displayed anyway
			}
			print(TµAnsi::block('alert', $e->getMessage()));
			exit(1);
		}

		/* *** Connect to data sources. *** */
		try {
			$this->_loadDatasources();
		} catch (\Throwable $e) {
			// the error (invalid DSN, error raised by a data source object...) is logged and displayed like an error of
			// the command
			$this->_showError($e);
			exit(1);
		}

		/* *** Check controller object. *** */
		$this->_checkController();

		/* *** Command execution. *** */
		// check root action
		$this->_methodName = $this->_methodName ?: \Temma\Web\Framework::CONTROLLERS_ROOT_ACTION;
		// execution
		$executorController = new \Temma\Web\Controller($this->_loader);
		try {
			$status = $executorController->_subProcess($this->_objectName, $this->_methodName);
			exit((int)$status);
		} catch (\Temma\Exceptions\Flow $fe) {
			// flow control exception (FlowHalt...): same as the status returned by the action
			exit((int)$fe->getCode());
		} catch (\Throwable $e) {
			// the command is stopped: the error is logged and displayed
			$this->_showError($e);
			exit(1);
		}
	}

	/* ********** PRIVATE METHODS ********** */
	/**
	 * Log and display an error which stops the command (error of the command, or of the creation of a data source or of
	 * a log manager).
	 * The error is logged with the place where the exception was thrown. An error converted by the controller (HTTP 500
	 * error created by \Temma\Web\Controller, whose previous exception is the original one) has already been logged
	 * by the controller, and the message of the original exception is displayed. If the log level of the 'Temma/Cli'
	 * class is DEBUG, the stack trace of the original exception is written on the error output. If a log manager raises
	 * an error when the error is logged, the error is displayed anyway.
	 * @param	\Throwable	$e	The exception or the error.
	 */
	private function _showError(\Throwable $e) : void {
		$isConverted = ($e instanceof \Temma\Exceptions\Http) && ($e->getCode() == 500) && $e->getPrevious() &&
		               ($e->getFile() === (new \ReflectionClass(\Temma\Web\Controller::class))->getFileName());
		$originalException = $isConverted ? $e->getPrevious() : $e;
		if (!$isConverted) {
			try {
				TµLog::log('Temma/Cli', 'ERROR', 'Error [' . $e->getFile() . ':' . $e->getLine() . ']: ' . get_class($e) . ": '" . $e->getMessage() . "'.");
			} catch (\Throwable) {
				// a log manager raised an error: the error is displayed anyway
			}
		}
		$message = $originalException->getMessage() ?: 'Error';
		print("\n");
		print(TµAnsi::block('alert', $message));
		// if the loglevel of the 'Temma/Cli' class is DEBUG (single loglevel, loglevel of the class, or default
		// loglevel), the stack trace of the original exception is displayed on the error output (control characters
		// are replaced, the trace may contain user data)
		$cliLogLevel = is_array($this->_usedLogLevels) ?
		               ($this->_usedLogLevels['Temma/Cli'] ?? $this->_usedLogLevels[TµLog::DEFAULT_CLASS] ?? null) :
		               $this->_usedLogLevels;
		if ($cliLogLevel == TµLog::DEBUG) {
			$trace = get_class($originalException) . ' [' . $originalException->getFile() . ':' . $originalException->getLine() . "]\n" .
			         $originalException->getTraceAsString() . "\n";
			file_put_contents('php://stderr', (string)preg_replace('/(?![\n\t])[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', '?', mb_scrub($trace, 'UTF-8')));
		}
	}
	/**
	 * Configure the log outputs defined in the configuration, in addition to the standard error output (disabled by the
	 * "nostderr" option): the log file and the log managers.
	 * The log file is used only if it already exists, can be written by the current user, and is not a symbolic link: the
	 * command line never creates it (a file created by another user than the one of the web server could not be written
	 * by the web server), and a command executed by root never writes in the target of a link. An output stream
	 * ("php://stdout"...) is always used, except "php://stderr" if the messages are already written on the error output.
	 * The writing errors of the log file are ignored (full disk...): the messages which can't be written in it are lost,
	 * without stopping the command.
	 * An error raised when a log manager is created (by its constructor...) is logged and displayed like an error of the
	 * command (see _showError()), and the command is stopped with the exit code 1.
	 * @throws	\Temma\Exceptions\Framework	If a log manager doesn't exist or is not valid.
	 */
	private function _configureLog() : void {
		// log file
		$logPath = $this->_config->logPath;
		if ($logPath && str_starts_with($logPath, 'php://')) {
			if (($logPath != 'php://stderr') || !$this->_logToStdErr)
				TµLog::setLogFile($logPath, true);
		} else if ($logPath && is_file($logPath) && !is_link($logPath) && is_writable($logPath)) {
			TµLog::setLogFile($logPath, true);
		}
		// log managers
		$logManagers = $this->_config->logManager;
		if (!$logManagers)
			return;
		foreach ((array)$logManagers as $managerName) {
			// creation of the log manager (an error raised by its constructor stops the command)
			try {
				$manager = $this->_loader->get($managerName);
			} catch (\Throwable $e) {
				$this->_showError($e);
				exit(1);
			}
			if (!$manager)
				throw new \Temma\Exceptions\Framework("Log manager '$managerName' doesn't exist.", \Temma\Exceptions\Framework::CONFIG);
			if (!($manager instanceof \Temma\Web\LogManager))
				throw new \Temma\Exceptions\Framework("Log manager '$managerName' doesn't implement the \\Temma\\Web\\LogManager interface.", \Temma\Exceptions\Framework::CONFIG);
			TµLog::addCallback(function($traceId, $text, $priority, $class) use ($manager) {
				$manager->log($traceId, $text, $priority, $class);
			});
		}
	}
	/** Check controller object. */
	private function _checkController() : void {
		if (!class_exists($this->_objectName)) {
			fprintf(STDERR, "Object '{$this->_objectName}' doesn't exists.\n");
			exit(3);
		}
		if (!is_subclass_of($this->_objectName, '\Temma\Web\Controller')) {
			fprintf(STDERR, "Object '{$this->_objectName}' doesn't extend the \Temma\Web\Controller object.\n");
			exit(3);
		}
	}
	/** Load datasources. */
	private function _loadDatasources() : void {
		$dataSources = new \Temma\Utils\Registry();
		foreach ($this->_config->dataSources as $name => $dsParam) {
			$dataSource = \Temma\Base\Datasource::metaFactory($dsParam);
			$dataSources[$name] = $dataSource;
			if (!in_array($name, ['config', 'request', 'response', 'temma', 'session', 'dataSources', 'controller']))
				$this->_loader[$name] = $dataSource;
		}
		$this->_loader['dataSources'] = $dataSources;
	}
	/** Loader init. */
	private function _initLoader() : void {
		// create request
		$this->_request = new \Temma\Web\Request(false);
		$this->_request->setParams($this->_params);
		// create response
		$this->_response = new \Temma\Web\Response();
		$this->_response['CONTROLLER'] = $this->_objectName;
		$this->_response['ACTION'] = $this->_methodName;
		$this->_response['conf'] = $this->_config->autoimport;
		// create the loader
		$loaderName = $this->_config->loader;
		$this->_loader = new $loaderName([
			'config'   => $this->_config,
			'request'  => $this->_request,
			'response' => $this->_response,
		]);
		// configure the loader with the defined aliases and prefixes
		if (isset($this->_config->loaderPreload))
			$this->_loader->set($this->_config->loaderPreload);
		if (isset($this->_config->loaderAliases))
			$this->_loader->alias($this->_config->loaderAliases);
		if (isset($this->_config->loaderPrefixes))
			$this->_loader->prefix($this->_config->loaderPrefixes);
	}
	/** Creates the configuration. */
	private function _manageConfiguration() : void {
		// the controllers directory is not added to the include paths (command-line controllers are in the "cli" directory)
		$this->_config = new \Temma\Web\Config($this->_rootPath, includeControllers: false);
		$this->_config->readConfigurationFile($this->_forcedConfigPath);

		/* *** Manage log thresholds. *** */
		$logLevels = $this->_config->logLevels;
		$this->_usedLogLevels = TµLog::checkLogLevel($logLevels);
		if (!$this->_usedLogLevels && is_array($logLevels)) {
			$this->_usedLogLevels = [];
			foreach ($logLevels as $class => $level) {
				if (($level = TµLog::checkLogLevel($level)))
					$this->_usedLogLevels[$class] = $level;
			}
		}
		if (!$this->_usedLogLevels)
			$this->_usedLogLevels = \Temma\Web\Config::LOG_LEVEL;
		TµLog::setThreshold($this->_usedLogLevels);

		/* *** Manage buffering log thresholds. *** */
		$bufferingLogLevels = $this->_config->bufferingLogLevels;
		if ($bufferingLogLevels) {
			$usedBufferingLogLevels = TµLog::checkLogLevel($bufferingLogLevels);
			if (!$usedBufferingLogLevels && is_array($bufferingLogLevels)) {
				$usedBufferingLogLevels = [];
				foreach ($bufferingLogLevels as $class => $level) {
					if (($level = TµLog::checkLogLevel($level)))
						$usedBufferingLogLevels[$class] = $level;
				}
			}
			if ($usedBufferingLogLevels)
				TµLog::setBufferingThreshold($usedBufferingLogLevels);
		}
	}
	/** Extracts parameters from command-line options. */
	private function _getParameters() : void {
		if ($_SERVER['argc'] < 2) {
			self::_showHelp(true);
			exit(1);
		}
		array_shift($_SERVER['argv']);
		// help management
		if ($_SERVER['argv'][0] == 'help') {
			self::_showHelp();
			exit(0);
		}
		while (true) {
			// stderr management
			if ($_SERVER['argv'][0] == 'nostderr') {
				TµLog::logToStdErr(false);
				$this->_logToStdErr = false;
				array_shift($_SERVER['argv']);
				continue;
			}
			// Temma configuration file management
			if (str_starts_with($_SERVER['argv'][0], 'conf=')) {
				$this->_forcedConfigPath = mb_substr($_SERVER['argv'][0], mb_strlen('conf='));
				array_shift($_SERVER['argv']);
				continue;
			}
			// inclusion path management
			if (str_starts_with($_SERVER['argv'][0], 'inc=')) {
				$incPath = mb_substr($_SERVER['argv'][0], mb_strlen('inc='));
				set_include_path($incPath . PATH_SEPARATOR . get_include_path());
				array_shift($_SERVER['argv']);
				continue;
			}
			break;
		}
		// extract object name, method name and positional parameters, possibly aggregated
		// in the first element ("Obj:method", "Obj::method", "Obj/method/param1"...)
		[$this->_objectName, $this->_methodName, $positional] = self::_parseCommand(array_shift($_SERVER['argv']));
		$this->_objectName = self::_resolveObjectName($this->_objectName);
		if ($this->_methodName === null) {
			// no separator used: the method name may be given as the next element
			$this->_methodName = array_shift($_SERVER['argv']);
			if ($this->_methodName !== null && str_starts_with($this->_methodName, '--')) {
				fprintf(STDERR, "No parameter allowed for the root action.\n");
				exit(1);
			}
		}
		// extract named and positional parameters
		$named = [];
		$rawMode = false;
		foreach ($_SERVER['argv'] as $param) {
			// after a '--' marker, everything is a positional parameter
			if ($rawMode) {
				$positional[] = $param;
				continue;
			}
			if ($param === '--') {
				$rawMode = true;
				continue;
			}
			// named parameter
			if (str_starts_with($param, '--')) {
				// remove '--' prefix
				$param = mb_substr($param, 2);
				// extract parameter without value
				if (!str_contains($param, '=')) {
					$named[$param] = true;
					continue;
				}
				// extract parameter with value
				if (!preg_match('/^([^=]+)=(.*)$/', $param, $matches)) {
					fprintf(STDERR, "Bad parameter '$param'\n");
					exit(2);
				}
				$param = $matches[1];
				$val = $matches[2];
				if ((str_starts_with($val, '"') && str_ends_with($val, '"')) ||
				    (str_starts_with($val, "'") && str_ends_with($val, "'")))
					$val = mb_substr($val, 1, -1);
				$named[$param] = $val;
				continue;
			}
			// parameter starting with a single dash: probably a mistyped named parameter
			// (use the '--' marker to pass positional values starting with a dash)
			if (str_starts_with($param, '-')) {
				fprintf(STDERR, "Invalid parameter '$param'.\n");
				exit(2);
			}
			// positional parameter
			$positional[] = $param;
		}
		// positional parameters first, named parameters after (mandatory order for PHP named arguments)
		$this->_params = array_merge($positional, $named);
	}
	/**
	 * Parse a command designation, which may aggregate the object name, the method name and
	 * positional parameters ("Obj", "Obj:method", "Obj::method", "Obj/method/param1/param2",
	 * "Obj:method/param1"...).
	 * @param	string	$token	The command designation.
	 * @return	array	Object name, method name (null if no separator was used) and
	 *			list of positional parameters.
	 */
	static private function _parseCommand(string $token) : array {
		// search for the leftmost separator ('::' takes precedence over ':' at the same position)
		$positions = [];
		if (($pos = mb_strpos($token, '::')) !== false)
			$positions['::'] = $pos;
		if (($pos = mb_strpos($token, ':')) !== false && $pos !== ($positions['::'] ?? -1))
			$positions[':'] = $pos;
		if (($pos = mb_strpos($token, '/')) !== false)
			$positions['/'] = $pos;
		if (!$positions)
			return ([$token, null, []]);
		asort($positions);
		$separator = array_key_first($positions);
		$objectName = mb_substr($token, 0, $positions[$separator]);
		$rest = mb_substr($token, $positions[$separator] + mb_strlen($separator));
		// the rest is split on '/' to get the method name and the positional parameters
		$chunks = explode('/', $rest);
		$methodName = array_shift($chunks);
		return ([$objectName, $methodName, $chunks]);
	}
	/**
	 * Resolve an object name: if the given name doesn't start with a backslash and doesn't match
	 * an existing class, search the class in the '\Temma\Cli' namespace (framework's built-in commands).
	 * @param	string	$objectName	The object name given on the command line.
	 * @return	string	The resolved object name.
	 */
	static private function _resolveObjectName(string $objectName) : string {
		if (!class_exists($objectName) && !str_starts_with($objectName, '\\') && class_exists("\\Temma\\Cli\\$objectName"))
			return ("\\Temma\\Cli\\$objectName");
		return ($objectName);
	}
	/**
	 * Function called when the first parameter on the command line is 'help'.
	 * It extracts the name of the controller (and the action if given) and shows
	 * the related information.
	 * @param	bool	$showUsage	(optional) True to force usage display.
	 */
	static private function _showHelp(bool $showUsage=false) : void {
		array_shift($_SERVER['argv']);
		if (!$_SERVER['argv'] || $showUsage) {
			$s = "<h1 padding='2'>COMMA USAGE</h1>
<h2 line=''>Common usage</h2>
    <b>bin/comma</b> <color t='blue'>controller</color><faint>/</faint><color t='green'>action</color> <faint>[</faint>--<color t='yellow'>param1</color>=<color t='cyan'>value1</color><faint>] [</faint>--<color t='yellow'>flag</color><faint>]</faint>...<br />
    <b>bin/comma</b> <color t='blue'>controller</color><faint>/</faint><color t='green'>action</color><faint>/</faint><color t='cyan'>value1</color><faint>/</faint><color t='cyan'>value2</color>...<br />
        <faint>Parameters can be named (mapped to the parameters of the action method) or positional, like in a URL.</faint><br />
        <faint>Positional values can also be given as separate arguments: <b>bin/comma</b> <span textColor='blue'>controller</span>/<span textColor='green'>action</span> <span textColor='cyan'>value1</span> <span textColor='cyan'>value2</span></faint><br />
        <faint>Values starting with a dash must be preceded by a '--' marker: <b>bin/comma</b> <span textColor='blue'>Math</span>/<span textColor='green'>add</span> -- <span textColor='cyan'>-5</span></faint><br />

    <b>bin/comma</b> <color t='blue'>controller</color> <color t='green'>action</color>, <b>bin/comma</b> <color t='blue'>controller</color>:<color t='green'>action</color>, <b>bin/comma</b> <color t='blue'>controller</color>::<color t='green'>action</color><br />
        <faint>Alternative equivalent forms.</faint><br />

    <b>bin/comma</b> <color t='blue'>controller</color><br />
        <faint>If no action is given, the <span textColor='green'>__invoke()</span> method is executed.</faint><br />
        <faint>If the controller has a <span textColor='green'>__proxy()</span> method, it is executed systematically.</faint><br />
        <faint>If the requested action doesn't exist, but the controller has a <span textColor='green'>__call()</span> method, this method is executed.</faint><br />

    <b>bin/comma</b> <color t='blue'>Cache</color><faint>/</faint><color t='green'>clear</color><br />
        <faint>If the controller is not found and doesn't start with a backslash, it is searched in the <span textColor='blue'>\\Temma\\Cli</span> namespace (framework's built-in commands).</faint><br />


<h2 line='' marginTop='2'>Help</h2>
    <b>bin/comma</b><br />
    <b>bin/comma</b> <u>help</u><br />
        <faint>Shows this help.</faint><br /><br />

    <b>bin/comma</b> <u>help</u> <color t='blue'>controller</color><br />
        <faint>Shows the list of actions offered by the requested controller.</faint><br /><br />

    <b>bin.comma</b> <u>help</u> <color t='blue'>controller</color> <color t='red'>action</color><br />
        <faint>Shows the documentation of the requested action.</faint><br />";
			fprintf(STDERR, TµAnsi::style($s));
			exit(0);
		}
		$objectName = array_shift($_SERVER['argv']);
		[$objectName, $methodName, ] = self::_parseCommand($objectName);
		$objectName = self::_resolveObjectName($objectName);
		if ($methodName)
			array_unshift($_SERVER['argv'], $methodName);
		if (!class_exists($objectName)) {
			print(TµAnsi::color('red', "There is no avaiable controller named '$objectName'.\n"));
			exit(1);
		}
		// get controller info
		$reflect = new \ReflectionClass($objectName);
		print(TµAnsi::title1('COMMA HELP'));
		print(TµAnsi::title3("Controller: $objectName"));
		$notMethods = get_class_methods('\Temma\Web\Controller');
		$methods = $reflect->getMethods(\ReflectionMethod::IS_PUBLIC);
		$realMethods = [];
		foreach ($methods as $method) {
			if (in_array($method->name, $notMethods))
				continue;
			$realMethod = [
				'name'    => $method->getName(),
				'params'  => [],
				'comment' => $method->getDocComment(),
			];
			foreach ($method->getParameters() as $param) {
				$realMethod['params'][] = TµAnsi::color('green', $param->getName()) . TµAnsi::faint('=') . TµAnsi::color('blue', (string)$param->getType());
			}
			$realMethods[] = $realMethod;
		}
		// shows object info
		TµAnsi::setStyle('h4', bold: true, textColor: 'black');
		foreach ($realMethods as $method) {
			if ($_SERVER['argv'] && $method['name'] != $_SERVER['argv'][0])
				continue;
			print(TµAnsi::title4('Action: ' . $method['name']));
			print(' ' . TµAnsi::bold($method['name']) . ' ' . implode(' ', $method['params']) . "\n");
			if ($method['comment']) {
				$comment = preg_replace('/^\/[\*\s]*/', '', $method['comment']);
				$comment = preg_replace('/\n[\*\s]*/', "\n  ", $comment);
				$comment = preg_replace('/[\s\*\/]*$/', '', $comment);
				print(TµAnsi::faint(preg_replace('/\n\s*/', "\n  ", ' ' . $comment)) . "\n");
			}
			print("\n");
		}
	}
}

