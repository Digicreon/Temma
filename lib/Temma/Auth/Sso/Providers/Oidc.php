<?php

/**
 * Oidc
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-ctrl_auth
 */

namespace Temma\Auth\Sso\Providers;

use \Temma\Base\Log as TµLog;
use \Temma\Auth\Sso\Identity as TµSsoIdentity;
use \Temma\Exceptions\Application as TµApplicationException;
use \Temma\Exceptions\Framework as TµFrameworkException;

/**
 * Generic OpenID Connect provider, usable with any compliant identity provider (Keycloak, Okta,
 * Auth0, Authentik, GitLab...). It is also the parent class of the OpenID Connect providers
 * shipped with Temma (Google, Microsoft, LinkedIn).
 *
 * Specific configuration keys:
 * - issuer: (string) Issuer identifier, exactly as published by the provider. Mandatory.
 * - authorizationEndpoint, tokenEndpoint: (string) Endpoints. When both are given, the discovery
 *   document of the provider is not fetched.
 * - userinfoEndpoint: (string) UserInfo endpoint, used with the two previous keys.
 * - trustEmail: (bool) True if the email addresses of the provider are trusted even without
 *   "email_verified" claim. False by default.
 *
 * The signature of the ID token is not verified: the token is always received directly from the
 * token endpoint, over TLS, which is allowed by OpenID Connect Core (section 3.1.3.7).
 */
class Oidc extends \Temma\Auth\Sso\BaseProvider {
	/** Default scopes. */
	const array SCOPES = ['openid', 'email', 'profile'];
	/** Tell if the ID token must contain the nonce of the authentication flow. */
	const bool NONCE_REQUIRED = true;
	/** Tolerance on the dates of the ID token, in seconds. */
	const int CLOCK_TOLERANCE = 60;
	/** Lifetime of the cached discovery document, in seconds. */
	const int DISCOVERY_TTL = 86400;
	/** Endpoints and metadata of the provider. */
	protected ?array $_metadata = null;

	/* ********** PROTECTED METHODS ********** */
	/**
	 * Checks the configuration keys which are specific to the provider.
	 * @throws	\Temma\Exceptions\Framework	If the configuration is not valid.
	 */
	protected function _checkConfiguration() : void {
		$issuer = $this->_conf['issuer'] ?? null;
		if (!is_string($issuer) || !$this->_isSecureUrl($issuer))
			throw new TµFrameworkException("SSO provider '{$this->_name}': missing or insecure 'issuer' configuration.", TµFrameworkException::CONFIG);
		foreach (['authorizationEndpoint', 'tokenEndpoint', 'userinfoEndpoint'] as $key) {
			if (isset($this->_conf[$key]) && (!is_string($this->_conf[$key]) || !$this->_isSecureUrl($this->_conf[$key])))
				throw new TµFrameworkException("SSO provider '{$this->_name}': invalid or insecure '$key' configuration.", TµFrameworkException::CONFIG);
		}
		if (isset($this->_conf['trustEmail']) && !is_bool($this->_conf['trustEmail']))
			throw new TµFrameworkException("SSO provider '{$this->_name}': 'trustEmail' must be a boolean.", TµFrameworkException::CONFIG);
	}
	/**
	 * Returns the URL of the authorization endpoint.
	 * @return	string	The URL.
	 * @throws	\Temma\Exceptions\Application	If the discovery document can't be fetched.
	 */
	protected function _getAuthorizationEndpoint() : string {
		return ($this->_getMetadata()['authorization_endpoint']);
	}
	/**
	 * Returns the URL of the token endpoint.
	 * @return	string	The URL.
	 * @throws	\Temma\Exceptions\Application	If the discovery document can't be fetched.
	 */
	protected function _getTokenEndpoint() : string {
		return ($this->_getMetadata()['token_endpoint']);
	}
	/**
	 * Returns the URL of the UserInfo endpoint.
	 * @return	?string	The URL, or null if the provider has no such endpoint.
	 * @throws	\Temma\Exceptions\Application	If the discovery document can't be fetched.
	 */
	protected function _getUserinfoEndpoint() : ?string {
		return ($this->_getMetadata()['userinfo_endpoint'] ?? null);
	}
	/**
	 * Tells how the client authenticates itself on the token endpoint: HTTP Basic authentication
	 * (default method of OpenID Connect), unless the provider only announces the "client_secret_post" method.
	 * @return	string	'post' or 'basic'.
	 * @throws	\Temma\Exceptions\Application	If the discovery document can't be fetched.
	 */
	protected function _getClientAuthMethod() : string {
		$methods = $this->_getMetadata()['token_endpoint_auth_methods_supported'] ?? null;
		if (is_array($methods) && in_array('client_secret_post', $methods) && !in_array('client_secret_basic', $methods))
			return ('post');
		return ('basic');
	}
	/**
	 * Returns the parameters added to the authorization URL.
	 * @param	string	$nonce	Nonce of the authentication flow.
	 * @return	array	Associative array of parameters.
	 */
	protected function _getAuthorizationParams(string $nonce) : array {
		return (['nonce' => $nonce]);
	}
	/**
	 * Builds the identity of the user from the response of the token endpoint.
	 * @param	array	$tokens	Response of the token endpoint (decoded JSON object).
	 * @param	string	$nonce	Nonce of the authentication flow.
	 * @return	\Temma\Auth\Sso\Identity	The identity of the user.
	 * @throws	\Temma\Exceptions\Application	If the ID token is missing or not valid.
	 */
	protected function _buildIdentity(array $tokens, string $nonce) : TµSsoIdentity {
		// ID token
		$idToken = self::_getString($tokens, 'id_token');
		if ($idToken === null)
			throw new TµApplicationException("SSO provider '{$this->_name}': no ID token in the response of the token endpoint.", TµApplicationException::AUTHENTICATION);
		$claims = $this->_decodeIdToken($idToken);
		$this->_checkClaims($claims, $nonce);
		// claims given by the UserInfo endpoint
		$claims = $this->_addUserinfoClaims($claims, $tokens);
		return (new TµSsoIdentity(
			$this->_name,
			$claims['sub'],
			self::_getString($claims, 'email'),
			$this->_isEmailVerified($claims),
			self::_getString($claims, 'name'),
			self::_getString($claims, 'picture'),
			$claims,
		));
	}
	/**
	 * Checks the claims of an ID token.
	 * @param	array	$claims	Claims of the ID token.
	 * @param	string	$nonce	Nonce of the authentication flow.
	 * @throws	\Temma\Exceptions\Application	If a claim is not valid.
	 */
	protected function _checkClaims(array $claims, string $nonce) : void {
		// issuer
		if (!$this->_isIssuerValid($claims))
			$this->_refuse("unexpected issuer");
		// audience
		$audience = $claims['aud'] ?? null;
		if (is_string($audience))
			$audience = [$audience];
		if (!is_array($audience) || !$audience || array_filter($audience, fn(mixed $value) => ($value !== $this->_clientId)))
			$this->_refuse("unexpected audience");
		if (isset($claims['azp']) && $claims['azp'] !== $this->_clientId)
			$this->_refuse("unexpected authorized party");
		// dates
		$now = time();
		$expiration = $claims['exp'] ?? null;
		if ((!is_int($expiration) && !is_float($expiration)) || ($expiration + static::CLOCK_TOLERANCE) <= $now)
			$this->_refuse("expired ID token");
		$issuedAt = $claims['iat'] ?? null;
		if ($issuedAt !== null && ((!is_int($issuedAt) && !is_float($issuedAt)) || $issuedAt > ($now + static::CLOCK_TOLERANCE)))
			$this->_refuse("ID token issued in the future");
		// nonce
		$tokenNonce = $claims['nonce'] ?? null;
		if ($tokenNonce === null) {
			if (static::NONCE_REQUIRED)
				$this->_refuse("no nonce in the ID token");
		} else if (!is_string($tokenNonce) || !hash_equals($nonce, $tokenNonce))
			$this->_refuse("unexpected nonce");
		// subject
		if (self::_getString($claims, 'sub') === null)
			$this->_refuse("no subject in the ID token");
	}
	/**
	 * Tells if the issuer of an ID token is the expected one.
	 * @param	array	$claims	Claims of the ID token.
	 * @return	bool	True if the issuer is valid.
	 */
	protected function _isIssuerValid(array $claims) : bool {
		return (($claims['iss'] ?? null) === $this->_conf['issuer']);
	}
	/**
	 * Tells if the provider certifies that the user owns their email address.
	 * @param	array	$claims	Claims of the user.
	 * @return	bool	True if the email address is verified.
	 */
	protected function _isEmailVerified(array $claims) : bool {
		if (!isset($claims['email_verified']))
			return (($this->_conf['trustEmail'] ?? false) === true);
		return (self::_isTrue($claims['email_verified']));
	}
	/**
	 * Adds the claims given by the UserInfo endpoint, if the ID token has no email address.
	 * A failure of the request is logged and ignored.
	 * @param	array	$claims	Claims of the ID token.
	 * @param	array	$tokens	Response of the token endpoint.
	 * @return	array	The claims, with the ones of the UserInfo endpoint if it was called.
	 * @throws	\Temma\Exceptions\Application	If the UserInfo response is about another user.
	 */
	protected function _addUserinfoClaims(array $claims, array $tokens) : array {
		$accessToken = self::_getString($tokens, 'access_token');
		if (isset($claims['email']) || $accessToken === null)
			return ($claims);
		try {
			if (!($endpoint = $this->_getUserinfoEndpoint()))
				return ($claims);
			$response = $this->_request($endpoint, null, ['Authorization' => "Bearer $accessToken"]);
		} catch (TµApplicationException $e) {
			TµLog::log('Temma/Web', 'WARN', $e->getMessage());
			return ($claims);
		}
		$userinfo = $response['data'];
		if ($response['code'] != 200 || !$userinfo || array_is_list($userinfo)) {
			TµLog::log('Temma/Web', 'WARN', "SSO provider '{$this->_name}': invalid response from the UserInfo endpoint (HTTP status {$response['code']}).");
			return ($claims);
		}
		if (($userinfo['sub'] ?? null) !== $claims['sub'])
			$this->_refuse("the UserInfo response is about another user");
		// the email address and its verification status must come from the same source
		unset($claims['email_verified']);
		return ($claims + $userinfo);
	}
	/**
	 * Returns the endpoints and metadata of the provider, from the configuration, the cache
	 * or the discovery document.
	 * @return	array	Associative array with the 'authorization_endpoint' and 'token_endpoint' keys, and the
	 *			optional 'userinfo_endpoint' and 'token_endpoint_auth_methods_supported' keys.
	 * @throws	\Temma\Exceptions\Application	If the discovery document can't be fetched or is not valid.
	 */
	protected function _getMetadata() : array {
		if ($this->_metadata !== null)
			return ($this->_metadata);
		// endpoints given in the configuration
		if (isset($this->_conf['authorizationEndpoint']) && isset($this->_conf['tokenEndpoint'])) {
			$this->_metadata = [
				'authorization_endpoint' => $this->_conf['authorizationEndpoint'],
				'token_endpoint'         => $this->_conf['tokenEndpoint'],
				'userinfo_endpoint'      => $this->_conf['userinfoEndpoint'] ?? null,
			];
			return ($this->_metadata);
		}
		// cached discovery document (a failure of the cache is logged and ignored)
		$issuer = $this->_conf['issuer'];
		$cache = $this->_loader->get('dataSources', null, false)['cache'] ?? null;
		$cacheKey = 'temma-sso-discovery:' . hash('sha256', $issuer);
		try {
			$metadata = $cache?->get($cacheKey);
		} catch (\Exception $e) {
			TµLog::log('Temma/Web', 'WARN', "SSO provider '{$this->_name}': unable to read the cache (" . $e->getMessage() . ').');
			$metadata = null;
		}
		if (is_array($metadata) && ($metadata['expiration'] ?? 0) > time() && $this->_isMetadataValid($metadata)) {
			$this->_metadata = $metadata;
			return ($this->_metadata);
		}
		// discovery document
		$response = $this->_request(rtrim($issuer, '/') . '/.well-known/openid-configuration');
		$data = $response['data'];
		if ($response['code'] != 200 || ($data['issuer'] ?? null) !== $issuer || !$this->_isMetadataValid($data))
			throw new TµApplicationException("SSO provider '{$this->_name}': invalid discovery document (HTTP status {$response['code']}).", TµApplicationException::DEPENDENCY);
		$this->_metadata = [
			'authorization_endpoint' => $data['authorization_endpoint'],
			'token_endpoint'         => $data['token_endpoint'],
			'userinfo_endpoint'      => $data['userinfo_endpoint'] ?? null,
			'token_endpoint_auth_methods_supported' => is_array($data['token_endpoint_auth_methods_supported'] ?? null) ? $data['token_endpoint_auth_methods_supported'] : null,
			'expiration'             => time() + static::DISCOVERY_TTL,
		];
		try {
			$cache?->set($cacheKey, $this->_metadata, ['expiration' => static::DISCOVERY_TTL]);
		} catch (\Exception $e) {
			TµLog::log('Temma/Web', 'WARN', "SSO provider '{$this->_name}': unable to write in the cache (" . $e->getMessage() . ').');
		}
		return ($this->_metadata);
	}
	/**
	 * Tells if the endpoints of a discovery document can be used: the authorization and token endpoints
	 * are mandatory, the UserInfo endpoint is optional, and all of them must be secure URLs. HTTP is
	 * accepted (on loopback hosts) only if the issuer itself uses HTTP.
	 * @param	array	$metadata	The discovery document.
	 * @return	bool	True if the endpoints can be used.
	 */
	protected function _isMetadataValid(array $metadata) : bool {
		$httpAllowed = str_starts_with(mb_strtolower($this->_conf['issuer']), 'http:');
		foreach (['authorization_endpoint' => true, 'token_endpoint' => true, 'userinfo_endpoint' => false] as $key => $mandatory) {
			$url = $metadata[$key] ?? null;
			if ($url === null && !$mandatory)
				continue;
			if (!is_string($url) || !$this->_isSecureUrl($url) || (!$httpAllowed && !str_starts_with(mb_strtolower($url), 'https:')))
				return (false);
		}
		return (true);
	}
	/**
	 * Decodes the payload of an ID token, without verifying its signature.
	 * @param	string	$idToken	The ID token (JWT).
	 * @return	array	The claims.
	 * @throws	\Temma\Exceptions\Application	If the ID token is malformed.
	 */
	protected function _decodeIdToken(string $idToken) : array {
		$parts = explode('.', $idToken);
		$claims = null;
		if (count($parts) == 3) {
			$payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
			$claims = ($payload === false) ? null : json_decode($payload, true);
		}
		if (!is_array($claims) || !$claims || array_is_list($claims))
			$this->_refuse("malformed ID token");
		return ($claims);
	}
	/**
	 * Refuses the identity returned by the provider.
	 * @param	string	$reason	Reason of the refusal.
	 * @throws	\Temma\Exceptions\Application	Always.
	 */
	protected function _refuse(string $reason) : never {
		throw new TµApplicationException("SSO provider '{$this->_name}': $reason.", TµApplicationException::AUTHENTICATION);
	}
	/**
	 * Tells if a claim is true, given as a boolean or as a string (some providers send "true").
	 * @param	mixed	$value	Value of the claim.
	 * @return	bool	True if the claim is true.
	 */
	static protected function _isTrue(mixed $value) : bool {
		return ($value === true || $value === 'true');
	}
}

