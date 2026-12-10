<?php

/**
 * LinkedIn
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-ctrl_auth
 */

namespace Temma\Auth\Sso\Providers;

/**
 * LinkedIn SSO provider ("Sign In with LinkedIn using OpenID Connect").
 *
 * LinkedIn does not support PKCE in its web flow, and does not document the nonce: an ID token
 * without nonce is accepted. The claims of the user are read from the UserInfo endpoint when
 * the ID token does not contain them.
 */
class LinkedIn extends Oidc {
	/** Default display name of the provider. */
	const string LABEL = 'LinkedIn';
	/** PKCE is not supported by the web flow of LinkedIn. */
	const bool PKCE = false;
	/** The nonce is not documented by LinkedIn. */
	const bool NONCE_REQUIRED = false;
	/** Issuers used by LinkedIn (the one of its discovery document, and the one of its documentation). */
	const array ISSUERS = ['https://www.linkedin.com/oauth', 'https://www.linkedin.com'];

	/* ********** PROTECTED METHODS ********** */
	/** No specific configuration key. */
	protected function _checkConfiguration() : void {
	}
	/**
	 * Returns the URL of the authorization endpoint.
	 * @return	string	The URL.
	 */
	protected function _getAuthorizationEndpoint() : string {
		return ('https://www.linkedin.com/oauth/v2/authorization');
	}
	/**
	 * Returns the URL of the token endpoint.
	 * @return	string	The URL.
	 */
	protected function _getTokenEndpoint() : string {
		return ('https://www.linkedin.com/oauth/v2/accessToken');
	}
	/**
	 * Returns the URL of the UserInfo endpoint.
	 * @return	?string	The URL.
	 */
	protected function _getUserinfoEndpoint() : ?string {
		return ('https://api.linkedin.com/v2/userinfo');
	}
	/**
	 * Tells how the client authenticates itself on the token endpoint.
	 * @return	string	Always 'post'.
	 */
	protected function _getClientAuthMethod() : string {
		return ('post');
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
	 * @return	bool	True if the email address is verified.
	 */
	protected function _isEmailVerified(array $claims) : bool {
		return (self::_isTrue($claims['email_verified'] ?? null));
	}
}

