<?php

/**
 * Google
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-ctrl_auth
 */

namespace Temma\Auth\Sso\Providers;

use \Temma\Exceptions\Framework as TµFrameworkException;

/**
 * Google SSO provider (OpenID Connect).
 *
 * Specific configuration key:
 * - hostedDomain: (string) Google Workspace domain. Only the accounts of this organization are accepted.
 *
 * An email address is considered verified only when Google is authoritative for it: "@gmail.com"
 * addresses and Google Workspace accounts. For a Google account created with a third-party address,
 * Google only verified the address when the account was created.
 */
class Google extends Oidc {
	/** Default display name of the provider. */
	const string LABEL = 'Google';
	/** Issuers used by Google in its ID tokens. */
	const array ISSUERS = ['https://accounts.google.com', 'accounts.google.com'];

	/* ********** PROTECTED METHODS ********** */
	/**
	 * Checks the configuration keys which are specific to the provider.
	 * @throws	\Temma\Exceptions\Framework	If the configuration is not valid.
	 */
	protected function _checkConfiguration() : void {
		if (isset($this->_conf['hostedDomain']) && (!is_string($this->_conf['hostedDomain']) || $this->_conf['hostedDomain'] === ''))
			throw new TµFrameworkException("SSO provider '{$this->_name}': 'hostedDomain' must be a non-empty string.", TµFrameworkException::CONFIG);
	}
	/**
	 * Returns the URL of the authorization endpoint.
	 * @return	string	The URL.
	 */
	protected function _getAuthorizationEndpoint() : string {
		return ('https://accounts.google.com/o/oauth2/v2/auth');
	}
	/**
	 * Returns the URL of the token endpoint.
	 * @return	string	The URL.
	 */
	protected function _getTokenEndpoint() : string {
		return ('https://oauth2.googleapis.com/token');
	}
	/**
	 * Returns the URL of the UserInfo endpoint.
	 * @return	?string	Always null (the claims are in the ID token).
	 */
	protected function _getUserinfoEndpoint() : ?string {
		return (null);
	}
	/**
	 * Tells how the client authenticates itself on the token endpoint.
	 * @return	string	Always 'post'.
	 */
	protected function _getClientAuthMethod() : string {
		return ('post');
	}
	/**
	 * Returns the parameters added to the authorization URL.
	 * @param	string	$nonce	Nonce of the authentication flow.
	 * @return	array	Associative array of parameters.
	 */
	protected function _getAuthorizationParams(string $nonce) : array {
		$params = parent::_getAuthorizationParams($nonce);
		// the "hd" parameter only pre-selects the account: the "hd" claim is checked afterwards
		if (isset($this->_conf['hostedDomain']))
			$params['hd'] = $this->_conf['hostedDomain'];
		return ($params);
	}
	/**
	 * Checks the claims of an ID token.
	 * @param	array	$claims	Claims of the ID token.
	 * @param	string	$nonce	Nonce of the authentication flow.
	 * @throws	\Temma\Exceptions\Application	If a claim is not valid.
	 */
	protected function _checkClaims(array $claims, string $nonce) : void {
		parent::_checkClaims($claims, $nonce);
		if (!isset($this->_conf['hostedDomain']))
			return;
		$domain = self::_getString($claims, 'hd');
		if ($domain === null || mb_strtolower($domain) !== mb_strtolower($this->_conf['hostedDomain']))
			$this->_refuse("the account does not belong to the expected Google Workspace domain");
	}
	/**
	 * Tells if the issuer of an ID token is the expected one.
	 * @param	array	$claims	Claims of the ID token.
	 * @return	bool	True if the issuer is valid.
	 */
	protected function _isIssuerValid(array $claims) : bool {
		return (in_array(($claims['iss'] ?? null), static::ISSUERS, true));
	}
	/**
	 * Tells if the provider certifies that the user owns their email address.
	 * @param	array	$claims	Claims of the user.
	 * @return	bool	True if the email address is verified, and if Google is authoritative for it.
	 */
	protected function _isEmailVerified(array $claims) : bool {
		if (!self::_isTrue($claims['email_verified'] ?? null))
			return (false);
		$email = mb_strtolower(self::_getString($claims, 'email') ?? '');
		return (str_ends_with($email, '@gmail.com') || self::_getString($claims, 'hd') !== null);
	}
}

