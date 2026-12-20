<?php

/**
 * Mcp
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-ctrl_mcp
 */

namespace Temma\Controllers;

use \Temma\Base\Log as TµLog;
use \Temma\Attributes\Auth as TµAuth;
use \Temma\Attributes\Mcp as TµMcp;
use \Temma\Attributes\Check\Files as TµCheckFiles;
use \Temma\Attributes\Check\Get as TµCheckGet;
use \Temma\Attributes\Check\Output as TµCheckOutput;
use \Temma\Attributes\Check\Params as TµCheckParams;
use \Temma\Attributes\Check\Payload as TµCheckPayload;
use \Temma\Attributes\Check\Post as TµCheckPost;
use \Temma\Exceptions\Application as TµApplicationException;
use \Temma\Exceptions\Flow as TµFlowException;
use \Temma\Exceptions\Framework as TµFrameworkException;
use \Temma\Exceptions\IO as TµIOException;
use \Temma\Utils\DataFilter as TµDataFilter;

/**
 * Controller which turns a Temma application into an MCP server (Model Context Protocol), over the Streamable
 * HTTP transport. The actions of the application which have the \Temma\Attributes\Mcp attribute are the tools
 * of the server.
 *
 * Only the tools are supported (no resources, no prompts), with the revision "2026-07-28" of the protocol, which
 * is stateless (no initialization, no session). Every response is a single JSON document.
 *
 * A server is declared by a route to this controller:
 * ```php
 * 'routes' => [
 *     'mcp' => '\Temma\Controllers\Mcp',
 * ],
 * ```
 * or, for a URL with several levels, by a route of the Router plugin, defined for every HTTP method:
 * ```php
 * 'x-router' => [
 *     '*:/api/mcp' => '\Temma\Controllers\Mcp::__invoke',
 * ],
 * ```
 * If the application has a suffix for its controllers ("application.controllersSuffix"), the framework adds it to
 * the name of this controller too: the server must then be a controller of the application which extends this one
 * (`class McpController extends \Temma\Controllers\Mcp { }`, with the "Controller" suffix, is reachable at "/mcp").
 *
 * The servers are configured in the "x-mcp" extra-configuration. The keys which don't start with a slash are
 * the general configuration, shared by all the servers:
 * - namespace:      Namespace of the controllers which contain the tools. If it starts with a backslash, it is
 *                   used as is; otherwise it is added to the default namespace of the application
 *                   ("application.defaultNamespace"). Only the classes of this namespace are searched (not the
 *                   ones of its sub-namespaces).
 * - cacheSource:    Name of the data source used to cache the list of tools ("cache" by default, if this data
 *                   source exists). It must manage a data lifetime (Memcache, Redis or Sql).
 * - ttl:            Lifetime of the list of tools, in seconds (300 by default), in the cache and for the clients.
 *                   With 0, the cache is not used: the list is generated for each request.
 * - name:           Name of the server (by default, the host name followed by the URL of the server).
 * - version:        Version of the server (by default, the version of Temma).
 * - instructions:   Text given to the language models, to explain how to use the server.
 * - allowedOrigins: List of the accepted values of the "Origin" HTTP header (requests sent by web browsers),
 *                   for the pages of other sites. A request without "Origin" header is always accepted, like a
 *                   request sent by a page of the site itself; a request whose origin is not listed is
 *                   refused (403).
 * A key which starts with a slash is the URL of a server; its value is an associative array with the same keys,
 * which override the general ones for this server:
 * ```php
 * 'x-mcp' => [
 *     'cacheSource' => 'redis',
 *     '/mcp' => [
 *         'namespace'    => 'Mcp',
 *         'name'         => 'Example API',
 *         'instructions' => 'All dates are expressed in the Europe/Paris timezone.',
 *     ],
 *     '/api/admin/mcp' => [
 *         'namespace' => '\Admin\Mcp',
 *     ],
 * ],
 * ```
 *
 * Users are authenticated with a pair of API keys (HTTP Basic authentication or bearer token), like with the
 * Api plugin (see \Temma\Auth\KeyAuthenticator). A request without keys is anonymous. The Auth attribute
 * restricts the access to the tools: a tool which is not accessible to the user is not listed, and can't be called.
 *
 * Example of tool:
 * ```php
 * namespace Mcp;
 *
 * use \Temma\Attributes\Mcp as TµMcp;
 * use \Temma\Attributes\Check\Payload as TµCheckPayload;
 * use \Temma\Attributes\Check\Output as TµCheckOutput;
 *
 * #[TµMcp(readOnly: true)]
 * class Weather extends \Temma\Web\Controller {
 *     // Get the current weather for a city.
 *     #[TµCheckPayload([
 *         'city'  => 'string; description: "City name or zip code"',
 *         'unit?' => 'enum; values: celsius, fahrenheit; default: celsius',
 *     ])]
 *     #[TµCheckOutput([
 *         'temperature' => 'float',
 *         'conditions'  => 'string',
 *     ])]
 *     public function current(string $city, string $unit='celsius') {
 *         $this['temperature'] = 22.5;
 *         $this['conditions'] = 'Partly cloudy';
 *     }
 * }
 * ```
 * This action is the "weather.current" tool. Its arguments are validated with the contract of the Check\Payload
 * attribute, then given to the action as named parameters. Its result is made of the template variables listed by
 * the contract of the Check\Output attribute. An action without Check\Payload attribute receives no argument, and an
 * action without Check\Output attribute returns nothing. A tool must only define template variables (no redirection,
 * no HTTP error, no HTTP header). When a tool throws an application exception (\Temma\Exceptions\Application), its
 * message is sent to the language model, which may correct its call; the message of any other exception is not sent.
 *
 * @see	\Temma\Attributes\Mcp
 * @see	\Temma\Auth\KeyAuthenticator
 */
class Mcp extends \Temma\Web\Controller {
	/** Supported revision of the protocol. */
	const string PROTOCOL_VERSION = '2026-07-28';
	/** Name of the loader entry which tells that an action is executed as an MCP tool. */
	const string LOADER_FLAG = 'temmaMcpToolCall';
	/** Regular expression of the tool names. */
	const string TOOL_NAME_REGEX = '/^[a-z][A-Za-z0-9]*(\.[a-z][A-Za-z0-9]*)?$/';
	/** Default lifetime of the list of tools, in seconds. */
	const int DEFAULT_TTL = 300;
	/** Name of the default data source used to cache the list of tools. */
	const string DEFAULT_CACHE_SOURCE = 'cache';
	/** Prefix of the cache key of the list of tools. */
	const string CACHE_PREFIX = 'temma-mcp-registry:';
	/** Lifetime of the CORS preflight responses, in seconds. */
	const int CORS_MAX_AGE = 86400;
	/** JSON-RPC error: invalid JSON. */
	const int ERROR_PARSE = -32700;
	/** JSON-RPC error: the message is not a valid request. */
	const int ERROR_INVALID_REQUEST = -32600;
	/** JSON-RPC error: unknown method. */
	const int ERROR_METHOD_NOT_FOUND = -32601;
	/** JSON-RPC error: invalid parameters (or unknown tool). */
	const int ERROR_INVALID_PARAMS = -32602;
	/** JSON-RPC error: internal error. */
	const int ERROR_INTERNAL = -32603;
	/** JSON-RPC error: forbidden origin. */
	const int ERROR_FORBIDDEN_ORIGIN = -32000;
	/** MCP error: an HTTP header is missing, or doesn't match the content of the message. */
	const int ERROR_HEADER_MISMATCH = -32020;
	/** MCP error: unsupported protocol version. */
	const int ERROR_UNSUPPORTED_VERSION = -32022;
	/** URL of the server (without trailing slash). */
	private string $_serverUrl = '/';
	/** Configuration of the server. */
	private array $_serverConf = [];
	/** Identifier of the JSON-RPC request (null if it is not known). */
	private null|int|string $_requestId = null;

	/* ********** ACTION ********** */
	/**
	 * Unique action of the controller: process an HTTP request sent to the MCP server.
	 */
	public function __invoke() {
		// every response with a body is a JSON document
		$this->_view('\Temma\Views\Json');
		// configuration of the server
		$this->_serverUrl = '/' . trim((string)$this['URL'], '/');
		$this->_serverConf = $this->_getServerConfiguration();
		// HTTP method and origin
		$httpMethod = $this->_request->getMethod();
		$origin = $_SERVER['HTTP_ORIGIN'] ?? null;
		$isAllowedOrigin = isset($origin) && ($this->_isSameOrigin($origin) || in_array($origin, $this->_serverConf['allowedOrigins'], true));
		if ($httpMethod == 'OPTIONS' && $isAllowedOrigin) {
			// CORS preflight request
			$this->_sendEmptyResponse(204, [
				"Access-Control-Allow-Origin: $origin",
				'Vary: Origin',
				'Access-Control-Allow-Methods: POST',
				'Access-Control-Allow-Headers: Authorization, Content-Type, MCP-Protocol-Version, Mcp-Method, Mcp-Name',
				'Access-Control-Max-Age: ' . self::CORS_MAX_AGE,
			]);
			return;
		}
		if ($httpMethod != 'POST') {
			$this->_sendEmptyResponse(405, ['Allow: POST']);
			return;
		}
		if (isset($origin) && !$isAllowedOrigin) {
			TµLog::log('Temma/Web', 'NOTE', 'MCP: forbidden origin ' . json_encode($origin, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . '.');
			$this->_sendError(403, self::ERROR_FORBIDDEN_ORIGIN, "Forbidden origin.");
			return;
		}
		if ($isAllowedOrigin) {
			$this->_header("Access-Control-Allow-Origin: $origin");
			$this->_header('Vary: Origin');
		}
		// authentication (a request without valid keys is anonymous)
		$user = $this->_loader['\Temma\Auth\KeyAuthenticator']->authenticate();
		if ($user) {
			$this['currentUser'] = $user;
			$this['currentUserId'] = $user['id'];
		}
		// JSON parsing
		$body = file_get_contents((php_sapi_name() === 'cli') ? 'php://stdin' : 'php://input');
		$message = json_decode((string)$body);
		if ($message === null && json_last_error() !== JSON_ERROR_NONE) {
			$this->_sendError(400, self::ERROR_PARSE, "Parse error.");
			return;
		}
		// JSON-RPC structure (batches are not supported)
		if (!($message instanceof \stdClass) || ($message->jsonrpc ?? null) !== '2.0' || !is_string($message->method ?? null)) {
			$this->_sendError(400, self::ERROR_INVALID_REQUEST, "Invalid request.");
			return;
		}
		if (!property_exists($message, 'id')) {
			// notification: ignored
			$this->_sendEmptyResponse(202);
			return;
		}
		if (!is_int($message->id) && !is_string($message->id)) {
			$this->_sendError(400, self::ERROR_INVALID_REQUEST, "Invalid request.");
			return;
		}
		$this->_requestId = $message->id;
		$method = $message->method;
		$params = (($message->params ?? null) instanceof \stdClass) ? $message->params : new \stdClass();
		// HTTP headers and protocol version
		if (!$this->_checkHeaders($method, $params))
			return;
		// execution of the method
		if ($method == 'server/discover')
			$this->_discover();
		else if ($method == 'tools/list')
			$this->_listTools();
		else if ($method == 'tools/call')
			$this->_callTool($params, (json_decode((string)$body, true)['params']['arguments'] ?? []));
		else
			$this->_sendError(404, self::ERROR_METHOD_NOT_FOUND, "Method not found.");
	}

	/* ********** PROTOCOL ********** */
	/**
	 * Check the HTTP headers of a request, which must match the content of the JSON-RPC message, and the version
	 * of the protocol. An error response is prepared if a check fails.
	 * @param	string		$method	Name of the JSON-RPC method.
	 * @param	\stdClass	$params	Parameters of the JSON-RPC request.
	 * @return	bool	True if the headers are valid.
	 */
	private function _checkHeaders(string $method, \stdClass $params) : bool {
		$supported = self::PROTOCOL_VERSION;
		// protocol version: HTTP header
		$version = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '';
		if ($version === '') {
			$this->_sendError(400, self::ERROR_HEADER_MISMATCH, "Missing 'MCP-Protocol-Version' header (the only supported protocol version is $supported).");
			return (false);
		}
		// protocol version: metadata of the request
		$meta = (($params->_meta ?? null) instanceof \stdClass) ? $params->_meta : new \stdClass();
		if (($meta->{'io.modelcontextprotocol/protocolVersion'} ?? null) !== $version) {
			$this->_sendError(400, self::ERROR_HEADER_MISMATCH, "The 'MCP-Protocol-Version' header doesn't match the protocol version of the request metadata (the only supported protocol version is $supported).");
			return (false);
		}
		// supported version
		if ($version !== $supported) {
			$this->_sendError(400, self::ERROR_UNSUPPORTED_VERSION, "Unsupported protocol version.", [
				'supported' => [$supported],
				'requested' => $version,
			]);
			return (false);
		}
		// method
		if (($_SERVER['HTTP_MCP_METHOD'] ?? null) !== $method) {
			$this->_sendError(400, self::ERROR_HEADER_MISMATCH, "The 'Mcp-Method' header doesn't match the method of the request.");
			return (false);
		}
		// name of the called tool (the header may be base64-encoded)
		if ($method == 'tools/call') {
			$name = $_SERVER['HTTP_MCP_NAME'] ?? null;
			if (isset($name) && preg_match('/^=\?base64\?(.*)\?=$/', $name, $matches)) {
				$name = base64_decode($matches[1], true);
				$name = ($name === false) ? null : $name;
			}
			if (!isset($name) || !is_string($params->name ?? null) || $name !== $params->name) {
				$this->_sendError(400, self::ERROR_HEADER_MISMATCH, "The 'Mcp-Name' header doesn't match the name of the called tool.");
				return (false);
			}
		}
		return (true);
	}
	/** Process a "server/discover" request: description of the server. */
	private function _discover() : void {
		$result = [
			'resultType'        => 'complete',
			'supportedVersions' => [self::PROTOCOL_VERSION],
			'capabilities'      => ['tools' => new \stdClass()],
			'_meta'             => [
				'io.modelcontextprotocol/serverInfo' => [
					'name'    => $this->_serverConf['name'],
					'version' => $this->_serverConf['version'],
				],
			],
		];
		if (isset($this->_serverConf['instructions']))
			$result['instructions'] = $this->_serverConf['instructions'];
		$result['ttlMs'] = $this->_serverConf['ttl'] * 1000;
		$result['cacheScope'] = 'public';
		$this->_sendResult($result);
	}
	/** Process a "tools/list" request: list of the tools which are accessible to the current user. */
	private function _listTools() : void {
		try {
			$registry = $this->_getRegistry();
		} catch (TµFrameworkException $e) {
			TµLog::log('Temma/Web', 'ERROR', "MCP: " . $e->getMessage());
			$this->_sendError(200, self::ERROR_INTERNAL, "Internal error.");
			return;
		}
		$tools = [];
		foreach ($registry as $entry) {
			if ($this->_isAuthorized($entry->auth))
				$tools[] = $entry->definition;
		}
		// the list depends on the user when the request is authenticated
		$authVariable = $this->_config->xtra('security', 'authVariable', 'currentUser');
		$this->_sendResult([
			'resultType' => 'complete',
			'tools'      => $tools,
			'ttlMs'      => $this->_serverConf['ttl'] * 1000,
			'cacheScope' => ($this[$authVariable]['id'] ?? false) ? 'private' : 'public',
		]);
	}
	/**
	 * Process a "tools/call" request: execution of a tool.
	 * @param	\stdClass	$params		Parameters of the JSON-RPC request.
	 * @param	mixed		$arguments	Arguments of the tool, decoded as associative arrays.
	 */
	private function _callTool(\stdClass $params, mixed $arguments) : void {
		$name = $params->name;
		// search the tool: a tool which is not accessible to the user is not distinguished from an unknown tool
		$tool = $this->_resolveTool($name);
		if (!$tool || !$this->_isAuthorized(self::_getAuthAttributes($tool[0], $tool[1]))) {
			$this->_sendError(200, self::ERROR_INVALID_PARAMS, "Unknown tool: $name");
			return;
		}
		[$class, $method] = $tool;
		// definition of the tool
		try {
			$tool = self::_buildTool($class, $method, (string)$this->_config->controllersSuffix);
		} catch (TµFrameworkException $e) {
			TµLog::log('Temma/Web', 'ERROR', "MCP: " . $e->getMessage());
			$this->_sendError(200, self::ERROR_INTERNAL, "Internal error.");
			return;
		}
		// validation of the arguments
		if (!(($params->arguments ?? new \stdClass()) instanceof \stdClass)) {
			$this->_sendError(200, self::ERROR_INVALID_PARAMS, "Invalid params: the arguments must be an object.");
			return;
		}
		if ($tool['inputContract'] === null) {
			// tool without input contract: it receives no argument
			$arguments = [];
		} else {
			try {
				$arguments = TµDataFilter::process($arguments, $tool['inputContract'], $tool['strict']);
			} catch (TµApplicationException $e) {
				TµLog::log('Temma/Web', 'NOTE', "MCP tool '$name': invalid arguments: " . $e->getMessage());
				$this->_sendToolError($e->getMessage());
				return;
			}
			$arguments = is_array($arguments) ? $arguments : [];
		}
		// execution (the arguments have string keys: they are given to the action as named parameters)
		$this->_loader[self::LOADER_FLAG] = true;
		try {
			$this->_subProcess($class->getName(), $method->getName(), $arguments, [TµCheckPayload::class, TµCheckOutput::class]);
		} catch (TµFlowException $e) {
			// normal end of the action
		} catch (TµApplicationException $e) {
			// the full message is written in the log; the names of the controller and of the method, added by
			// the sub-process, are removed from the message sent to the client
			TµLog::log('Temma/Web', 'NOTE', "MCP tool '$name': " . $e->getMessage());
			$prefix = '/^' . preg_quote($class->getName(), '/') . '::\w+: /';
			$this->_sendToolError(preg_replace($prefix, '', $e->getMessage()));
			return;
		} catch (\Throwable $e) {
			$origin = $e->getPrevious() ?? $e;
			TµLog::log('Temma/Web', 'ERROR', "MCP tool '$name': " . get_class($origin) . ' [' . $origin->getFile() . ':' . $origin->getLine() . ']: ' . $origin->getMessage());
			$this->_sendToolError("Internal error.");
			return;
		} finally {
			$this->_loader->set(self::LOADER_FLAG, null);
		}
		// result
		$result = [
			'resultType' => 'complete',
			'content'    => [],
		];
		if ($tool['outputContract'] !== null) {
			// the result is made of the template variables listed by the output contract
			try {
				$data = TµDataFilter::process($this->_response->getData(), $tool['outputContract']);
			} catch (TµApplicationException $e) {
				TµLog::log('Temma/Web', 'ERROR', "MCP tool '$name': the result doesn't respect the output contract: " . $e->getMessage());
				$this->_sendToolError("Internal error.");
				return;
			}
			$data = (is_array($data) && $data) ? $data : new \stdClass();
			$result['content'][] = [
				'type' => 'text',
				'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			];
			$result['structuredContent'] = $data;
		}
		$result['isError'] = false;
		$this->_sendResult($result);
	}

	/* ********** RESPONSES ********** */
	/**
	 * Prepare a JSON-RPC response which contains a result.
	 * @param	array	$result	The result.
	 */
	private function _sendResult(array $result) : void {
		$this['@output'] = [
			'jsonrpc' => '2.0',
			'id'      => $this->_requestId,
			'result'  => $result,
		];
	}
	/**
	 * Prepare the result of a tool whose execution failed.
	 * @param	string	$message	Error message, given to the language model.
	 */
	private function _sendToolError(string $message) : void {
		$this->_sendResult([
			'resultType' => 'complete',
			'content'    => [
				[
					'type' => 'text',
					'text' => $message,
				],
			],
			'isError'    => true,
		]);
	}
	/**
	 * Prepare a JSON-RPC response which contains an error. The identifier of the request is not sent if it is not known.
	 * @param	int	$httpCode	HTTP status of the response.
	 * @param	int	$code		Code of the error.
	 * @param	string	$message	Message of the error.
	 * @param	?array	$data		(optional) Additional data.
	 */
	private function _sendError(int $httpCode, int $code, string $message, ?array $data=null) : void {
		$error = [
			'code'    => $code,
			'message' => $message,
		];
		if (isset($data))
			$error['data'] = $data;
		$response = ['jsonrpc' => '2.0'];
		if (isset($this->_requestId))
			$response['id'] = $this->_requestId;
		$response['error'] = $error;
		$this->_httpCode($httpCode);
		$this['@output'] = $response;
	}
	/**
	 * Send a response without body. The view is disabled, so the HTTP status and the headers are sent here.
	 * @param	int	$httpCode	HTTP status of the response.
	 * @param	array	$headers	(optional) List of HTTP headers.
	 */
	private function _sendEmptyResponse(int $httpCode, array $headers=[]) : void {
		$this->_view(false);
		if (headers_sent())
			return;
		http_response_code($httpCode);
		foreach ($headers as $header)
			header($header);
	}

	/* ********** CONFIGURATION ********** */
	/**
	 * Returns the configuration of the current server: the general configuration, overridden key by key by the
	 * configuration of the server, with the default values of the keys which are not defined.
	 * @return	array	Associative array with the "namespace", "cacheSource", "ttl", "name", "version",
	 *			"instructions" and "allowedOrigins" keys.
	 */
	private function _getServerConfiguration() : array {
		$mcpConf = $this->_config->xtra('mcp');
		$mcpConf = is_array($mcpConf) ? $mcpConf : [];
		$conf = [];
		$serverConf = [];
		foreach ($mcpConf as $key => $value) {
			$key = (string)$key;
			if (!str_starts_with($key, '/'))
				$conf[$key] = $value;
			else if (('/' . trim($key, '/')) === $this->_serverUrl && is_array($value))
				$serverConf = $value;
		}
		$conf = array_merge($conf, $serverConf);
		$origins = $conf['allowedOrigins'] ?? [];
		return ([
			'namespace'      => isset($conf['namespace']) ? trim((string)$conf['namespace']) : null,
			'cacheSource'    => $conf['cacheSource'] ?? null,
			'ttl'            => max(0, (int)($conf['ttl'] ?? self::DEFAULT_TTL)),
			'name'           => (string)($conf['name'] ?? (($_SERVER['SERVER_NAME'] ?? 'localhost') . $this->_serverUrl)),
			'version'        => (string)($conf['version'] ?? \Temma\Web\Framework::TEMMA_VERSION),
			'instructions'   => isset($conf['instructions']) ? (string)$conf['instructions'] : null,
			'allowedOrigins' => is_array($origins) ? $origins : [$origins],
		]);
	}
	/**
	 * Tells if an origin is the one of the current site (same protocol, same host name, same port).
	 * The origin is compared to the "Host" HTTP header, whose host name must be the one defined by the web server
	 * (SERVER_NAME). A page whose domain name was redirected to the IP address of the server (DNS rebinding) is
	 * then refused, as long as the web server doesn't fill SERVER_NAME from the "Host" header: Apache does it by
	 * default (see its "UseCanonicalName" directive), and then relies on its virtual hosts to refuse such a request.
	 * @param	string	$origin	Value of the "Origin" HTTP header.
	 * @return	bool	True if the origin is the one of the current site.
	 */
	private function _isSameOrigin(string $origin) : bool {
		$host = $_SERVER['HTTP_HOST'] ?? '';
		$serverName = $_SERVER['SERVER_NAME'] ?? '';
		if ($host === '' || $serverName === '')
			return (false);
		// the requested host name must be the one of the server
		$hostName = preg_replace('/:\d*$/', '', $host);
		if (strcasecmp(trim($hostName, '[]'), trim($serverName, '[]')) != 0)
			return (false);
		// the origin must be the requested protocol, host name and port
		$protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] != 'off') ? 'https' : 'http';
		return (strcasecmp($origin, "$protocol://$host") == 0);
	}
	/**
	 * Returns the namespace of the controllers which contain the tools of the current server.
	 * @return	string	The namespace, starting with a backslash, or an empty string for the global namespace.
	 */
	private function _getToolNamespace() : string {
		$namespace = (string)$this->_serverConf['namespace'];
		// absolute namespace
		if (str_starts_with($namespace, '\\'))
			return (rtrim($namespace, '\\'));
		// namespace relative to the default namespace of the application
		$chunks = array_filter([
			trim((string)$this->_config->defaultNamespace, '\\'),
			trim($namespace, '\\'),
		]);
		return ($chunks ? ('\\' . implode('\\', $chunks)) : '');
	}

	/* ********** REGISTRY ********** */
	/**
	 * Returns the registry of the current server: the definition of all its tools, with what is needed to know
	 * if a user has access to them. The registry is read from the cache; it is generated (and stored in the cache)
	 * if it is not there.
	 * @return	array	List of objects, sorted by tool name, with a "definition" property (the MCP definition of the
	 *			tool) and an "auth" property (list of Auth attributes, see _getAuthAttributes()).
	 * @throws	\Temma\Exceptions\Framework	If the definition of a tool is not valid.
	 */
	private function _getRegistry() : array {
		$ttl = $this->_serverConf['ttl'];
		// cache data source (not used without lifetime: the registry would never be generated again)
		$cache = null;
		if ($ttl > 0) {
			$source = $this->_serverConf['cacheSource'];
			$cache = $this->_loader->dataSources[($source ?? self::DEFAULT_CACHE_SOURCE)] ?? null;
			if (!$cache && isset($source))
				TµLog::log('Temma/Web', 'WARN', "MCP: unknown data source '$source' (the list of tools is not cached).");
		}
		$cacheKey = self::CACHE_PREFIX . $this->_serverUrl;
		// the registry is stored as a JSON string, and always read from this string: the JSON objects of the schemas
		// are decoded as objects, so an empty object is not mistaken for an empty list
		$json = $cache?->get($cacheKey);
		$registry = is_string($json) ? json_decode($json) : null;
		if (is_array($registry))
			return ($registry);
		$json = json_encode($this->_buildRegistry(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		$cache?->set($cacheKey, $json, ['expiration' => $ttl]);
		return (json_decode($json));
	}
	/**
	 * Generate the registry of the current server, by introspection of the controllers of its namespace.
	 * @return	array	List of associative arrays with the "definition" and "auth" keys, sorted by tool name.
	 * @throws	\Temma\Exceptions\Framework	If the definition of a tool is not valid.
	 */
	private function _buildRegistry() : array {
		$namespace = $this->_getToolNamespace();
		$suffix = (string)$this->_config->controllersSuffix;
		$registry = [];
		foreach ($this->_getClassNames($namespace) as $className) {
			if (!class_exists($className))
				continue;
			$class = new \ReflectionClass($className);
			// the class must be a controller which can be instantiated, with the suffix of the controllers
			if (!$class->isSubclassOf(\Temma\Web\Controller::class) || !$class->isInstantiable() ||
			    ($suffix !== '' && !str_ends_with($class->getShortName(), $suffix)))
				continue;
			$isToolController = (bool)self::_getClassAttributes($class, TµMcp::class);
			foreach ($class->getMethods() as $method) {
				$hasAttribute = (bool)$method->getAttributes(TµMcp::class, \ReflectionAttribute::IS_INSTANCEOF);
				if (!$isToolController && !$hasAttribute)
					continue;
				if (!self::_isAction($method)) {
					if ($hasAttribute)
						throw new TµFrameworkException("The method '" . $class->getName() . '::' . $method->getName() . "()' has the Mcp attribute, but is not an action.", TµFrameworkException::CONFIG);
					continue;
				}
				$tool = self::_buildTool($class, $method, $suffix);
				$registry[$tool['definition']['name']] = [
					'definition' => $tool['definition'],
					'auth'       => $tool['auth'],
				];
			}
		}
		ksort($registry, SORT_STRING);
		return (array_values($registry));
	}
	/**
	 * Returns the names of the classes which may be defined in a namespace: one class for each PHP file placed
	 * directly in the directory of the namespace, searched in the include paths of the application.
	 * @param	string	$namespace	The namespace (starting with a backslash, or empty for the global namespace).
	 * @return	array	List of class names, with their namespace.
	 */
	private function _getClassNames(string $namespace) : array {
		$subPath = str_replace('\\', DIRECTORY_SEPARATOR, $namespace);
		$classNames = [];
		foreach ($this->_config->pathsToInclude as $prefix => $path) {
			$path = rtrim($path, '/\\');
			if (is_string($prefix)) {
				// path of a namespace: used if the namespace of the tools is this one, or one of its sub-namespaces
				$prefix = '\\' . trim($prefix, '\\');
				if (!str_starts_with("$namespace\\", "$prefix\\"))
					continue;
				$directory = $path . str_replace('\\', DIRECTORY_SEPARATOR, mb_substr($namespace, mb_strlen($prefix)));
			} else {
				$directory = $path . $subPath;
			}
			if (!is_dir($directory))
				continue;
			foreach ((glob("$directory/*.php") ?: []) as $file) {
				$name = basename($file, '.php');
				if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name))
					$classNames["$namespace\\$name"] = true;
			}
		}
		return (array_keys($classNames));
	}
	/**
	 * Search the tool which has the given name, without the registry.
	 * @param	string	$name	Name of the tool.
	 * @return	?array	List with the class of the controller (\ReflectionClass) and the method of the action
	 *			(\ReflectionMethod). Null if there is no such tool.
	 */
	private function _resolveTool(string $name) : ?array {
		if (!preg_match(self::TOOL_NAME_REGEX, $name))
			return (null);
		$chunks = explode('.', $name);
		$shortName = ucfirst($chunks[0]) . $this->_config->controllersSuffix;
		$actionName = $chunks[1] ?? \Temma\Web\Framework::CONTROLLERS_ROOT_ACTION;
		$className = $this->_getToolNamespace() . '\\' . $shortName;
		// the class must be a controller which can be instantiated, and its name must have the exact case
		if (!class_exists($className))
			return (null);
		$class = new \ReflectionClass($className);
		if ($class->getShortName() !== $shortName || !$class->isSubclassOf(\Temma\Web\Controller::class) || !$class->isInstantiable())
			return (null);
		// the method must be an action, and its name must have the exact case
		if (!$class->hasMethod($actionName))
			return (null);
		$method = $class->getMethod($actionName);
		if ($method->getName() !== $actionName || !self::_isAction($method))
			return (null);
		// the controller or the action must be declared as a tool
		if (!self::_getClassAttributes($class, TµMcp::class) && !$method->getAttributes(TµMcp::class, \ReflectionAttribute::IS_INSTANCEOF))
			return (null);
		return ([$class, $method]);
	}
	/**
	 * Tell if a user has access to a tool: all the Auth attributes of the tool must authorize the current user.
	 * @param	array	$attributes	List of Auth attributes (see _getAuthAttributes()). Each element may be an
	 *					associative array or an object (attributes read from the registry).
	 * @return	bool	True if the current user has access to the tool.
	 */
	private function _isAuthorized(array $attributes) : bool {
		foreach ($attributes as $attribute) {
			$attribute = (array)$attribute;
			// an attribute which doesn't exist anymore (registry read from the cache) hides the tool
			if (!is_a($attribute['class'], TµAuth::class, true))
				return (false);
			$instance = new ($attribute['class'])(...((array)$attribute['arguments']));
			$instance->init($this->_loader);
			if (!$instance->isAuthorized())
				return (false);
		}
		return (true);
	}

	/* ********** TOOL DEFINITION ********** */
	/**
	 * Build the definition of a tool.
	 * @param	\ReflectionClass	$class	Class of the controller.
	 * @param	\ReflectionMethod	$method	Method of the action.
	 * @param	string			$suffix	Suffix of the controller names ("application.controllersSuffix" configuration).
	 * @return	array	Associative array with the following keys:
	 *			- definition:     (array) MCP definition of the tool ("name", "title", "description", "inputSchema",
	 *			                  "outputSchema" and "annotations" keys).
	 *			- auth:           (array) Auth attributes of the tool (see _getAuthAttributes()).
	 *			- inputContract:  (null|string|array) Validation contract of the arguments.
	 *			- strict:         (bool) True if the arguments are validated with strict matching.
	 *			- outputContract: (null|string|array) Validation contract of the result.
	 * @throws	\Temma\Exceptions\Framework	If the definition of the tool is not valid.
	 */
	static private function _buildTool(\ReflectionClass $class, \ReflectionMethod $method, string $suffix) : array {
		$label = $class->getName() . '::' . $method->getName() . '()';
		// Mcp attributes (the parameters given on the action override the ones given on the controller)
		$classAttribute = self::_getClassAttributes($class, TµMcp::class)[0] ?? null;
		$classAttribute = $classAttribute?->newInstance();
		$methodAttribute = $method->getAttributes(TµMcp::class, \ReflectionAttribute::IS_INSTANCEOF)[0] ?? null;
		$methodAttribute = $methodAttribute?->newInstance();
		if ($classAttribute && ($classAttribute->getTitle() !== null || $classAttribute->getDescription() !== null))
			throw new TµFrameworkException("MCP tool '$label': the Mcp attribute of a controller can't define a title nor a description.", TµFrameworkException::CONFIG);
		foreach ([$classAttribute, $methodAttribute] as $attribute) {
			if ($attribute && $attribute->getType() !== 'tool')
				throw new TµFrameworkException("MCP tool '$label': unknown type '" . $attribute->getType() . "' (only 'tool' is supported).", TµFrameworkException::CONFIG);
		}
		// attributes which can't be used with a tool
		foreach ([TµCheckPayload::class, TµCheckOutput::class, TµCheckParams::class, TµCheckGet::class, TµCheckPost::class, TµCheckFiles::class] as $attributeName) {
			if (self::_getClassAttributes($class, $attributeName))
				throw new TµFrameworkException("MCP tool '$label': the '$attributeName' attribute can't be used on a controller which contains tools.", TµFrameworkException::CONFIG);
		}
		foreach ([TµCheckParams::class, TµCheckGet::class, TµCheckPost::class, TµCheckFiles::class] as $attributeName) {
			if ($method->getAttributes($attributeName, \ReflectionAttribute::IS_INSTANCEOF))
				throw new TµFrameworkException("MCP tool '$label': the '$attributeName' attribute can't be used on a tool.", TµFrameworkException::CONFIG);
		}
		// a proxy action would intercept the calls
		if ($class->hasMethod(\Temma\Web\Framework::CONTROLLERS_PROXY_ACTION) || $class->hasMethod(\Temma\Web\Framework::CONTROLLERS_OLD_PROXY_ACTION))
			throw new TµFrameworkException("MCP tool '$label': a controller which contains tools can't have a proxy action.", TµFrameworkException::CONFIG);
		// name
		$controllerName = $class->getShortName();
		if ($suffix !== '' && str_ends_with($controllerName, $suffix))
			$controllerName = mb_substr($controllerName, 0, -mb_strlen($suffix));
		$name = lcfirst($controllerName);
		if ($method->getName() !== \Temma\Web\Framework::CONTROLLERS_ROOT_ACTION)
			$name .= '.' . $method->getName();
		if (!preg_match(self::TOOL_NAME_REGEX, $name))
			throw new TµFrameworkException("MCP tool '$label': the names of the controller and of the action don't give a valid tool name ('$name').", TµFrameworkException::CONFIG);
		$definition = ['name' => $name];
		// title
		if ($methodAttribute?->getTitle() !== null)
			$definition['title'] = $methodAttribute->getTitle();
		// description: parameter of the attribute, or summary of the PHPDoc comment
		$description = $methodAttribute?->getDescription() ?? self::_getDocSummary($method);
		if ($description !== null && $description !== '')
			$definition['description'] = $description;
		else
			TµLog::log('Temma/Web', 'WARN', "MCP tool '$label': no description.");
		// input schema
		$inputContract = null;
		$strict = false;
		$inputSchema = [
			'type'                 => 'object',
			'additionalProperties' => false,
		];
		$attributes = $method->getAttributes(TµCheckPayload::class, \ReflectionAttribute::IS_INSTANCEOF);
		if (count($attributes) > 1)
			throw new TµFrameworkException("MCP tool '$label': a tool can't have several Check\\Payload attributes.", TµFrameworkException::CONFIG);
		if ($attributes) {
			$arguments = $attributes[0]->getArguments();
			$inputContract = $arguments[0] ?? $arguments['contract'] ?? null;
			$strict = (bool)($arguments[1] ?? $arguments['strict'] ?? false);
			$inputSchema = self::_getObjectSchema($inputContract, "MCP tool '$label': input contract");
		}
		self::_checkSignature($method, $inputSchema, $label);
		$definition['inputSchema'] = $inputSchema;
		// output schema
		$outputContract = null;
		$attributes = $method->getAttributes(TµCheckOutput::class, \ReflectionAttribute::IS_INSTANCEOF);
		if (count($attributes) > 1)
			throw new TµFrameworkException("MCP tool '$label': a tool can't have several Check\\Output attributes.", TµFrameworkException::CONFIG);
		if ($attributes) {
			$arguments = $attributes[0]->getArguments();
			$outputContract = $arguments[0] ?? $arguments['contract'] ?? null;
		}
		if ($outputContract !== null)
			$definition['outputSchema'] = self::_getObjectSchema($outputContract, "MCP tool '$label': output contract");
		// annotations
		$annotations = array_merge(($classAttribute?->getAnnotations() ?? []), ($methodAttribute?->getAnnotations() ?? []));
		if ($annotations)
			$definition['annotations'] = $annotations;
		return ([
			'definition'     => $definition,
			'auth'           => self::_getAuthAttributes($class, $method),
			'inputContract'  => $inputContract,
			'strict'         => $strict,
			'outputContract' => $outputContract,
		]);
	}
	/**
	 * Returns the JSON schema of a validation contract, which must describe a JSON object.
	 * @param	null|string|array	$contract	The contract.
	 * @param	string			$label		Beginning of the error messages.
	 * @return	array	The JSON schema.
	 * @throws	\Temma\Exceptions\Framework	If the contract is not valid, or if its schema is not the one of an object.
	 */
	static private function _getObjectSchema(null|string|array $contract, string $label) : array {
		try {
			$schema = TµDataFilter::toJsonSubSchema($contract);
		} catch (TµIOException $e) {
			throw new TµFrameworkException("$label: " . $e->getMessage(), TµFrameworkException::CONFIG, $e);
		}
		if (!is_array($schema) || ($schema['type'] ?? null) !== 'object')
			throw new TµFrameworkException("$label: the contract must describe an associative array, which can't be null.", TµFrameworkException::CONFIG);
		return ($schema);
	}
	/**
	 * Check that the input schema of a tool matches the signature of its action: each property of the schema must
	 * be a parameter of the action, and each parameter without default value must be a mandatory property.
	 * @param	\ReflectionMethod	$method	Method of the action.
	 * @param	array			$schema	Input schema of the tool.
	 * @param	string			$label	Name of the action, for the error messages.
	 * @throws	\Temma\Exceptions\Framework	If the schema doesn't match the signature.
	 */
	static private function _checkSignature(\ReflectionMethod $method, array $schema, string $label) : void {
		$properties = array_map('strval', array_keys((array)($schema['properties'] ?? [])));
		$required = (array)($schema['required'] ?? []);
		$parameters = [];
		foreach ($method->getParameters() as $parameter)
			$parameters[$parameter->getName()] = $parameter;
		foreach ($properties as $property) {
			if (!isset($parameters[$property]))
				throw new TµFrameworkException("MCP tool '$label': the key '$property' of the input contract is not a parameter of the action.", TµFrameworkException::CONFIG);
		}
		foreach ($parameters as $parameterName => $parameter) {
			if (!$parameter->isOptional() && !in_array($parameterName, $required, true))
				throw new TµFrameworkException("MCP tool '$label': the parameter '\$$parameterName' has no default value, and is not a mandatory key of the input contract.", TµFrameworkException::CONFIG);
		}
	}
	/**
	 * Returns the summary of the PHPDoc comment of a method: the text placed before the first tag.
	 * @param	\ReflectionMethod	$method	The method.
	 * @return	?string	The summary, or null if the method has no comment (or an empty one).
	 */
	static private function _getDocSummary(\ReflectionMethod $method) : ?string {
		$comment = $method->getDocComment();
		if (!$comment)
			return (null);
		// remove the comment markers
		$comment = preg_replace('/^\/\*\*+|\*+\/$/', '', trim($comment));
		$paragraphs = [];
		$paragraph = [];
		foreach (explode("\n", $comment) as $line) {
			// remove the leading star
			$line = trim(preg_replace('/^\s*\*/', '', $line));
			// the summary stops at the first tag
			if (str_starts_with($line, '@'))
				break;
			if ($line !== '') {
				$paragraph[] = $line;
				continue;
			}
			// empty line: end of the paragraph
			if ($paragraph)
				$paragraphs[] = implode(' ', $paragraph);
			$paragraph = [];
		}
		if ($paragraph)
			$paragraphs[] = implode(' ', $paragraph);
		$summary = implode("\n\n", $paragraphs);
		return (($summary !== '') ? $summary : null);
	}
	/**
	 * Returns the Auth attributes of a tool (the ones of the class of its controller, and of its parent classes,
	 * then the ones of its action), in a form which can be stored in the registry.
	 * @param	\ReflectionClass	$class	Class of the controller.
	 * @param	\ReflectionMethod	$method	Method of the action.
	 * @return	array	List of associative arrays with the "class" key (name of the attribute class) and the
	 *			"arguments" key (arguments of its constructor).
	 */
	static private function _getAuthAttributes(\ReflectionClass $class, \ReflectionMethod $method) : array {
		$attributes = array_merge(
			self::_getClassAttributes($class, TµAuth::class),
			$method->getAttributes(TµAuth::class, \ReflectionAttribute::IS_INSTANCEOF),
		);
		$result = [];
		foreach ($attributes as $attribute) {
			$result[] = [
				'class'     => $attribute->getName(),
				'arguments' => $attribute->getArguments(),
			];
		}
		return ($result);
	}
	/**
	 * Returns the attributes of a class and of its parent classes (the attributes of the parent classes are applied
	 * when a controller is created, like the ones of its class).
	 * @param	\ReflectionClass	$class		The class.
	 * @param	string			$attributeName	Name of the attribute class.
	 * @return	array	List of \ReflectionAttribute objects (the ones of the class first).
	 */
	static private function _getClassAttributes(\ReflectionClass $class, string $attributeName) : array {
		$attributes = [];
		for ($current = $class; $current; $current = $current->getParentClass())
			$attributes = array_merge($attributes, $current->getAttributes($attributeName, \ReflectionAttribute::IS_INSTANCEOF));
		return ($attributes);
	}
	/**
	 * Tell if a method is an action: a public and non-static method whose name starts with a lower-case letter
	 * (or the root action), which is not declared by the framework.
	 * @param	\ReflectionMethod	$method	The method.
	 * @return	bool	True if the method is an action.
	 */
	static private function _isAction(\ReflectionMethod $method) : bool {
		$name = $method->getName();
		if (!$method->isPublic() || $method->isStatic() || str_starts_with($method->getDeclaringClass()->getName(), 'Temma\\Web\\'))
			return (false);
		if ($name === \Temma\Web\Framework::CONTROLLERS_ROOT_ACTION)
			return (true);
		return ((bool)preg_match('/^[a-z]/', $name));
	}
}

