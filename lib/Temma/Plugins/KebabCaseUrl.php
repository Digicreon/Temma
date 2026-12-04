<?php

/*
 * KebabCaseUrl
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2024, Amaury Bouchard
 */

namespace Temma\Plugins;

use \Temma\Base\Log as TµLog;
use \Temma\Utils\Text as TµText;

/**
 * Plugin used to convert controller and action names, from kebab case to camel case.
 * A controller or action name which contains an upper case character (camel case) gives a 404 error (NOTE log); the
 * characters without case (dashes, digits...) are accepted. A name with non-ASCII characters, or which is not in
 * canonical kebab case (underscore, dash at the beginning or at the end, double dash, dash which is not followed by a
 * letter) gives a 404 error too, so that only one URL leads to a controller or an action (`show2fa()` is reachable as
 * `show2fa`, not as `show-2fa`). Exception: with a controllers suffix (`controllersSuffix` configuration key), the URL
 * which contains the suffix leads to the controller too (`/admin-stats` and `/admin-stats-controller`).
 * This plugin must be placed after the Language and Api plugins in the list of the pre-plugins (it also converts the
 * controller with a namespace set by the Api plugin). It is not used with the Router plugin (the routes give the
 * controllers and the actions).
 * Each upper case letter of a method or controller name matches a dash followed by a letter: acronyms are written as
 * words (`showPdf()` is reachable as `show-pdf`; `showPDF()` would need `show-p-d-f`).
 * The `CONTROLLER` and `ACTION` template variables receive the converted names (without the namespace added by another
 * plugin). The keys of the `routes` configuration are compared to the converted controller name (`aboutUs`, not
 * `about-us`).
 *
 * Examples:
 * - `/my-controller`                         => `/myController`
 * - `/my-controller/some-action`             => `/myController/someAction`
 * - `/my-controller/some-action/first-param` => `/myController/someAction/first-param`
 * - `/v1/my-controller/some-action`          => `/v1/myController/someAction` (with the Api plugin)
 * - `/my-controller/someAction`              => 404 error
 * - `/my-controller-/some--action`           => 404 error
 * - `/my-controller/show-2fa`                => 404 error
 * - `/my_controller/some-action`             => 404 error
 *
 * @see	\Temma\Utils\Text::convertCase
 */
class KebabCaseUrl extends \Temma\Web\Plugin {
	/** Preplugin method. */
	public function preplugin() {
		// fetch requested controller and action names (the controller name may have a namespace added by another
		// plugin, like the version added by the Api plugin: only the last part of the name is checked and converted)
		$oldController = $this->_request->getController() ?? '';
		$oldAction = $this->_request->getAction() ?? '';
		$namespace = '';
		if (($pos = mb_strrpos($oldController, '\\')) !== false) {
			$namespace = mb_substr($oldController, 0, $pos + 1);
			$oldController = mb_substr($oldController, $pos + 1);
		}
		// the names must contain only ASCII characters: some non-ASCII lower case letters become ASCII letters when they are
		// converted to upper case ("ſ" becomes "S", "ı" becomes "I"), so "/admin-ſtats" would lead to the same controller
		// as "/admin-stats", and would bypass the rules of the web server written for "/admin-stats" => 404 error
		// (spaces are accepted: a name with spaces doesn't match any object or method)
		if (preg_match('/[^\x20-\x7E]/', $oldController . $oldAction)) {
			TµLog::log('Temma/Web', 'NOTE', 'Controller or action name with non-ASCII or control characters. Kebab case required.');
			return ($this->_httpError(404));
		}
		// if there is an upper case character, it is camel case => 404 error
		if (TµText::hasUpper($oldController) || TµText::hasUpper($oldAction)) {
			TµLog::log('Temma/Web', 'NOTE', 'Controller or action in camel case. Kebab case required.');
			return ($this->_httpError(404));
		}
		// the names must be in canonical kebab case (no underscore, no dash at the beginning or at the end, no double
		// dash, each dash followed by a letter): otherwise, several URLs would lead to the same controller or action
		foreach ([$oldController, $oldAction] as $name) {
			if ($name !== '' && !preg_match('/^[^-_]+(-\p{L}[^-_]*)*$/u', $name)) {
				TµLog::log('Temma/Web', 'NOTE', 'Controller or action name not in canonical kebab case.');
				return ($this->_httpError(404));
			}
		}
		// check if there is no dash in the controller and action names
		if (!str_contains($oldController, '-') && !str_contains($oldAction, '-'))
			return;
		// controller rewrite
		$controller = TµText::convertCase($oldController, TµText::KEBAB_CASE, TµText::CAMEL_CASE);
		$this->_request->setController($namespace . $controller);
		// action rewrite
		$action = TµText::convertCase($oldAction, TµText::KEBAB_CASE, TµText::CAMEL_CASE);
		$this->_request->setAction($action);
		// update of the template variables (without the namespace added by another plugin)
		$this['CONTROLLER'] = $controller;
		$this['ACTION'] = $action;
	}
}

