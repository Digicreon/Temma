<?php

/**
 * Provider
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-ctrl_auth
 */

namespace Temma\Auth\Sso;

/**
 * Interface of the SSO providers used by the \Temma\Auth\Sso object.
 *
 * A provider knows how to send a user to the authentication page of an identity provider
 * (Google, Microsoft...), and how to get the identity of the user when they come back.
 * Providers are stateless: the state of the authentication flow (state, nonce, PKCE verifier)
 * is managed by the \Temma\Auth\Sso object.
 */
interface Provider {
	/**
	 * Constructor.
	 * @param	string			$name	Name of the provider, as defined in the configuration.
	 * @param	array			$conf	Configuration of the provider.
	 * @param	\Temma\Base\Loader	$loader	Dependency injection container.
	 * @throws	\Temma\Exceptions\Framework	If the configuration is not valid.
	 */
	public function __construct(string $name, array $conf, \Temma\Base\Loader $loader);
	/**
	 * Returns the display name of the provider.
	 * @return	string	The display name.
	 */
	public function getLabel() : string;
	/**
	 * Returns the URL of the provider's authorization page, where the user must be redirected.
	 * @param	string	$redirectUri	URL where the provider sends the user back.
	 * @param	string	$state		Random value, sent back by the provider.
	 * @param	string	$nonce		Random value, written by the provider in the ID token.
	 * @param	string	$codeChallenge	PKCE code challenge (S256 method).
	 * @return	string	The URL.
	 * @throws	\Temma\Exceptions\Application	If the URL can't be generated (provider not reachable).
	 */
	public function getAuthorizationUrl(string $redirectUri, string $state, string $nonce, string $codeChallenge) : string;
	/**
	 * Exchanges an authorization code and returns the identity of the user.
	 * @param	string	$code		Authorization code received from the provider.
	 * @param	string	$redirectUri	Redirect URI used to get the authorization code.
	 * @param	string	$nonce		Nonce given to getAuthorizationUrl().
	 * @param	string	$codeVerifier	PKCE code verifier, from which the code challenge was computed.
	 * @return	\Temma\Auth\Sso\Identity	The identity of the user.
	 * @throws	\Temma\Exceptions\Application	If the provider can't be reached or returns an unusable response
	 *						(DEPENDENCY code), or if it refuses the authorization code or
	 *						returns an invalid identity (AUTHENTICATION code).
	 */
	public function getIdentity(string $code, string $redirectUri, string $nonce, string $codeVerifier) : Identity;
}

