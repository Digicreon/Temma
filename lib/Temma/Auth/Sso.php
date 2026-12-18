<?php

/**
 * Sso
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-ctrl_auth
 */

namespace Temma\Auth;

use \Temma\Auth\Sso\Identity as TµSsoIdentity;
use \Temma\Auth\Sso\Provider as TµSsoProvider;
use \Temma\Exceptions\Application as TµApplicationException;
use \Temma\Exceptions\Framework as TµFrameworkException;

/**
 * Object used to authenticate users through external identity providers (Single Sign-On),
 * with the OAuth 2.0 authorization code flow and OpenID Connect.
 *
 * It is used by the \Temma\Controllers\Auth controller, but it doesn't depend on it: an application
 * can use it in its own authentication controller.
 *
 * The providers are defined in the "x-security" extra-configuration, under the "auth" and "sso" keys.
 * Each key is the name of a provider (lower-case letters, digits and dashes); its type is its
 * name, unless a "type" key is given ("google", "microsoft", "linkedin", "github", "oidc", or the
 * name of a class implementing \Temma\Auth\Sso\Provider, starting with a backslash):
 * ```php
 * 'x-security' => [
 *     'auth' => [
 *         'sso' => [
 *             'google' => [
 *                 'clientId'     => '...',
 *                 'clientSecret' => '...',
 *             ],
 *             'staff' => [
 *                 'type'         => 'oidc',
 *                 'label'        => 'Staff account',
 *                 'issuer'       => 'https://sso.example.com/realms/main',
 *                 'clientId'     => '...',
 *                 'clientSecret' => '...',
 *             ],
 *         ],
 *     ],
 * ],
 * ```
 *
 * Usage, in a controller:
 * ```php
 * // first action: redirection of the user to the provider
 * $sso = $this->_loader['\Temma\Auth\Sso'];
 * return ($this->_redirect($sso->getAuthorizationUrl('google', 'https://www.example.com/auth/callback/google')));
 *
 * // second action (the one of the redirect URI): identity of the user
 * $identity = $sso->authenticate('google', $_GET);
 * ```
 *
 * The state of the authentication flow is stored in session, between the two calls.
 */
class Sso {
	/** Name of the session variable which contains the pending authentication flow. */
	const string SESSION_KEY = 'ssoFlow';
	/** Lifetime of a pending authentication flow, in seconds. */
	const int FLOW_LIFETIME = 600;
	/** Regular expression of the provider names. */
	const string NAME_REGEX = '/^[a-z][a-z0-9-]{0,49}$/';
	/** Provider classes, indexed by type. */
	const array TYPES = [
		'google'    => '\Temma\Auth\Sso\Providers\Google',
		'microsoft' => '\Temma\Auth\Sso\Providers\Microsoft',
		'linkedin'  => '\Temma\Auth\Sso\Providers\LinkedIn',
		'github'    => '\Temma\Auth\Sso\Providers\GitHub',
		'oidc'      => '\Temma\Auth\Sso\Providers\Oidc',
	];
	/** Dependency injection container. */
	protected \Temma\Base\Loader $_loader;
	/** Instantiated providers, indexed by name. */
	protected array $_providers = [];

	/**
	 * Constructor.
	 * @param	\Temma\Base\Loader	$loader	Dependency injection container.
	 */
	public function __construct(\Temma\Base\Loader $loader) {
		$this->_loader = $loader;
	}
	/**
	 * Tells if a provider is configured.
	 * @param	string	$name	Name of the provider.
	 * @return	bool	True if the provider is configured.
	 * @throws	\Temma\Exceptions\Framework	If the SSO configuration is not valid.
	 */
	public function hasProvider(string $name) : bool {
		return (isset($this->_getConfiguration()[$name]));
	}
	/**
	 * Returns the configured providers.
	 * @return	array	Associative array (provider name => display name), in the order of the configuration.
	 * @throws	\Temma\Exceptions\Framework	If the configuration of a provider is not valid.
	 */
	public function getProviders() : array {
		$providers = [];
		foreach (array_keys($this->_getConfiguration()) as $name) {
			$name = (string)$name;
			$providers[$name] = $this->getProvider($name)->getLabel();
		}
		return ($providers);
	}
	/**
	 * Returns a provider.
	 * @param	string	$name	Name of the provider.
	 * @return	\Temma\Auth\Sso\Provider	The provider object.
	 * @throws	\Temma\Exceptions\Framework	If the provider is not configured, or if its configuration is not valid.
	 */
	public function getProvider(string $name) : TµSsoProvider {
		if (isset($this->_providers[$name]))
			return ($this->_providers[$name]);
		// configuration of the provider
		$conf = $this->_getConfiguration()[$name] ?? null;
		if ($conf === null)
			throw new TµFrameworkException("Unknown SSO provider.", TµFrameworkException::CONFIG);
		if (!preg_match(static::NAME_REGEX, $name))
			throw new TµFrameworkException("Invalid SSO provider name '$name'.", TµFrameworkException::CONFIG);
		if (!is_array($conf))
			throw new TµFrameworkException("SSO provider '$name': invalid configuration.", TµFrameworkException::CONFIG);
		// class of the provider
		$type = $conf['type'] ?? $name;
		$class = (is_string($type) && str_starts_with($type, '\\')) ? $type :
		         (is_string($type) ? (static::TYPES[$type] ?? null) : null);
		if (!$class || !is_a($class, TµSsoProvider::class, true))
			throw new TµFrameworkException("SSO provider '$name': unknown type.", TµFrameworkException::CONFIG);
		$this->_providers[$name] = new $class($name, $conf, $this->_loader);
		return ($this->_providers[$name]);
	}
	/**
	 * Starts an authentication flow: the pending flow is stored in session, and the URL of the
	 * provider's authorization page is returned. The user must be redirected to this URL.
	 * There is one pending flow per session: starting a flow replaces the previous one.
	 * @param	string	$name		Name of the provider.
	 * @param	string	$redirectUri	URL where the provider sends the user back (it must be registered at the provider).
	 * @return	string	The URL of the provider's authorization page.
	 * @throws	\Temma\Exceptions\Framework	If the provider is not configured, if its configuration is not valid,
	 *						or if there is no session.
	 * @throws	\Temma\Exceptions\Application	If the URL can't be generated (provider not reachable).
	 */
	public function getAuthorizationUrl(string $name, string $redirectUri) : string {
		$provider = $this->getProvider($name);
		$session = $this->_getSession();
		// creation of the flow
		$flow = [
			'provider'    => $name,
			'state'       => bin2hex(random_bytes(16)),
			'nonce'       => bin2hex(random_bytes(16)),
			'verifier'    => self::_base64UrlEncode(random_bytes(32)),
			'redirectUri' => $redirectUri,
			'expiration'  => time() + static::FLOW_LIFETIME,
		];
		$challenge = self::_base64UrlEncode(hash('sha256', $flow['verifier'], true));
		$url = $provider->getAuthorizationUrl($redirectUri, $flow['state'], $flow['nonce'], $challenge);
		$session->set(static::SESSION_KEY, $flow);
		return ($url);
	}
	/**
	 * Ends an authentication flow, when the provider has sent the user back to the redirect URI.
	 * The pending flow is removed from the session, whatever the result.
	 * @param	string	$name	Name of the provider.
	 * @param	array	$params	Query parameters received on the redirect URI ($_GET).
	 * @return	\Temma\Auth\Sso\Identity	The identity of the user.
	 * @throws	\Temma\Exceptions\Framework	If the provider is not configured, if its configuration is not valid,
	 *						or if there is no session.
	 * @throws	\Temma\Exceptions\Application	If the flow is not valid or if the provider refused the authentication
	 *						(AUTHENTICATION code), or if the provider can't be reached (DEPENDENCY code).
	 */
	public function authenticate(string $name, array $params) : TµSsoIdentity {
		// the pending flow can be used only once
		$flow = $this->_getSession()->extract(static::SESSION_KEY);
		$provider = $this->getProvider($name);
		// check the flow
		if (!is_array($flow) || ($flow['expiration'] ?? 0) < time())
			throw new TµApplicationException("SSO provider '$name': no pending authentication flow.", TµApplicationException::AUTHENTICATION);
		if (($flow['provider'] ?? null) !== $name)
			throw new TµApplicationException("SSO provider '$name': the pending authentication flow uses another provider.", TµApplicationException::AUTHENTICATION);
		$state = $params['state'] ?? null;
		if (!is_string($state) || $state === '' || !hash_equals((string)($flow['state'] ?? ''), $state))
			throw new TµApplicationException("SSO provider '$name': unexpected state.", TµApplicationException::AUTHENTICATION);
		// error returned by the provider
		if (isset($params['error'])) {
			$error = self::_cleanText($params['error']);
			$description = self::_cleanText($params['error_description'] ?? '');
			throw new TµApplicationException("SSO provider '$name': authentication refused ($error" . ($description ? ": $description" : '') . ').',
			                                 TµApplicationException::AUTHENTICATION);
		}
		// authorization code
		$code = $params['code'] ?? null;
		if (!is_string($code) || $code === '')
			throw new TµApplicationException("SSO provider '$name': no authorization code.", TµApplicationException::AUTHENTICATION);
		return ($provider->getIdentity($code, (string)($flow['redirectUri'] ?? ''), (string)($flow['nonce'] ?? ''), (string)($flow['verifier'] ?? '')));
	}

	/* ********** PROTECTED METHODS ********** */
	/**
	 * Returns the configuration of the providers.
	 * @return	array	Associative array (provider name => configuration).
	 * @throws	\Temma\Exceptions\Framework	If the configuration is not valid.
	 */
	protected function _getConfiguration() : array {
		$authConf = $this->_loader->get('config', null, false)?->xtra('security', 'auth');
		$conf = $authConf['sso'] ?? [];
		if (!is_array($conf))
			throw new TµFrameworkException("Invalid SSO configuration.", TµFrameworkException::CONFIG);
		return ($conf);
	}
	/**
	 * Returns the session.
	 * @return	\Temma\Base\Session	The session object.
	 * @throws	\Temma\Exceptions\Framework	If there is no session.
	 */
	protected function _getSession() : \Temma\Base\Session {
		$session = $this->_loader->get('session', null, false);
		if (!$session instanceof \Temma\Base\Session)
			throw new TµFrameworkException("SSO authentication needs the sessions.", TµFrameworkException::CONFIG);
		return ($session);
	}
	/**
	 * Encodes a binary string in Base64url, without padding.
	 * @param	string	$data	The binary string.
	 * @return	string	The encoded string.
	 */
	static protected function _base64UrlEncode(string $data) : string {
		return (rtrim(strtr(base64_encode($data), '+/', '-_'), '='));
	}
	/**
	 * Cleans a text received from outside, to write it in an error message: non-scalar values are
	 * ignored, the text is truncated, and the non-printable or non-ASCII characters are replaced.
	 * @param	mixed	$text	The text.
	 * @return	string	The cleaned text.
	 */
	static protected function _cleanText(mixed $text) : string {
		if (!is_scalar($text))
			return ('');
		return (preg_replace('/[^\x20-\x7E]/', '?', mb_substr((string)$text, 0, 200)));
	}
}

