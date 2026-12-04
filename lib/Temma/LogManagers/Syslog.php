<?php

/**
 * Syslog
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2022-2024, Amaury Bouchard
 * @link	https://www.temma.net/documentation/log-syslog
 */

namespace Temma\LogManagers;

use \Temma\Base\Log as TµLog;

/**
 * Log manager that sends messages to the local Syslog server.
 *
 * The messages are sent with the facility LOG_USER, or the one given by the "facility" key of the "x-syslog" extended
 * configuration ("LOG_LOCAL0" to "LOG_LOCAL7"). Their identifier is "temma", or the value of the "syslog.ident"
 * directive of PHP if it was changed (its default value is "php").
 */
class Syslog implements \Temma\Base\Loadable, \Temma\Web\LogManager {
	/** Syslog priorities mapping table. */
	const PRIO_MAPPING = [
		'DEBUG' => LOG_DEBUG,
		'INFO'  => LOG_INFO,
		'NOTE'  => LOG_NOTICE,
		'WARN'  => LOG_WARNING,
		'ERROR' => LOG_ERR,
		'CRIT'  => LOG_CRIT,
	];
	/** Syslog facilities mapping table. */
	const FACILITY_MAPPING = [
		'LOG_LOCAL0' => LOG_LOCAL0,
		'LOG_LOCAL1' => LOG_LOCAL1,
		'LOG_LOCAL2' => LOG_LOCAL2,
		'LOG_LOCAL3' => LOG_LOCAL3,
		'LOG_LOCAL4' => LOG_LOCAL4,
		'LOG_LOCAL5' => LOG_LOCAL5,
		'LOG_LOCAL6' => LOG_LOCAL6,
		'LOG_LOCAL7' => LOG_LOCAL7,
	];

	/**
	 * Constructor.
	 * @param	\Temma\Base\Loader	$loader	Dependencies injection component.
	 */
	public function __construct(\Temma\Base\Loader $loader) {
		// LOG_USER by default
		$facility = self::FACILITY_MAPPING[(string)$loader->config->xtra('syslog', 'facility')] ?? LOG_USER;
		// identifier of the messages: the "syslog.ident" directive of PHP if it was changed, "temma" otherwise
		$ident = ini_get('syslog.ident');
		$ident = ($ident && ($ident != 'php')) ? $ident : 'temma';
		openlog($ident, 0, $facility);
	}
	/**
	 * Sends the application logs to the local Syslog server.
	 * @param	string	$traceId	Request identifier.
	 * @param	string	$text		Log text.
	 * @param	?string	$priority	Priority of the log message.
	 * @param	?string	$class		Class of the log message.
	 */
	public function log(string $traceId, string $text,
	                    ?string $priority, ?string $class) : void {
		// creation of the message
		$message = "[$traceId] ";
		if ($class)
			$message .= "($class) ";
		$message .= $text;
		// send to syslog
		syslog((self::PRIO_MAPPING[$priority] ?? LOG_NOTICE), $message);
	}
}

