<?php

/**
 * Framework
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2007-2026, Amaury Bouchard
 */

namespace Temma\Web;

use \Temma\Base\Log as TµLog;
use \Temma\Exceptions\Flow as TµFlowException;
use \Temma\Exceptions\Http as TµHttpException;
use \Temma\Exceptions\Framework as TµFrameworkException;
use \Temma\Exceptions\IO as TµIOException;

/**
 * Main framework management object.
 *
 * @see		\Temma\Web\Controller
 * @see		\Temma\Web\View
 */
class Framework {
	/** Version number of Temma's last tagged release. */
	const TEMMA_VERSION = '2.24.0';
	/** Name of the root action. */
	const CONTROLLERS_ROOT_ACTION = '__invoke';
	/** Name of the proxy action. */
	const CONTROLLERS_PROXY_ACTION = '__proxy';
	/** Old name of the proxy action. */
	const CONTROLLERS_OLD_PROXY_ACTION = '__clone';
	/** Name of the default action. */
	const CONTROLLERS_DEFAULT_ACTION = '__call';
	/** Name of controllers' init method. */
	const CONTROLLERS_INIT_METHOD = '__wakeup';
	/** Name of controllers' finalize method. */
	const CONTROLLERS_FINALIZE_METHOD = '__sleep';
	/** Name of plugins' preplugin method. */
	const PLUGINS_PREPLUGIN_METHOD = 'preplugin';
	/** Name of plugins' postplugin method. */
	const PLUGINS_POSTPLUGIN_METHOD = 'postplugin';
	/** Name of plugins' default plugin method. */
	const PLUGINS_PLUGIN_METHOD = 'plugin';
	/** Default extension of template files. */
	const TEMPLATE_EXTENSION = '.tpl';
	/** Maximum recursion depth when searching for routes. */
	const ROUTE_MAX_DEPTH = 4;
	/** Name of the template variable that will contain data automatically imported from configuration. */
	const AUTOIMPORT_VARIABLE = 'conf';
	/** Name of the default data source. */
	const DEFAULT_DATASOURCE = 'db';
	/** Loader object. */
	private ?\Temma\Base\Loader $_loader = null;
	/** Configuration object. */
	private ?\Temma\Web\Config $_config = null;
	/** List of data sources. */
	private ?\Temma\Utils\Registry $_dataSources = null;
	/** Session object. */
	private ?\Temma\Base\Session $_session = null;
	/** Request object. */
	private ?\Temma\Web\Request $_request = null;
	/** Response object. */
	private ?\Temma\Web\Response $_response = null;
	/** "neutral" controller object. */
	private ?\Temma\Web\Controller $_executorController = null;
	/** Name of the executed controller. */
	private ?string $_controllerName = null;
	/** Name of the object corresponding to the controller. */
	private ?string $_objectControllerName = null;
	/** Name of the executed action. */
	private ?string $_actionName = null;
	/** Reflexion object over the controller (for checking purposes). */
	private ?\ReflectionClass $_controllerReflection = null;

	/**
	 * Constructor. Framework init: read the configuration, connect to data sources, create the session.
	 * @param	?\Temma\Base\Loader	$loader	(optional) Loader object. (defaults to null)
	 */
	public function __construct(?\Temma\Base\Loader $loader=null) {
		// extraction of request parameters
		$this->_request = $loader['request'] ?? new \Temma\Web\Request();
		// create the response object
		$this->_response = $loader['response'] ?? new \Temma\Web\Response();
		// load the configuration, log system init
		if (isset($loader['config']))
			$this->_config = $loader['config'];
		else
			$this->_loadConfig();
		// create the loader object (dependency injection container)
		if ($loader) {
			$this->_loader = $loader;
			$this->_loader['config'] ??= $this->_config;
			$this->_loader['request'] ??= $this->_request;
			$this->_loader['response'] ??= $this->_response;
			$this->_loader['temma'] ??= $this;
		} else {
			$loaderName = $this->_config->loader;
			$this->_loader = new $loaderName([
				'config'   => $this->_config,
				'request'  => $this->_request,
				'response' => $this->_response,
				'temma'    => $this,
			]);
		}
		// inject the loader into the DataFilter
		\Temma\Utils\DataFilter::setLoader($this->_loader);
		// configure the loader with the defined configuration (preload, aliases and prefixes)
		if (isset($this->_config->loaderPreload))
			$this->_loader->set($this->_config->loaderPreload);
		if (isset($this->_config->loaderAliases))
			$this->_loader->alias($this->_config->loaderAliases);
		if (isset($this->_config->loaderPrefixes))
			$this->_loader->prefix($this->_config->loaderPrefixes);
		// initialization of the log system
		$this->_configureLog();
		// check the requested URL and log it
		if ($_SERVER['REQUEST_URI'] == '/index.php') {
			TµLog::log('Temma/Web', 'DEBUG', "Requested URL '/index.php', redirecting to '/'.");
			header("Location: /");
			exit();
		} else if (($_SERVER['REQUEST_URI'] ?? null))
			TµLog::log('Temma/Web', 'DEBUG', "Processing URL '" . $_SERVER['REQUEST_URI'] . "'.");
		// connect to data sources and add them to the loader
		$this->_dataSources = new \Temma\Utils\Registry();
		foreach ($this->_config->dataSources as $name => $dsParam) {
			$dataSource = \Temma\Base\Datasource::metaFactory($dsParam);
			$this->_dataSources[$name] = $dataSource;
			if (!in_array($name, ['config', 'request', 'response', 'temma', 'session', 'dataSources', 'controller']))
				$this->_loader[$name] = $dataSource;
		}
		$this->_loader['dataSources'] = $this->_dataSources;
		// get the session if needed
		if ($this->_config->enableSessions && !isset($this->_loader['session'])) {
			$sessionSource = (isset($this->_config->sessionSource) && isset($this->_dataSources[$this->_config->sessionSource])) ?
					 $this->_dataSources[$this->_config->sessionSource] : null;
			if ((!$sessionSource || !$sessionSource->isEnabled()) &&
			    ($this->_config->sessionDuration != \Temma\Web\Config::SESSION_DURATION))
				TµLog::log('Temma/Web', 'NOTE', "The 'sessionDuration' parameter is ignored with native PHP sessions (no 'sessionSource' defined).");
			$this->_session = \Temma\Base\Session::factory($sessionSource, $this->_config->sessionName, $this->_config->sessionDuration,
			                                               $this->_config->cookieDomain, $this->_config->sessionSecure);
			$this->_loader['session'] = $this->_session;
			// manage flash variables
			$flash = $this->_session->extractPrefix('__');
			$this->_response->addData($flash);
		}
	}
	/**
	 * In case of automatic configuration (using a generated configuration object), this method store the configuration object.
	 * @param	\Temma\Web\Config	$config	The configuration object to use.
	 * @see		Temma/bin/configObjectGenerator.php
	 */
	public function setConfig(\Temma\Web\Config $config)  : void {
		$this->_config = $config;
		$this->_loader->set('config', $config);
	}
	/**
	 * Starts the execution flow: extract request parameters, initialize variables, pre-plugins/controller/post-plugins execution.
	 * @param	?bool	$processView	(optional) Set to false or null to avoid processing of the view (or redirection). Defaults to true.
	 *					- false: returns an associative array of data (the template variables) or a string if a redirection was defined.
	 *					- null: returns null.
	 *					- true: the view or the redirection is processed.
	 * @param	bool	$sendHeaders	(optional) Set to false to avoid sending headers (and the redirection). Defaults to true.
	 * @return	null|string|array	Null by default, or a string (for a redirection) or an associative array of data if
	 *					$processView is false.
	 * @throws	\Temma\Exceptions\Http	If the requested controller or action can't be executed (404 error for a
	 *					refused name or URL), or if an HTTP error was defined.
	 * @throws	\Temma\Exceptions\Application	If the controller throws an application exception.
	 * @throws	\Temma\Exceptions\Framework	If no view or no template can be used, or if the output doesn't match the
	 *					output contract.
	 */
	public function process(?bool $processView=true, bool $sendHeaders=true) : null|string|array {
		/* ********** INIT ********** */
		// create the executor controller if needed
		$this->_executorController = $this->_executorController ?? new \Temma\Web\Controller($this->_loader);
		// variables init
		$this->_executorController['URL'] = $this->_request->getPathInfo();
		$this->_executorController['CONTROLLER'] = $this->_request->getController();
		$this->_executorController['ACTION'] = $this->_request->getAction();
		// import of "autoimport" variables defined in the configuration file
		$this->_executorController[self::AUTOIMPORT_VARIABLE] = $this->_config->autoimport;

		/* ********** NAME OF CONTROLLER/ACTION ********** */
		// the controller and action names given on the URL can't contain a namespace (object names are not accepted
		// from the URL; namespaced controllers can only be set by the configuration, routes or plugins); the check is
		// done on the names of the URL, not on the names set by plugins (also when the process is rebooted); control
		// characters are refused too (they could forge lines in the log files); the URLs with dot segments ("." or "..")
		// are refused (the web server resolves them before applying its rules: "/admin/purge/../../pub" would execute
		// the "purge" action of the "admin" controller, while the web server sees the "/pub" URL)
		if ($this->_request->isUrlNamespaced() || $this->_request->hasUrlDotSegment() ||
		    preg_match('/[\x00-\x1F\x7F]/', ($this->_request->getController() ?? '') . ($this->_request->getAction() ?? ''))) {
			$message = 'Bad URL ' . json_encode($this->_request->getPathInfo(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . ' (namespaces in the controller and action names, dot segments and control characters are not allowed).';
			TµLog::log('Temma/Web', 'NOTE', $message);
			throw new TµHttpException($message, 404);
		}
		$this->_setControllerName();
		$this->_setActionName();

		/* ********** PRE-PLUGINS ********** */
		TµLog::log('Temma/Web', 'DEBUG', "Processing of pre-process plugins.");
		$execStatus = \Temma\Web\Controller::EXEC_FORWARD;
		// the global pre-plugins are executed first (they may rewrite the URL, like the Language and KebabCaseUrl
		// plugins); then the pre-plugins specific to the controller and to the action are listed with the final names
		$prePlugins = $this->_generatePluginsList('pre', true);
		$specificPrePlugins = false;
		// processing of pre-plugins
		while (true) {
			if (($pluginName = current($prePlugins)) === false) {
				if ($specificPrePlugins)
					break;
				$specificPrePlugins = true;
				$prePlugins = $this->_generatePluginsList('pre', false);
				continue;
			}
			next($prePlugins);
			if (empty($pluginName))
				continue;
			// execution of the pre-plugin
			try {
				$execStatus = $this->_execPlugin($pluginName, 'pre');
			} catch (TµFlowException $fe) {
				$execStatus = $fe->getCode();
			}
			// if asked for, stops all processing and quit immediately
			if ($execStatus === \Temma\Web\Controller::EXEC_QUIT) {
				TµLog::log('Temma/Web', 'DEBUG', "Premature but wanted end of processing.");
				return (($processView === false) ? $this->_response->getData() : null);
			}
			// re-compute controller/action names (is case of the plugin modified the controller, the action,
			// the default namespace, or the include paths)
			$this->_setControllerName();
			$this->_setActionName();
			// check the execution status returned by the plugin
			if ($execStatus === \Temma\Web\Controller::EXEC_STOP ||
			    $execStatus === \Temma\Web\Controller::EXEC_HALT) {
				// stops pre-plugins processing
				break;
			} else if ($execStatus === \Temma\Web\Controller::EXEC_RESTART) {
				// restarts all pre-plugins execution
				$prePlugins = $this->_generatePluginsList('pre', true);
				$specificPrePlugins = false;
			} else if ($execStatus === \Temma\Web\Controller::EXEC_REBOOT) {
				// restarts the execution from the very beginning
				$this->process($processView, $sendHeaders);
				return (($processView === false) ? $this->_response->getData() : null);
			}
		}
		// an EXEC_HALT status goes straight to the response (redirection, HTTP error or view), without checking nor
		// executing the controller
		if ($execStatus === \Temma\Web\Controller::EXEC_HALT)
			return ($this->_manageResponse($processView, $sendHeaders));
		// an EXEC_STOP status only stops the pre-plugins phase: the processing continues with the
		// controller (unlike EXEC_HALT, which goes straight to the response)
		if ($execStatus === \Temma\Web\Controller::EXEC_STOP)
			$execStatus = \Temma\Web\Controller::EXEC_FORWARD;

		/* ********** CONTROLLER ********** */
		if ($this->_controllerReflection->getName() == 'Temma\Web\Controller')
			throw new TµHttpException("The requested page doesn't exists.", 404);
		if (!$execStatus) { // $execStatus === \Temma\Web\Controller::EXEC_FORWARD || $execStatus === \Temma\Web\Controller::EXEC_FORWARD_THROWABLE
			do {
				// process the controller
				TµLog::log('Temma/Web', 'DEBUG', "Controller processing.");
				try {
					$execStatus = $this->_executorController->_subProcess($this->_objectControllerName, $this->_actionName);
				} catch (TµFlowException $fe) {
					$execStatus = $fe->getCode();
				}
			} while ($execStatus === \Temma\Web\Controller::EXEC_RESTART);
			// if asked, restarts the execution from the very beginning
			if ($execStatus === \Temma\Web\Controller::EXEC_REBOOT) {
				$this->process($processView, $sendHeaders);
				return (($processView === false) ? $this->_response->getData() : null);
			}
			// if asked for, stops all processing and quit immediately
			if ($execStatus === \Temma\Web\Controller::EXEC_QUIT) {
				TµLog::log('Temma/Web', 'DEBUG', "Premature but wanted end of processing.");
				return (($processView === false) ? $this->_response->getData() : null);
			}
		}
		// an EXEC_HALT status goes straight to the response, without post-plugins
		if ($execStatus === \Temma\Web\Controller::EXEC_HALT)
			return ($this->_manageResponse($processView, $sendHeaders));
		// an EXEC_STOP status only stops the controller phase: the processing continues with the
		// post-plugins (unlike EXEC_HALT, which goes straight to the response)
		if ($execStatus === \Temma\Web\Controller::EXEC_STOP)
			$execStatus = \Temma\Web\Controller::EXEC_FORWARD;

		/* ********** POST-PLUGINS ********** */
		if (!$execStatus) { // $execStatus === \Temma\Web\Controller::EXEC_FORWARD || $execStatus === \Temma\Web\Controller::EXEC_FORWARD_THROWABLE
			TµLog::log('Temma/Web', 'DEBUG', "Processing of post-process plugins.");
			// generate the list of post-plugins
			$postPlugins = $this->_generatePluginsList('post');
			// processing of post-plugins
			while (($pluginName = current($postPlugins)) !== false) {
				next($postPlugins);
				if (empty($pluginName))
					continue;
				// execution of the post-plugin
				try {
					$execStatus = $this->_execPlugin($pluginName, 'post');
				} catch (TµFlowException $fe) {
					$execStatus = $fe->getCode();
				}
				// if asked for, stops all processing and quit immediately
				if ($execStatus === \Temma\Web\Controller::EXEC_QUIT) {
					TµLog::log('Temma/Web', 'DEBUG', "Premature but wanted end of processing.");
					return (($processView === false) ? $this->_response->getData() : null);
				}
				// if asked, restarts the execution from the very beginning
				if ($execStatus === \Temma\Web\Controller::EXEC_REBOOT) {
					$this->process($processView, $sendHeaders);
					return (($processView === false) ? $this->_response->getData() : null);
				}
				// if asked, stops pre-plugins processing
				if ($execStatus === \Temma\Web\Controller::EXEC_STOP ||
				    $execStatus === \Temma\Web\Controller::EXEC_HALT) {
					break;
				}
				// if asked, restarts all post-plugins execution
				// si demandé, reprise des traitements de tous les post-plugins
				if ($execStatus === \Temma\Web\Controller::EXEC_RESTART) {
					$this->_setControllerName();
					$this->_setActionName();
					$postPlugins = $this->_generatePluginsList('post');
				}
			}
		}

		/* ********** RESPONSE ********** */
		return ($this->_manageResponse($processView, $sendHeaders));
	}
	/**
	 * Returns the path to the HTML page corresponding to an HTTP error code.
	 * @param	int	$code	The HTTP error code.
	 * @return	?string	The path to the file, or null if it's not defined.
	 */
	public function getErrorPage(int $code)  : ?string {
		$errorPages = $this->_config->errorPages;
		if (isset($errorPages[$code]) && !empty($errorPages[$code]))
			return ($this->_config->webPath . '/' . $errorPages[$code]);
		if (isset($errorPages['default']) && !empty($errorPages['default']))
			return ($this->_config->webPath . '/' . $errorPages['default']);
		return (null);
	}

	/* ********** GETTERS ********** */
	/**
	 * Returns the loader.
	 * @return	?\Temma\Base\Loader	The current loader object.
	 */
	public function getLoader() : ?\Temma\Base\Loader {
		return ($this->_loader);
	}
	/**
	 * Returns the controller object name.
	 * @return	string	The object controller name.
	 */
	public function getControllerName() : string {
		return ($this->_objectControllerName);
	}
	/**
	 * Returns the action name.
	 * @return	string	The action name.
	 */
	public function getActionName() : string {
		return ($this->_actionName);
	}

	/* ********** PRIVATE METHODS ********** */
	/**
	 * Load the configuration file.
	 * @throws	\Temma\Exceptions\Framework	If the file is not readable and well-formed.
	 */
	private function _loadConfig() : void {
		// fetch the path to the application root path
		$appPath = realpath(dirname($_SERVER['SCRIPT_FILENAME']) . '/..');
		if (empty($appPath) || !is_dir($appPath))
			throw new TµFrameworkException("Unable to find application's root path.", TµFrameworkException::CONFIG);
		// read the configuration
		$this->_config = new \Temma\Web\Config($appPath);
		$this->_config->readConfigurationFile();
	}
	/** Configure the log system. */
	private function _configureLog() : void {
		$logPath = $this->_config->logPath;
		$logManager = $this->_config->logManager;
		// check if the log is disabled
		if (!$logPath && !$logManager) {
			TµLog::disable();
			return;
		}
		// check if a log file was set
		if ($logPath)
			TµLog::setLogFile($logPath);
		// check if a log manager was set
		if ($logManager) {
			if (is_string($logManager))
				$logManager = [$logManager];
			foreach ($logManager as $managerName) {
				// check if the object exists and implements the right interface
				try {
					$manager = $this->_loader->get($managerName);
					if (!is_a($manager, '\Temma\Web\LogManager'))
						throw new TµFrameworkException("Log manager '$managerName' doesn't implements \Temma\Web\LogManager interface.", TµFrameworkException::CONFIG);
					TµLog::addCallback(function($traceId, $text, $priority, $class) use ($manager) {
						$manager->log($traceId, $text, $priority, $class);
					});
				} catch (\Throwable $re) {
					throw new TµFrameworkException("Log manager '$managerName' doesn't exist.", TµFrameworkException::CONFIG);
				}
			}
		}
		// manage log thresholds
		$logLevels = $this->_config->logLevels;
		$usedLogLevels = TµLog::checkLogLevel($logLevels);
		if (!$usedLogLevels && is_array($logLevels)) {
			$usedLogLevels = [];
			foreach ($logLevels as $class => $level) {
				if (($level = TµLog::checkLogLevel($level)))
					$usedLogLevels[$class] = $level;
			}
		}
		if (!$usedLogLevels)
			$usedLogLevels = \Temma\Web\Config::LOG_LEVEL;
		TµLog::setThreshold($usedLogLevels);
		// manage buffering log thresholds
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

	/* ********** CONTROLLERS/PLUGINS LOADING ********** */
	/**
	 * Define the name of the loaded controller
	 * @throws	\Temma\Exceptions\Http	If the controller doesn't exist.
	 */
	private function _setControllerName() : void {
		$this->_controllerName = $this->_request->getController();
		if (!empty($proxyName = $this->_config->proxyController)) {
			// a proxy controller was defined
			$this->_objectControllerName = $proxyName;
		} else if (empty($this->_controllerName = $this->_request->getController())) {
			// no requested controller, use the root controller
			TµLog::log('Temma/Web', 'INFO', "No controller defined, use the root controller.");
			$this->_objectControllerName = $this->_config->rootController;
		} else {
			// a usable controller was defined on the URL
			// check if the requested controller is a virtual controller (managed by a route)
			$routeName = $this->_config->routes[$this->_controllerName] ?? null;
			if ($routeName) {
				TµLog::log('Temma/Web', 'INFO', "Routing '" . $this->_controllerName . "' to '$routeName'.");
				$this->_objectControllerName = $routeName;
			} else {
				// check controller name
				$lastBackslashPos = strrpos($this->_controllerName, '\\');
				if ($lastBackslashPos === false) {
					// there is no namespace
					// checks that the controller name's first letter is in lower case
					$firstLetter = substr($this->_controllerName, 0, 1);
					if ($firstLetter != lcfirst($firstLetter)) {
						TµLog::log('Temma/Web', 'NOTE', "Bad name for controller '" . $this->_controllerName . "' (must start with a lower-case character).");
						throw new TµHttpException("Bad name for controller '" . $this->_controllerName . "' (must start with a lower-case character).", 404);
					}
					// ensure the controller object's name starts with an upper-case letter
					$this->_objectControllerName = ucfirst($this->_controllerName);
				} else {
					// there is a namespace
					// ensure the controller object's name starts with an upper-case letter
					$this->_objectControllerName = substr($this->_controllerName, 0, $lastBackslashPos + 1) .
								       ucfirst(substr($this->_controllerName, $lastBackslashPos + 1));
				}
			}
			// management of the suffix
			$controllersSuffix = $this->_config->controllersSuffix;
			if (!empty($controllersSuffix) && substr($this->_objectControllerName, -strlen($controllersSuffix)) != $controllersSuffix)
				$this->_objectControllerName .= $controllersSuffix;
		}
		if (empty($this->_objectControllerName)) {
			// no requested controller, use the default controller
			TµLog::log('Temma/Web', 'INFO', "No controller found, use the default controller.");
			$this->_objectControllerName = $this->_config->defaultController;
			if (empty($this->_objectControllerName)) {
				TµLog::log('Temma/Web', 'ERROR', "No defined controller.");
				throw new TµHttpException("No defined controller.", 404);
			}
		}
		// if the controller object's name doesn't start with a backslash, prepend the default namespace
		$this->_objectControllerName = $this->_addDefaultNamespace($this->_objectControllerName);
		// check that the controller object exists
		try {
			$this->_controllerReflection = new \ReflectionClass($this->_objectControllerName);
		} catch (\ReflectionException $e) {
			// the requested controller object doesn't exist, use the default controller
			//TµLog::log('Temma/Web', 'ERROR', "No controller object '" . $this->_objectControllerName . "'.");
			//throw new \Temma\Exceptions\Http("No controller object '" . $this->_objectControllerName . "'.", 404);
			$this->_objectControllerName = $this->_addDefaultNamespace($this->_config->defaultController);
			$this->_controllerReflection = new \ReflectionClass($this->_objectControllerName);
		}
		// check how the controller name is spelled
		if ($this->_controllerReflection->getName() !== trim($this->_objectControllerName, '\ '))
			throw new TµHttpException("Bad name for controller '" . $this->_controllerName . "'.", 404);
		// the command-line controllers of Temma (\Temma\Cli namespace) can't be executed by the web framework
		if (str_starts_with($this->_controllerReflection->getName(), 'Temma\\Cli\\')) {
			$message = "Command-line controller '" . $this->_controllerReflection->getName() . "' can't be executed on the web.";
			TµLog::log('Temma/Web', 'NOTE', $message);
			throw new TµHttpException($message, 404);
		}
	}
	/**
	 * Prepend the default namespace to a controller object name which doesn't start with a backslash.
	 * @param	string	$objectName	Name of the controller object.
	 * @return	string	The full name of the controller object.
	 */
	private function _addDefaultNamespace(string $objectName) : string {
		if (str_starts_with($objectName, '\\'))
			return ($objectName);
		$defaultNamespace = rtrim(($this->_config->defaultNamespace ?? ''), '\\');
		return ("$defaultNamespace\\" . $objectName);
	}
	/**
	 * Generate the list of pre- or post-plugins.
	 * @param	string	$type	'pre' or 'post'.
	 * @param	?bool	$global	(optional) True to get only the global plugins, false to get only the plugins specific to the
	 *				controller and to the action. Null (default) to get all the plugins.
	 * @return	array	List of plugin names.
	 */
	private function _generatePluginsList(string $type, ?bool $global=null) : array {
		$plugins = $this->_config->plugins ?? [];
		$result = [];
		// loop on plugin configuration entries
		foreach ($plugins as $pluginKey => $pluginData) {
			if (!is_string($pluginKey))
				continue;
			$pluginData = is_array($pluginData) ? $pluginData : [$pluginData];
			// global list of preplugins
			if ($pluginKey == "_$type") {
				if ($global !== false)
					$result = array_merge($result, $pluginData);
				continue;
			}
			if ($global === true)
				continue;
			// controller-specific configuration, or inverse controller-specific configuration
			$inverse = false;
			if (str_starts_with($pluginKey, '-')) {
				$inverse = true;
				$pluginKey = mb_substr($pluginKey, 1);
			}
			// (the key is the full name of the controller object, with or without leading backslash, or the name of the
			// controller as given on the URL)
			$keyMatches = ((ltrim($pluginKey, '\\') == ltrim(($this->_objectControllerName ?? ''), '\\')) ||
			               $pluginKey == $this->_controllerName);
			if ($keyMatches != $inverse) {
				// loop on controller configuration
				foreach ($pluginData as $subKey => $subData) {
					if (!is_string($subKey))
						continue;
					$subData = is_array($subData) ? $subData : [$subData];
					if ($subKey == "_$type") {
						// controller-specific preplugin list
						$result = array_merge($result, $subData);
					} else if (isset($subData["_$type"]) &&
					           ($subKey == $this->_actionName ||
					            (str_starts_with($subKey, '-') && mb_substr($subKey, 1) != $this->_actionName))) {
						// action-specific plugin list, or inverse action-specific plugin list
						$list = is_array($subData["_$type"]) ? $subData["_$type"] : [$subData["_$type"]];
						$result = array_merge($result, $list);
					}
				}
				continue;
			}
		}
		TµLog::log('Temma/Web', 'DEBUG', $result ? ("List of $type plugins: " . print_r($result, true)) : "No $type plugins.");
		return ($result);
	}
	/**
	 * Execute a plugin.
	 * The method dedicated to the type of plugin is called (preplugin() or postplugin()) if the plugin has it;
	 * otherwise its generic plugin() method is called. These methods may be defined by the plugin object or
	 * inherited from one of its parents (the empty methods of \Temma\Web\Plugin are never called).
	 * @param	string	$pluginName	Name of the plugin object.
	 * @param	string	$pluginType	Type of plugin ('pre' or 'post').
	 * @return	int	Plugin execution status.
	 * @throws	\Temma\Exceptions\Http	If the plugin doesn't exist, is not a plugin object, or has no method to execute.
	 * @throws	\Temma\Exceptions\Flow	If the plugin throws a Flow exception.
	 */
	private function _execPlugin(string $pluginName, string $pluginType) : ?int {
		TµLog::log('Temma/Web', 'INFO', "Executing plugin '$pluginName'.");
		$methodName = ($pluginType === 'pre') ? self::PLUGINS_PREPLUGIN_METHOD : self::PLUGINS_POSTPLUGIN_METHOD;
		// if the plugin object's name doesn't start with a backslash, prepend the default namespace
		if ($pluginName[0] != '\\') {
			$defaultNamespace = rtrim(($this->_config->defaultNamespace ?? ''), '\\');
			$pluginName = "$defaultNamespace\\$pluginName";
		}
		// check that the plugin exists
		if (!class_exists($pluginName)) {
			// can't find the object, try with the default namespace
			$defaultNamespace = $this->_config->defaultNamespace;
			$fullPluginName = "$defaultNamespace\\" . $pluginName;
			if (empty($defaultNamespace) || !class_exists($fullPluginName)) {
				TµLog::log('Temma/Web', 'ERROR', "Plugin '$pluginName' doesn't exist.");
				throw new TµHttpException("Plugin '$pluginName' doesn't exist.", 500);
			}
			$pluginName = $fullPluginName;
		}
		// check object's type
		if (!is_subclass_of($pluginName, '\Temma\Web\Plugin')) {
			TµLog::log('Temma/Web', 'ERROR', "Plugin '$pluginName' is not a subclass of \\Temma\\Web\\Plugin.");
			throw new TµHttpException("Plugin '$pluginName' is not a subclass of \\Temma\\Web\\Plugin.", 500);
		}
		// define the plugin method that must be called: the one dedicated to the type of plugin, or the generic one
		if (!$this->_hasPluginMethod($pluginName, $methodName)) {
			$methodName = self::PLUGINS_PLUGIN_METHOD;
			if (!$this->_hasPluginMethod($pluginName, $methodName)) {
				TµLog::log('Temma/Web', 'ERROR', "Plugin '$pluginName' has no executable '$pluginType' method.");
				throw new TµHttpException("Plugin '$pluginName' has no executable '$pluginType' method.", 500);
			}
		}
		// plugin instanciation
		$plugin = new $pluginName($this->_loader, $this->_executorController);
		// define plugin as the controller in the loader
		$this->_loader['controller'] = $plugin;
		// plugin execution
		$pluginReturn = $plugin->$methodName();
		return ($pluginReturn);
	}
	/**
	 * Tell if a plugin has an executable plugin method: a method defined by the plugin object itself or inherited
	 * from one of its parents, but not one of the empty methods of \Temma\Web\Plugin.
	 * @param	string	$pluginName	Name of the plugin object (subclass of \Temma\Web\Plugin).
	 * @param	string	$methodName	Name of the method ('preplugin', 'postplugin' or 'plugin').
	 * @return	bool	True if the method can be executed.
	 */
	private function _hasPluginMethod(string $pluginName, string $methodName) : bool {
		$reflector = new \ReflectionMethod($pluginName, $methodName);
		return ($reflector->getDeclaringClass()->getName() !== \Temma\Web\Plugin::class);
	}

	/* ********** ACTION ********** */
	/**
	 * Define the name of the action to execute.
	 * @throws	\Temma\Exceptions\Http	If the requested action doesn't exist.
	 */
	private function _setActionName() : void {
		if (empty($this->_actionName = $this->_request->getAction()))
			$this->_actionName = self::CONTROLLERS_ROOT_ACTION;
		else if (in_array(mb_strtolower($this->_actionName), [self::PLUGINS_PREPLUGIN_METHOD, self::PLUGINS_POSTPLUGIN_METHOD, self::PLUGINS_PLUGIN_METHOD], true) &&
		         is_a($this->_objectControllerName, '\Temma\Web\Plugin', true)) {
			// (the names of PHP methods are case-insensitive)
			TµLog::log('Temma/Web', 'NOTE', "Try to execute a plugin method as an action on the controller '" . $this->_objectControllerName . "'.");
			throw new TµHttpException("Try to execute a plugin method as an action on the controller '" . $this->_objectControllerName . "'.", 404);
		}
	}

	/* ********** VIEW ********** */
	/**
	 * Manage the response: HTTP error, redirection, returned data or view.
	 * @param	?bool	$processView	False to return the data (the template variables) or the redirection URL, null
	 *					to return null (the redirection is not sent), true to process the view or the
	 *					redirection.
	 * @param	bool	$sendHeaders	False to avoid sending the HTTP headers (a redirection is then not sent).
	 * @return	null|string|array	Null by default, or a string (for a redirection) or an associative array of data if
	 *					$processView is false.
	 * @throws	\Temma\Exceptions\Http	If an HTTP error was defined.
	 * @throws	\Temma\Exceptions\Framework	If no view or no template can be used, or if the output doesn't match the
	 *					output contract.
	 */
	private function _manageResponse(?bool $processView, bool $sendHeaders) : null|string|array {
		// management of HTTP errors
		$httpError = $this->_response->getHttpError();
		if (isset($httpError)) {
			// client errors (HTTP 4xx) are not malfunctions of the application (NOTE level)
			$logLevel = (($httpError >= 400) && ($httpError < 500)) ? 'NOTE' : 'ERROR';
			TµLog::log('Temma/Web', $logLevel, "HTTP error '$httpError': " . $this->_request->getController() . '/' . $this->_request->getAction());
			throw new TµHttpException("HTTP error.", $httpError);
		}
		// management of redirection if needed
		$url = $this->_response->getRedirection();
		if (!empty($url)) {
			TµLog::log('Temma/Web', 'DEBUG', "Redirecting to '$url'.");
			// the redirection is not sent if the view is not processed: the URL is returned (or null)
			if ($processView !== true)
				return (($processView === false) ? $url : null);
			// without HTTP headers (tests), the redirection is not sent
			if (!$sendHeaders)
				return (null);
			// send the redirection code (301, 302, 303, 307... 302 if the defined code is not a redirection code) and the URL
			$httpCode = $this->_response->getHttpCode();
			http_response_code(($httpCode >= 300 && $httpCode < 400) ? $httpCode : 302);
			header("Location: $url");
			exit();
		}
		// return data if asked
		if ($processView === false)
			return ($this->_response->getData());
		if ($processView === null)
			return (null);
		// load the view object
		$view = $this->_loadView();
		if ($view === false)
			return (null);
		// init the view
		$this->_initView($view);
		// send HTTP headers
		if ($sendHeaders) {
			TµLog::log('Temma/Web', 'DEBUG', "Writing of response headers.");
			$view->sendHeaders($this->_response->getHeaders());
		}
		// send data body
		TµLog::log('Temma/Web', 'DEBUG', "Writing of response body.");
		$view->sendBody();
		return (null);
	}
	/**
	 * Load the view.
	 * @return	false|\Temma\Web\View	Instance of the requested view, or false if the view has been disabled.
	 * @throws	\Temma\Exceptions\Framework	If no view can be loaded.
	 * @throws	\Temma\Exceptions\FlowQuit	If the view was explicitely deactivated in the response.
	 */
	private function _loadView() : false|\Temma\Web\View {
		$name = $this->_response->getView();
		// manage view disabling
		if ($name === false) {
			TµLog::log('Temma/Web', 'DEBUG', "View is disabled.");
			return (false);
		}
		// manage undefined view
		if (!$name) {
			// no defined view, use the default view
			$name = $this->_config->defaultView ?: \Temma\Web\Config::DEFAULT_VIEW;
			TµLog::log('Temma/Web', 'DEBUG', "Using default view '$name'.");
		}
		// manage Temma's standard views
		if (str_starts_with($name, '~')) {
			$name = '\Temma\Views\\' . mb_substr($name, 1);
			TµLog::log('Temma/Web', 'DEBUG', "Using Temma standard view '$name'.");
		}
		// force namespace
		if (!str_starts_with($name, '\\'))
			$name = "\\$name";
		// load the view
		if (class_exists($name) && is_subclass_of($name, '\Temma\Web\View')) {
			TµLog::log('Temma/Web', 'INFO', "Loading view '$name'.");
			return (new $name($this->_dataSources, $this->_config, $this->_response));
		}
		// the view doesn't exist
		TµLog::log('Temma/Web', 'ERROR', "Unable to instantiate view '$name'.");
		throw new TµFrameworkException("Unable to load any view.", TµFrameworkException::NO_VIEW);
	}
	/**
	 * View init.
	 * @param	\Temma\Web\View		$view	The view object.
	 * @throws	\Temma\Exceptions\Framework	If no template could be used.
	 */
	private function _initView(\Temma\Web\View $view) : void {
		if ($view->useTemplates()) {
			$template = $this->_response->getTemplate();
			if (empty($template)) {
				$controller = $this->_controllerName ? $this->_controllerName : $this->_objectControllerName;
				$action = $this->_actionName ? $this->_actionName : self::CONTROLLERS_PROXY_ACTION;
				$template = ltrim($controller, '\\') . '/' . $action . self::TEMPLATE_EXTENSION;
			}
			$templatePrefix = trim(($this->_response->getTemplatePrefix() ?? ''), '/');
			if (!empty($templatePrefix))
				$template = $templatePrefix . '/' . $template;
			TµLog::log('Temma/Web', 'DEBUG', "Initializing view '" . get_class($view) . "' with template '$template'.");
			try {
				$view->setTemplate($this->_config->templatesPath, $template);
			} catch (TµIOException $ie) {
				TµLog::log('Temma/Web', 'ERROR', "No usable template.");
				throw new TµFrameworkException("No usable template.", TµFrameworkException::NO_TEMPLATE);
			}
		}
		$view->init();
	}
}

