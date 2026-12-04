<?php

/**
 * Framework
 * @author      Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2007-2026, Amaury Bouchard
 */

namespace Temma\Exceptions;

/**
 * Exception for Temma framework errors.
 */
class Framework extends \Exception {
	/** Configuration error. */
	const CONFIG = 0;
	/** Controller loading error. */
	const NO_CONTROLLER = 1;
	/** No action available. */
	const NO_ACTION = 2;
	/** No view available. */
	const NO_VIEW = 3;
	/** No template available. */
	const NO_TEMPLATE = 4;
	/** Routing error. */
	const ROUTE = 5;
	/** Bad output data. */
	const BAD_OUTPUT = 6;
	/** Missing dependency (PHP extension or library). */
	const DEPENDENCY = 7;
}

