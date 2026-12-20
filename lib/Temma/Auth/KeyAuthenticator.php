<?php

/**
 * KeyAuthenticator
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2023-2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/plugin-api
 */

namespace Temma\Auth;

/**
 * Object used to authenticate users with a pair of public/private API keys.
 *
 * It is used by the \Temma\Plugins\Api plugin, but it doesn't depend on it: an application can use it in
 * its own plugins and controllers.
 *
 * The keys can be sent:
 * - using HTTP Basic authentication (public key as login, private key as password);
 * - as a bearer token ("Authorization: Bearer <token>" HTTP header), the token being the base64url encoding
 *   of the public key, a colon and the private key (see the keysToToken() method).
 *
 * The keys are searched in the "ApiKey" table, and the user in the "User" table. These tables and the
 * configuration of their names ("x-security" extra-configuration, under the "auth" key: "userData",
 * "apiKeyData", "userDao" and "apiKeyDao") are described in the \Temma\Plugins\Api plugin.
 *
 * Usage, in a plugin or a controller:
 * ```php
 * $user = $this->_loader['\Temma\Auth\KeyAuthenticator']->authenticate();
 * if ($user) {
 *     $this['currentUser'] = $user;
 *     $this['currentUserId'] = $user['id'];
 * }
 * ```
 * The Auth attribute can then be used to restrict the access to the actions, depending on the roles and
 * services of the user.
 *
 * @see	\Temma\Plugins\Api
 * @see	\Temma\Attributes\Auth
 */
class KeyAuthenticator {
	/** Dependency injection container. */
	protected \Temma\Base\Loader $_loader;
	/** User DAO. */
	protected ?\Temma\Dao\Dao $_userDao = null;
	/** ApiKey DAO. */
	protected ?\Temma\Dao\Dao $_apiKeyDao = null;

	/**
	 * Constructor.
	 * @param	\Temma\Base\Loader	$loader	Dependency injection container.
	 */
	public function __construct(\Temma\Base\Loader $loader) {
		$this->_loader = $loader;
	}
	/**
	 * Fetch the user from the API keys given with the current request (HTTP Basic authentication or bearer token).
	 * The date of the last access of the user is updated.
	 * The database is used only if keys are given: a request without keys is anonymous, whatever the configuration.
	 * @return	?array	Data of the user, with the "roles" and "services" keys converted to associative arrays
	 *			(names of the roles and services as keys, true as value). Null if no valid keys were given.
	 */
	public function authenticate() : ?array {
		// get the keys from HTTP Basic Authentication
		$publicKey = $_SERVER['PHP_AUTH_USER'] ?? null;
		$privateKey = $_SERVER['PHP_AUTH_PW'] ?? null;
		// otherwise, get the keys from the bearer token
		if (!$publicKey || !$privateKey)
			[$publicKey, $privateKey] = $this->_getKeysFromBearerToken();
		if (!$publicKey || !$privateKey)
			return (null);
		// create DAO objects (only when keys are given: a request without keys doesn't need the database)
		$this->_createDao();
		// get key data from database
		$apiKeyData = $this->_apiKeyDao->get($publicKey);
		// check private key
		if (!password_verify($privateKey, ($apiKeyData['private_key'] ?? '')))
			return (null);
		// check user ID
		if (!($apiKeyData['user_id'] ?? null))
			return (null);
		// fetch user data
		$user = $this->_userDao->get($apiKeyData['user_id']);
		if (!$user)
			return (null);
		// update user last access
		$this->_userDao->update($user['id'], ['date_last_access' => date('c')]);
		// extract and index roles
		$roles = str_getcsv($user['roles']);
		$roles = (($roles[0] ?? null) === null) ? [] : $roles;
		$user['roles'] = array_fill_keys($roles, true);
		// extract and index services
		$services = str_getcsv($user['services']);
		$services = (($services[0] ?? null) === null) ? [] : $services;
		$user['services'] = array_fill_keys($services, true);
		return ($user);
	}
	/**
	 * Static method used to generate a public/private couple of keys.
	 * @return	array	Associative array with 'public' and 'private' keys, and a 'token' key
	 *			containing the bearer token associated to the pair of keys.
	 */
	static public function generateKeys() : array {
		// public key
		$public = '';
		while (mb_strlen($public, 'ascii') < 32) {
			$key = bin2hex(random_bytes(64));
			$key = hash('sha256', $key);
			$key = \Temma\Utils\BaseConvert::convertToSpecialBase($key, 16, 71);
			$public .= $key;
		}
		$public = mb_substr($public, 0, 32);
		// private key
		$private = '';
		while (mb_strlen($private, 'ascii') < 64) {
			$key = bin2hex(random_bytes(64));
			$key = hash('sha256', $key);
			$key = \Temma\Utils\BaseConvert::convertToSpecialBase($key, 16, 71);
			$private .= $key;
		}
		$private = mb_substr($private, 0, 64);
		return ([
			'public'  => $public,
			'private' => $private,
			'token'   => self::keysToToken($public, $private),
		]);
	}
	/**
	 * Static method used to compute the bearer token associated to a pair of public/private keys.
	 * The token is the base64url encoding (without padding) of the public key, a colon and the private key.
	 * @param	string	$publicKey	The public key.
	 * @param	string	$privateKey	The private key.
	 * @return	string	The bearer token.
	 */
	static public function keysToToken(string $publicKey, string $privateKey) : string {
		return (rtrim(strtr(base64_encode("$publicKey:$privateKey"), '+/', '-_'), '='));
	}

	/* ********** PROTECTED METHODS ********** */
	/**
	 * Extract the public and private keys from the bearer token given in the "Authorization" HTTP header.
	 * @return	array	List with the public key and the private key (both null if no valid bearer token was given).
	 */
	protected function _getKeysFromBearerToken() : array {
		$header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
		if (!preg_match('/^Bearer\s+([A-Za-z0-9_-]+)=*\s*$/i', $header, $matches))
			return ([null, null]);
		$decoded = base64_decode(strtr($matches[1], '-_', '+/'), true);
		if ($decoded === false || !str_contains($decoded, ':'))
			return ([null, null]);
		return (explode(':', $decoded, 2));
	}
	/** Load the User and ApiKey DAOs. */
	protected function _createDao() : void {
		if ($this->_userDao && $this->_apiKeyDao)
			return;
		$conf = $this->_loader->get('config', null, false)?->xtra('security', 'auth');
		// User DAO
		if (($conf['userDao'] ?? null)) {
			$this->_userDao = $this->_loadDao($conf['userDao']);
		} else {
			$params = [
				'cache' => false,
				'table' => 'User',
			];
			if (isset($conf['userData'])) {
				$fields = [];
				foreach ($conf['userData'] as $name => $datum) {
					if ($name == 'base')
						$params['base'] = $datum;
					else if ($name == 'table')
						$params['table'] = $datum;
					else if ($name == 'id') {
						$params['id'] = $datum;
						$fields[$datum] = 'id';
					} else if ($name == $datum)
						$fields[] = $name;
					else
						$fields[$datum] = $name;
				}
				if ($fields) {
					foreach (['id', 'date_creation', 'date_last_login', 'date_last_access', 'email', 'name', 'roles', 'services'] as $key) {
						if (!isset($conf['userData'][$key]))
							$fields[] = $key;
					}
					$params['fields'] = $fields;
				}
			}
			$this->_userDao = $this->_loadDao($params);
		}
		// API key DAO
		if (($conf['apiKeyDao'] ?? null)) {
			$this->_apiKeyDao = $this->_loadDao($conf['apiKeyDao']);
		} else {
			$params = [
				'cache' => false,
				'table' => 'ApiKey',
			];
			if (isset($conf['apiKeyData']['base']))
				$params['base'] = $conf['apiKeyData']['base'];
			if (isset($conf['apiKeyData']['table']))
				$params['table'] = $conf['apiKeyData']['table'];
			$params['fields'] = [];
			if (isset($conf['apiKeyData']['public_key'])) {
				$params['id'] = $conf['apiKeyData']['public_key'];
				$params['fields'][$conf['apiKeyData']['public_key']] = 'public_key';
			} else {
				$params['id'] = 'public_key';
				$params['fields'][] = 'public_key';
			}
			if (isset($conf['apiKeyData']['private_key']))
				$params['fields'][$conf['apiKeyData']['private_key']] = 'private_key';
			else
				$params['fields'][] = 'private_key';
			if (isset($conf['apiKeyData']['name']))
				$params['fields'][$conf['apiKeyData']['name']] = 'name';
			else
				$params['fields'][] = 'name';
			if (isset($conf['apiKeyData']['user_id']))
				$params['fields'][$conf['apiKeyData']['user_id']] = 'user_id';
			else
				$params['fields'][] = 'user_id';
			$this->_apiKeyDao = $this->_loadDao($params);
		}
	}
	/**
	 * Load a DAO, through the current controller or plugin (a new controller is used if there is none).
	 * @param	string|array	$param	Name of the DAO object, or an associative array with parameters.
	 * @return	\Temma\Dao\Dao	The loaded DAO.
	 */
	protected function _loadDao(string|array $param) : \Temma\Dao\Dao {
		$controller = $this->_loader->get('controller', null, false);
		if (!($controller instanceof \Temma\Web\Controller))
			$controller = new \Temma\Web\Controller($this->_loader);
		return ($controller->_loadDao($param));
	}
}

