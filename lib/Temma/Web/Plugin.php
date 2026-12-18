<?php

/**
 * Plugin
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2019-2024, Amaury Bouchard
 */

namespace Temma\Web;

use \Temma\Base\Log as TµLog;

/**
 * Basic object for plugin management.
 */
class Plugin extends \Temma\Web\Controller {
	/**
	 * Method called only when the plugin is executed as pre-plugin.
	 * This empty method is never executed: a plugin (or one of its parent objects) must define it to be called.
	 * The return could be an constant (e.g. `return self::EXEC_QUIT;`) or null (`return (null);`) or nothing (`return;`).
	 * Null and zero return values are the same than returning `self::EXEC_FORWARD`.
	 * @link	https://www.temma.net/documentation/flow
	 */
	public function preplugin() {
	}
	/**
	 * Method called only when the plugin is executed as post-plugin.
	 * This empty method is never executed: a plugin (or one of its parent objects) must define it to be called.
	 * The return could be an constant (e.g. `return self::EXEC_QUIT;`) or null (`return (null);`) or nothing (`return;`).
	 * Null and zero return values are the same than returning `self::EXEC_FORWARD`.
	 * @link	https://www.temma.net/documentation/flow
	 */
	public function postplugin() {
	}
	/**
	 * Method called when the plugin is executed (as pre-plugin or post-plugin), and the corresponding method
	 * (preplugin() or postplugin()) is defined neither by the plugin nor by one of its parent objects.
	 * This empty method is never executed: an error is raised if a plugin has no method to execute.
	 * The return could be an constant (e.g. `return self::EXEC_QUIT;`) or null (`return (null);`) or nothing (`return;`).
	 * Null and zero return values are the same than returning `self::EXEC_FORWARD`.
	 * @link	https://www.temma.net/documentation/flow
	 */
	public function plugin() {
	}
}

