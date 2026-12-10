<?php

/**
 * GitHub
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-ctrl_auth
 */

namespace Temma\Auth\Sso\Providers;

use \Temma\Auth\Sso\Identity as TµSsoIdentity;
use \Temma\Exceptions\Application as TµApplicationException;

/**
 * GitHub SSO provider (OAuth 2.0).
 *
 * GitHub is not an OpenID Connect provider: the identity of the user is read from its API.
 * The identifier of the user is their numeric ID (the login can change, and be reused by someone
 * else); the email address is the primary one, if it is verified.
 */
class GitHub extends \Temma\Auth\Sso\BaseProvider {
	/** Default display name of the provider. */
	const string LABEL = 'GitHub';
	/** Default scopes (the identifier, the name and the avatar are public data). */
	const array SCOPES = ['user:email'];
	/** Version of the GitHub API. */
	const string API_VERSION = '2026-03-10';

	/* ********** PROTECTED METHODS ********** */
	/**
	 * Returns the URL of the authorization endpoint.
	 * @return	string	The URL.
	 */
	protected function _getAuthorizationEndpoint() : string {
		return ('https://github.com/login/oauth/authorize');
	}
	/**
	 * Returns the URL of the token endpoint.
	 * @return	string	The URL.
	 */
	protected function _getTokenEndpoint() : string {
		return ('https://github.com/login/oauth/access_token');
	}
	/**
	 * Returns the base URL of the GitHub API.
	 * @return	string	The URL, without trailing slash.
	 */
	protected function _getApiUrl() : string {
		return ('https://api.github.com');
	}
	/**
	 * Builds the identity of the user from the response of the token endpoint.
	 * @param	array	$tokens	Response of the token endpoint (decoded JSON object).
	 * @param	string	$nonce	Nonce of the authentication flow (not used).
	 * @return	\Temma\Auth\Sso\Identity	The identity of the user.
	 * @throws	\Temma\Exceptions\Application	If the GitHub API can't be used or returns an invalid user.
	 */
	protected function _buildIdentity(array $tokens, string $nonce) : TµSsoIdentity {
		$accessToken = self::_getString($tokens, 'access_token');
		if ($accessToken === null)
			throw new TµApplicationException("SSO provider '{$this->_name}': no access token in the response of the token endpoint.", TµApplicationException::AUTHENTICATION);
		// user
		$user = $this->_apiRequest('/user', $accessToken);
		$userId = $user['id'] ?? null;
		if (array_is_list($user) || !is_int($userId))
			throw new TµApplicationException("SSO provider '{$this->_name}': invalid user returned by the API.", TµApplicationException::DEPENDENCY);
		// primary email address, if verified
		$email = null;
		foreach ($this->_apiRequest('/user/emails?per_page=100', $accessToken) as $address) {
			if (($address['primary'] ?? null) === true && ($address['verified'] ?? null) === true) {
				$email = $address['email'] ?? null;
				break;
			}
		}
		$email = is_string($email) ? $email : null;
		return (new TµSsoIdentity(
			$this->_name,
			(string)$userId,
			$email,
			($email !== null),
			(self::_getString($user, 'name') ?? self::_getString($user, 'login')),
			self::_getString($user, 'avatar_url'),
			$user,
		));
	}
	/**
	 * Sends a request to the GitHub API.
	 * @param	string	$path		Path of the request, starting with a slash.
	 * @param	string	$accessToken	Access token of the user.
	 * @return	array	The decoded response.
	 * @throws	\Temma\Exceptions\Application	If the request fails.
	 */
	protected function _apiRequest(string $path, string $accessToken) : array {
		$response = $this->_request($this->_getApiUrl() . $path, null, [
			'Authorization'        => "Bearer $accessToken",
			'Accept'               => 'application/vnd.github+json',
			'X-GitHub-Api-Version' => static::API_VERSION,
		]);
		if ($response['code'] != 200 || $response['data'] === null) {
			$shortPath = preg_replace('/\?.*$/s', '', $path);
			throw new TµApplicationException("SSO provider '{$this->_name}': request '$shortPath' refused by the API (HTTP status {$response['code']}).", TµApplicationException::DEPENDENCY);
		}
		return ($response['data']);
	}
}

