<?php

/**
 * Auth
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2023-2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-attr_auth
 */

namespace Temma\Attributes;

use \Temma\Base\Log as TµLog;
use \Temma\Exceptions\Application as TµApplicationException;

/**
 * Attribute used to define the user authorizations needed to access to an action.
 *
 * It uses a 'currentUser' template variable, which is an associative array with at least the following keys:
 * - id:       User's identifier, set if the user is authenticated.
 * - roles:    Associative array whose keys are the user's roles (associated with the value true).
 * - services: Associative array whose keys are the services to which the user has access (associated with the value <tt>true</tt>).
 *
 * Examples:
 * - Access to authenticated users only, for all actions of a controller:
 * use \Temma\Attributes\Auth as TµAuth;
 *
 * #[TµAuth]
 * class SomeController extends \Temma\Web\Controller {
 *     public function someAction() { }
 * }
 *
 * - Access to unauthenticated users only:
 * #[TµAuth(authenticated: false)]
 *
 * - Access to administrators only:
 * #[TµAuth('admin')]
 *
 * - Access to managers only:
 * #[TµAuth('manager')
 *
 * - The same as the previous one:
 * #[TµAuth(role: 'manager')
 *
 * - Access to managers and writers:
 * #[TµAuth(role: ['manager', 'writer'])]
 *
 * - No access for rookies:
 * #[TµAuth('-rookie')]
 *
 * - Access to users with the 'manager' role, but without the 'rookie' role:
 * #[TµAuth(['manager', '-rookie'])]
 *
 * - The same as the previous one:
 * #[TµAuth(role: ['manager', '-rookie'])]
 *
 * - Access to users who have access rights on images:
 * #[TµAuth(service: 'image')]
 *
 * - No access for user who have access rights on videos:
 * #[TµAuth(service: '-video')]
 *
 * - Access to writers who have access rights on texts or images:
 * #[TµAuth(role: 'writer', service: ['text', 'image'])]
 *
 * - Access to users who are writers and reviewers at the same time:
 * #[TµAuth('writer')]
 * #[TµAuth('reviewer')]
 *
 * - Redirects unauthenticated users to the given URL:
 * #[TµAuth(redirect: '/login')]
 *
 * - Redirects non-administrators to the given URL:
 * #[TµAuth('admin', redirect: '/unauthorized')]
 *
 * - Redirects unauthenticated users, and store the requested URL in the 'authRequestedUrl' session variable:
 * #[TµAuth(storeUrl: true)]
 *
 * @see	\Temma\Web\Controller
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
class Auth extends \Temma\Web\Attribute {
	/**
	 * Constructor.
	 * @param	null|string|array	$role		(optional) One or many user roles that must be matched (at least one).
	 * @param	null|string|array	$service	(optional) One or many services that must be matched (at least one).
	 * @param	?bool			$authenticated	(optional) Tell if the user must be authenticated or not. (default value: true)
	 *							- true if the user must be authenticated.
	 *							- false if the user must not be authenticated.
	 *							- null if the user can be authenticated or not.
	 * @param	?string			$redirect	(optional) Redirection URL used if there is an authentication problem (instead of throwing an exception).
	 * @param	?string			$redirectVar	(optional) Name of the template variable which contains the redirection URL.
	 * @param	bool			$storeUrl	(optional) Tell if the requested URL must be stored in the "authRequestedUrl" session variable. (default value: false)
	 */
	public function __construct(
		protected null|string|array $role=null,
		protected null|string|array $service=null,
	        protected ?bool $authenticated=true,
		protected ?string $redirect=null,
		protected ?string $redirectVar=null,
		protected bool $storeUrl=false,
	) {
	}
	/**
	 * Processing of the attribute.
	 * @param	\Reflector	$context	Context of the element on which the attribute is applied
	 *						(ReflectionClass, ReflectionMethod or ReflectionFunction).
	 * @throws	\Temma\Exceptions\Application	If the user is not authorized.
	 * @throws	\Temma\Exceptions\FlowHalt	If the user is not authorized and a redirect URL has been given.
	 */
	public function apply(\Reflector $context) : void {
		$refusal = $this->_getRefusal();
		if (!$refusal)
			return;
		TµLog::log('Temma/Web', 'NOTE', $refusal['log']);
		// manage redirection URL
		$url = $this->redirect ?:                                  // direct URL
		       $this[$this->redirectVar] ?:                        // template variable
		       $this->_config->xtra('security', 'authRedirect') ?: // specific configuration
		       $this->_config->xtra('security', 'redirect');       // general configuration
		if ($url) {
			TµLog::log('Temma/Web', 'DEBUG', "Redirecting to '$url'.");
			// store the requested URL and the error in the session (without session, they are not stored: the
			// sessions may be disabled on purpose, e.g. for an API)
			if (!$this->_session)
				TµLog::log('Temma/Web', 'NOTE', 'No session: the requested URL and the authentication error are not stored.');
			if ($this->storeUrl)
				$this->_session?->set('authRequestedUrl', $this['URL']);
			$this->_session?->set('__authError', $refusal['error']);
			if ($refusal['data'])
				$this->_session?->set('__authErrorData', $refusal['data']);
			$this->_redirect($url);
			throw new \Temma\Exceptions\FlowHalt();
		}
		// no redirection: throw the exception
		throw new TµApplicationException($refusal['message'], $refusal['code']);
	}
	/**
	 * Tell if the current user has the authorizations required by the attribute.
	 * It does the same checks as apply(), without any other effect: no exception is thrown, no redirection is
	 * defined, nothing is written in the session nor in the log. It is useful to know if an action is accessible
	 * without executing it (to list the accessible actions, for example).
	 * The attribute must have been initialized (see the init() method).
	 * @return	bool	True if the user is authorized.
	 */
	public function isAuthorized() : bool {
		return ($this->_getRefusal() === null);
	}

	/* ********** PRIVATE METHODS ********** */
	/**
	 * Check the authorizations of the current user.
	 * @return	?array	Null if the user is authorized. Otherwise an associative array with the following keys:
	 *			- error:   (string) Identifier of the error, stored in session when the user is redirected.
	 *			- data:    (?string) Role or service which is the cause of the error, if any.
	 *			- log:     (string) Message to write in the log.
	 *			- message: (string) Message of the exception to throw.
	 *			- code:    (int) Code of the exception to throw.
	 */
	private function _getRefusal() : ?array {
		$authVariable = $this->_config->xtra('security', 'authVariable', 'currentUser');
		$user = $this[$authVariable];
		// check authentication
		if ($this->authenticated === true && !($user['id'] ?? false)) {
			return ([
				'error'   => 'not_authenticated',
				'data'    => null,
				'log'     => 'User is not authenticated (while an authenticated user is expected).',
				'message' => "User is not authenticated.",
				'code'    => TµApplicationException::AUTHENTICATION,
			]);
		}
		if ($this->authenticated === false && ($user['id'] ?? false)) {
			return ([
				'error'   => 'authenticated',
				'data'    => null,
				'log'     => 'User is authenticated (while an unauthenticated user is expected).',
				'message' => "User is authenticated.",
				'code'    => TµApplicationException::AUTHENTICATION,
			]);
		}
		// check roles
		if ($this->role) {
			$authRoles = is_array($this->role) ? $this->role : [$this->role];
			$userRoles = $user['roles'] ?? [];
			$found = false;
			foreach ($authRoles as $role) {
				// manage forbidden role
				if (mb_substr($role, 0, 1) == '-') {
					$role = mb_substr($role, 1);
					if (($userRoles[$role] ?? false)) {
						return ([
							'error'   => 'forbidden_role',
							'data'    => $role,
							'log'     => "User has the forbidden role '$role'.",
							'message' => "User has the forbidden role '$role'.",
							'code'    => TµApplicationException::UNAUTHORIZED,
						]);
					}
				}
				// manage searched role
				if (isset($userRoles[$role])) {
					$found = true;
					break;
				}
			}
			if (!$found) {
				return ([
					'error'   => 'no_role',
					'data'    => null,
					'log'     => 'User has no matching role.',
					'message' => "User has no matching role.",
					'code'    => TµApplicationException::UNAUTHORIZED,
				]);
			}
		}
		// check services
		if ($this->service) {
			$authServices = is_array($this->service) ? $this->service : [$this->service];
			$userServices = $user['services'] ?? [];
			$found = false;
			foreach ($authServices as $service) {
				// manage forbidden service
				if (mb_substr($service, 0, 1) == '-') {
					$service = mb_substr($service, 1);
					if (($userServices[$service] ?? false)) {
						return ([
							'error'   => 'forbidden_service',
							'data'    => $service,
							'log'     => "User has access to the forbidden service '$service'.",
							'message' => "User has access to the forbidden service '$service'.",
							'code'    => TµApplicationException::UNAUTHORIZED,
						]);
					}
				}
				// manage search service
				if (isset($userServices[$service])) {
					$found = true;
					break;
				}
			}
			if (!$found) {
				return ([
					'error'   => 'no_service',
					'data'    => null,
					'log'     => 'User has no matching access.',
					'message' => "User has no matching access.",
					'code'    => TµApplicationException::UNAUTHORIZED,
				]);
			}
		}
		return (null);
	}
}

