<?php

/**
 * Datadog
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2022-2024, Amaury Bouchard
 * @link	https://www.temma.net/documentation/log-datadog
 */

namespace Temma\LogManagers;

use \Temma\Base\Log as TµLog;

/**
 * Log manager that connects to the Datadog service (https://datadog.com).
 * It needs the curl extension of PHP. Each log message is sent immediately; the connection to Datadog is kept between
 * the messages of the same process (no new connection for each message).
 *
 * It needs a "x-datadog" extra configuration in the 'etc/temma.json' file,
 * with these keys:
 * - "url": (mandatory) The Datadog connection URL.
 *          EU:      https://http-intake.logs.datadoghq.eu/api/v2/logs
 *          US:      https://http-intake.logs.datadoghq.com/api/v2/logs
 *          US3:     https://http-intake.logs.us3.datadoghq.com/api/v2/logs
 *          US5:     https://http-intake.logs.us5.datadoghq.com/api/v2/logs
 *          US1-FED: https://http-intake.logs.ddog-gov.com/api/v2/logs
 * - "apiKey": (mandatory) Your Datadog API key.
 * - "service": (optional) The name of your running website or webservice.
 * - "timeout": (optional) Maximum duration of each request sent to Datadog, in seconds (2 by default). If Datadog
 *              doesn't answer in time, the log message is not sent.
 *
 * Example:
 * <code>
 * {
 *     // temma.json file
 *     ...
 *     // Datadog configuration
 *     "x-datadog": {
 *         "url": "https://http-intake.logs.datadoghq.eu/api/v2/logs",
 *         "apiKey": "...API_KEY...",
 *         "service": "temma.net"
 *     }
 * }
 *
 * It is recommended to create two facets in the Datadog interface, and add these
 * facet as columns in the log table:
 * - traceId: Four characters-long identifier, used to follow log traces from the same process.
 * - class:   Used to know which part of your application as written the log trace.
 * </code>
 */
class Datadog implements \Temma\Base\Loadable, \Temma\Web\LogManager {
	/** Constant: default timeout of the requests sent to Datadog, in seconds. */
	const DEFAULT_TIMEOUT = 2;
	/** Datadog API connection URL. */
	private ?string $_url;
	/** Datadog API key. */
	private ?string $_apiKey;
	/** Datadog service. */
	private ?string $_service;
	/** Timeout of the requests sent to Datadog, in seconds. */
	private float $_timeout;
	/** cURL handle, kept to reuse the connection to Datadog. */
	private ?\CurlHandle $_curl = null;

	/**
	 * Constructor.
	 * @param	\Temma\Base\Loader	$loader	Dependency injection component.
	 * @throws	\Temma\Exceptions\Framework	If the curl extension is not available.
	 */
	public function __construct(\Temma\Base\Loader $loader) {
		if (!extension_loaded('curl'))
			throw new \Temma\Exceptions\Framework("The curl extension is needed by the Datadog log manager.", \Temma\Exceptions\Framework::CONFIG);
		// retrieving Datadog connection info from configuration
		$this->_url = $loader->config->xtra('datadog', 'url');
		$this->_apiKey = $loader->config->xtra('datadog', 'apiKey');
		$this->_service = $loader->config->xtra('datadog', 'service');
		// timeout (the default value is used if the configured one is not a number greater than 0)
		$timeout = $loader->config->xtra('datadog', 'timeout');
		$this->_timeout = (is_numeric($timeout) && ($timeout > 0)) ? (float)$timeout : self::DEFAULT_TIMEOUT;
	}
	/**
	 * Sends the application logs to Datadog. If Datadog can't be reached or doesn't answer in time, the message is lost
	 * (no error).
	 * @param	string	$traceId	Request identifier.
	 * @param	string	$text		Log text.
	 * @param	?string	$priority	Priority of the log message.
	 * @param	?string	$class		Class of the log message.
	 */
	public function log(string $traceId, string $text,
	                    ?string $priority, ?string $class) : void {
		// check connection parameters
		if (!$this->_url || !$this->_apiKey)
			return;
		// creation of the cURL handle (kept for the next messages, so the connection is reused)
		if (!$this->_curl) {
			$timeout = (int)ceil($this->_timeout * 1000);
			$this->_curl = curl_init($this->_url);
			curl_setopt_array($this->_curl, [
				CURLOPT_POST              => true,
				CURLOPT_RETURNTRANSFER    => true,
				CURLOPT_CONNECTTIMEOUT_MS => $timeout,
				CURLOPT_TIMEOUT_MS        => $timeout,
				// (needed for timeouts shorter than one second)
				CURLOPT_NOSIGNAL          => true,
				CURLOPT_HTTPHEADER        => [
					'Content-Type: application/json',
					"DD-API-KEY: {$this->_apiKey}",
				],
			]);
		}
		// send to Datadog
		curl_setopt($this->_curl, CURLOPT_POSTFIELDS, json_encode([
			'message'  => $text,
			'hostname' => gethostname(),
			'ddtags'   => "traceId:$traceId,class:$class",
			'status'   => ($priority ?? 'Info'),
			'service'  => $this->_service,
		], JSON_UNESCAPED_UNICODE));
		curl_exec($this->_curl);
	}
}

