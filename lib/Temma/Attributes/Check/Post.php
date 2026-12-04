<?php

/**
 * Post
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-attr_check_post
 */

namespace Temma\Attributes\Check;

use \Temma\Base\Log as TµLog;
use \Temma\Exceptions\Application as TµApplicationException;
use \Temma\Exceptions\Http as TµHttpException;
use \Temma\Exceptions\FlowHalt as TµFlowHalt;

/**
 * Attribute used to validate POST parameters.
 *
 * This attribute can be used on a controller class (applied to all methods) or on a specific action.
 *
 * Examples:
 * ```php
 * use \Temma\Attributes\Check\Post as TµCheckPost;
 *
 * // check for a "name" parameter (string of at least 2 characters)
 * #[TµCheckPost(['name' => 'string; minLen: 2'])]
 *
 * // check for a "name" parameter (string), a "mail" parameter (email), and an optional "balance" parameter (float)
 * #[TµCheckPost([
 *     'name'     => 'string',
 *     'mail'     => 'email',
 *     'balance?' => 'float'
 * ])]
 * ```
 *
 * // definition of a redirection URL if validation fails
 * #[TµCheckPost(['name' => 'string; minLen: 2'], redirect: '/error')]
 *
 * // definition of a redirection URL (from a template variable) if validation fails
 * #[TµCheckPost(['name' => 'string; minLen: 2'], redirectVar: 'redirectUrl')]
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
class Post extends \Temma\Web\Attribute {
	/**
	 * Constructor.
	 * @param	string|array	$contract		Name of the configured contract, or name of the validation object, or
	 *							associative array of parameters to check.
	 * @param	bool		$strict			(optional) True to use strict matching. False by default.
	 * @param	?string		$redirect		(optional) Redirection URL used if the check fails.
	 * @param	?string		$redirectVar		(optional) Name of the template variable which contains the redirection URL.
	 * @param	bool		$redirectReferer	(optional) True to use the HTTP REFERER as redirection URL. True by default.
	 * @param	?string		$flashVar		(optional) Name of the session flash variable which will contain the invalid POST data in case of redirection. ("form" by default)
	 * @param	?string		$dataVar		(optional) Name of the template variable which will contain the validated POST data.
	 */
	public function __construct(
		protected string|array $contract,
		protected bool $strict=false,
		protected ?string $redirect=null,
		protected ?string $redirectVar=null,
		protected bool $redirectReferer=true,
		protected ?string $flashVar='form',
		protected ?string $dataVar=null,
	) {
	}
	/**
	 * Processing of the attribute.
	 * @param	\Reflector	$context	Context of the element on which the attribute is applied
	 *						(ReflectionClass, ReflectionMethod or ReflectionFunction).
	 * @throws	\Temma\Exceptions\Http		If the parameters are not valid and no redirect URL is available (403).
	 * @throws	\Temma\Exceptions\FlowHalt	If the parameters are not valid and a redirect URL has been given.
	 */
	public function apply(\Reflector $context) : void {
		try {
			if (!$this->dataVar) {
				$this->_request->validateInput($this->contract, 'POST', $this->strict);
			} else {
				$data = null;
				$this->_request->validateInput($this->contract, 'POST', $this->strict, $data);
				$this[$this->dataVar] = $data;
			}
		} catch (TµApplicationException $e) {
			TµLog::log('Temma/Web', 'NOTE', "POST validation failed: " . $e->getMessage());
			// manage redirection URL
			$url = $this->redirect                                  // direct URL
			       ?: $this[$this->redirectVar]                     // template variable
			       ?: ($this->redirectReferer                       // REFERER (if enabled)
			           ? ($_SERVER['HTTP_REFERER'] ?? null)
			           : null)
			       ?: $this->_config->xtra('security', 'redirect'); // config
			if ($url) {
				TµLog::log('Temma/Web', 'DEBUG', "Redirecting to '$url'.");
				// flash variable (without session, it is not stored: the sessions may be disabled on purpose)
				if ($this->flashVar && !$this->_session)
					TµLog::log('Temma/Web', 'NOTE', "No session: the '{$this->flashVar}' flash variable is not stored.");
				else if ($this->flashVar)
					$this->_session->set('__' . $this->flashVar, $_POST);
				$this->_redirect($url);
				throw new TµFlowHalt();
			}
			// no redirection URL available
			throw new TµHttpException("Forbidden.", 403);
		}
	}
}

