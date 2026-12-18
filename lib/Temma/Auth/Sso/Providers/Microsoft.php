<?php

/**
 * Microsoft
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-ctrl_auth
 */

namespace Temma\Auth\Sso\Providers;

use \Temma\Exceptions\Framework as TµFrameworkException;

/**
 * Microsoft SSO provider (Microsoft identity platform, OpenID Connect): work and school accounts
 * (Entra ID) and personal Microsoft accounts.
 *
 * Specific configuration key:
 * - tenant: (string) Tenant ID, tenant domain, "organizations" (any work or school account),
 *   "consumers" (personal accounts) or "common" (all accounts, by default).
 *
 * Microsoft does not certify the "email" claim, which is copied from the directory of the user's
 * tenant. An email address is considered verified only if:
 * - the provider is restricted to one tenant (tenant ID or domain), whose administrator is trusted;
 * - or the "xms_edov" claim is true (optional claim, to add to the ID token in the application registration);
 * - or the user has a personal Microsoft account.
 */
class Microsoft extends Oidc {
	/** Default display name of the provider. */
	const string LABEL = 'Microsoft';
	/** Tenant values which accept the accounts of several tenants. */
	const array SHARED_TENANTS = ['common', 'organizations', 'consumers'];
	/** Identifier of the tenant of the personal Microsoft accounts. */
	const string CONSUMER_TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';
	/** Regular expression of a tenant identifier. */
	const string TENANT_ID_REGEX = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/Di';
	/** Tenant used in the endpoints. */
	protected string $_tenant = 'common';

	/* ********** PROTECTED METHODS ********** */
	/**
	 * Checks the configuration keys which are specific to the provider.
	 * @throws	\Temma\Exceptions\Framework	If the configuration is not valid.
	 */
	protected function _checkConfiguration() : void {
		$tenant = $this->_conf['tenant'] ?? 'common';
		if (!is_string($tenant) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]*$/D', $tenant))
			throw new TµFrameworkException("SSO provider '{$this->_name}': invalid 'tenant' configuration.", TµFrameworkException::CONFIG);
		// tenants are case-insensitive (the shared ones are compared in lower case)
		$this->_tenant = mb_strtolower($tenant);
	}
	/**
	 * Returns the URL of the authorization endpoint.
	 * @return	string	The URL.
	 */
	protected function _getAuthorizationEndpoint() : string {
		return ("https://login.microsoftonline.com/{$this->_tenant}/oauth2/v2.0/authorize");
	}
	/**
	 * Returns the URL of the token endpoint.
	 * @return	string	The URL.
	 */
	protected function _getTokenEndpoint() : string {
		return ("https://login.microsoftonline.com/{$this->_tenant}/oauth2/v2.0/token");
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
	 * Tells if the issuer of an ID token is the expected one: the issuer contains the identifier
	 * of the user's tenant, which must be the configured one if there is one.
	 * @param	array	$claims	Claims of the ID token.
	 * @return	bool	True if the issuer is valid.
	 */
	protected function _isIssuerValid(array $claims) : bool {
		$tenantId = self::_getString($claims, 'tid');
		if ($tenantId === null || !preg_match(static::TENANT_ID_REGEX, $tenantId) ||
		    ($claims['iss'] ?? null) !== "https://login.microsoftonline.com/$tenantId/v2.0")
			return (false);
		// the tenant of the user must be the configured one
		if (preg_match(static::TENANT_ID_REGEX, $this->_tenant))
			return (mb_strtolower($tenantId) === $this->_tenant);
		if ($this->_tenant == 'consumers')
			return (mb_strtolower($tenantId) === static::CONSUMER_TENANT);
		return (true);
	}
	/**
	 * Tells if the provider certifies that the user owns their email address.
	 * @param	array	$claims	Claims of the user.
	 * @return	bool	True if the email address is verified.
	 */
	protected function _isEmailVerified(array $claims) : bool {
		if (self::_getString($claims, 'email') === null)
			return (false);
		// single-tenant application: the administrator of the tenant is trusted
		if (!in_array($this->_tenant, static::SHARED_TENANTS))
			return (true);
		// domain of the address verified by Microsoft
		$domainVerified = $claims['xms_edov'] ?? null;
		if (self::_isTrue($domainVerified) || $domainVerified === 1 || $domainVerified === '1')
			return (true);
		// personal Microsoft account
		return (mb_strtolower(self::_getString($claims, 'tid') ?? '') === static::CONSUMER_TENANT);
	}
}

