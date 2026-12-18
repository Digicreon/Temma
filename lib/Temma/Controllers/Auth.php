<?php

/**
 * Auth
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2023-2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-ctrl_auth
 */

namespace Temma\Controllers;

use \Temma\Base\Log as TµLog;
use \Temma\Attributes\Auth as TµAuth;
use \Temma\Attributes\Methods\Get as TµGet;
use \Temma\Attributes\Methods\Post as TµPost;
use \Temma\Auth\Sso\Identity as TµSsoIdentity;
use \Temma\Exceptions\Application as TµApplicationException;
use \Temma\Utils\Email as TµEmail;

/**
 * Authentication controller.
 *
 * The code of this controller/preplugin needs two tables in the database.
 * First, a table named "User" with the following fields:
 * * id:       (int) Primary key of the table.
 * * email:    (string) Email address of the user.
 * * roles:    (set) Assigned roles of the user.
 * * services: (set) Services accessible by the user.
 * And another table named "AuthToken" with these fields:
 * * token:      (string) A 64 characters-long SHA-256 hash of the connection token.
 * * expiration: (datetime) Expiration date of the token.
 * * user_id:    (int) Foreign key to the user.
 *
 * Example of tables creation request:
 * ```sql
 * CREATE TABLE User (
 *     id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
 *     date_creation    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 *     date_last_login  DATETIME,
 *     date_last_access DATETIME,
 *     email            TINYTEXT CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
 *     name             TINYTEXT,
 *     roles            SET('writer', 'reviewer', 'validator'), -- define your own set values
 *     services         SET('articles', 'news', 'images'), -- define your own set values
 *     PRIMARY KEY (id),
 *     UNIQUE INDEX email (email(255))
 * ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
 *
 * CREATE TABLE AuthToken (
 *     token         CHAR(64) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
 *     expiration    DATETIME NOT NULL,
 *     user_id       INT UNSIGNED NOT NULL,
 *     PRIMARY KEY (token),
 *     INDEX expiration (expiration),
 *     FOREIGN KEY (user_id) REFERENCES User (id) ON DELETE CASCADE
 * ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
 * ```
 *
 * Alternatively, all the names of the databases/tables/fields can be defined in the
 * "x-security" extra-configuration (in the "temma.json" file), under the "auth" key:
 * ```json
 * {
 *     "x-security": {
 *         "auth": {
 *             "userData": {
 *                 "base":     "auth_app",
 *                 "table":    "tUser",
 *                 "id":       "user_id",
 *                 "email":    "user_mail",
 *                 "roles":    "user_roles",
 *                 "services": "user_services",
 *                 "org":      "org"
 *             },
 *             "tokenData": {
 *                 "base":       "auth_app",
 *                 "table":      "tToken",
 *                 "token":      "token_string",
 *                 "expiration": "expiration_date",
 *                 "user_id":    "identifier_user"
 *             }
 *         }
 *     }
 * }
 * ```
 * It is also possible to define DAOs to access the tables:
 * ```json
 * {
 *     "x-security": {
 *         "auth": {
 *             "userDao":  "\\MyApp\\UserDao",
 *             "tokenDao": "\\MyApp\\TokenDao"
 *         }
 *     }
 * }
 * ```
 *
 * It is also possible to configure the email sent to users with the connection token:
 * ```json
 * {
 *     "x-security": {
 *         "auth": {
 *             "emailSender":  "no-reply@mycompany.com",
 *             "emailSubject": "Your connection link",
 *             "emailText":    "Here is your connexion link: %s"
 *         }
 *     }
 * }
 * ```
 *
 * By default, when users are authenticated, they are redirected to the homepage of the
 * website ('/'). You can configure this redirection:
 * ```json
 * {
 *     "x-security": {
 *         "auth": {
 *             "redirection": "/account"
 *         }
 *     }
 * }
 * ```
 *
 * Users can also authenticate through external identity providers (Single Sign-On): Google,
 * Microsoft, LinkedIn, GitHub, or any OpenID Connect provider. The providers are defined under
 * the "sso" key (see the \Temma\Auth\Sso object for the details):
 * ```json
 * {
 *     "x-security": {
 *         "auth": {
 *             "sso": {
 *                 "google": {
 *                     "clientId":     "...",
 *                     "clientSecret": "..."
 *                 }
 *             }
 *         }
 *     }
 * }
 * ```
 * The redirect URI to register at each provider is "https://<host>/auth/callback/<provider name>".
 * The base URL ("https://<host>") is taken from the current request, unless it is defined in the
 * "baseUrl" key (useful behind a reverse proxy):
 * ```json
 * {
 *     "x-security": {
 *         "auth": {
 *             "baseUrl": "https://www.mycompany.com"
 *         }
 *     }
 * }
 * ```
 * The SSO needs a third table, named "AuthIdentity", which links the identities given by the
 * providers to the users:
 * * id:       (int) Primary key of the table.
 * * provider: (string) Name of the provider.
 * * subject:  (string) Identifier of the user at the provider.
 * * user_id:  (int) Foreign key to the user.
 * * email:    (string) Last email address given by the provider (informative only).
 * ```sql
 * CREATE TABLE AuthIdentity (
 *     id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
 *     date_creation DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 *     provider      VARCHAR(50) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
 *     subject       VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 *     user_id       INT UNSIGNED NOT NULL,
 *     email         TINYTEXT CHARACTER SET ascii COLLATE ascii_general_ci,
 *     PRIMARY KEY (id),
 *     UNIQUE INDEX identity (provider, subject),
 *     INDEX user_id (user_id),
 *     FOREIGN KEY (user_id) REFERENCES User (id) ON DELETE CASCADE
 * ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
 * ```
 * As for the other tables, its names can be defined in an "identityData" key ("base", "table",
 * "id", "provider", "subject", "user_id" and "email" sub-keys), or a DAO can be given in an
 * "identityDao" key.
 * The identities of a user must be removed with the user (it's the purpose of the foreign key):
 * an identity left behind would give access to another user created later with the same
 * identifier. With SQLite, the foreign keys are enforced on the connections opened by Temma's SQL
 * data source, not on the ones opened by other tools unless "PRAGMA foreign_keys = ON" is executed.
 *
 * The first time an identity is used, it is linked to the user who has the same email address
 * (created if needed, when the registration is enabled), only if the provider certifies that the
 * address is verified. Afterwards the user is found from the identity, whatever its email address;
 * the email address of the user is never updated from the provider.
 *
 * Email addresses are stored and compared in lower case (magic link and SSO).
 */
class Auth extends \Temma\Web\Plugin {
	/** Constant: default maximum number of authentication attempts per hour. */
	private const MAX_AUTH_ATTEMPTS_PER_HOUR = 5;
	/** User DAO. */
	private ?\Temma\Dao\Dao $_userDao = null;
	/** Token DAO. */
	private ?\Temma\Dao\Dao $_tokenDao = null;
	/** Identity DAO (used by the SSO). */
	private ?\Temma\Dao\Dao $_identityDao = null;
	/** Name of the "token" field in the "AuthToken" table. */
	private string $_tokenFieldName = 'token';
	/** Name of the "expiration" field in the "AuthToken" table. */
	private string $_expirationFieldName = 'expiration';
	/** Name of the "user_id" field in the "AuthToken" table. */
	private string $_userIdFieldName = 'user_id';
	/** Redirection URL, used for most of operations. */
	private string $_redirectUrl = '/auth/login';

	/** Preplugin: check if the user is authenticated. */
	public function preplugin() {
		// fetch user ID from session (or from template variable)
		$currentUserId = $this['currentUserId'] ?? $this->_session['currentUserId'];
		if (!$currentUserId)
			return;
		// create DAO objects
		$this->_createDao();
		// fetch user data
		$user = $this->_userDao->get($currentUserId);
		if (!$user) {
			unset($this->_session['currentUserId']);
			return;
		}
		// update user last access
		$this->_userDao->update($user['id'], ['date_last_access' => date('c')]);
		// extract and index roles
		$roles = str_getcsv($user['roles'] ?? '');
		$roles = (($roles[0] ?? null) === null) ? [] : $roles;
		$user['roles'] = array_fill_keys($roles, true);
		// extract and index services
		$services = str_getcsv($user['services'] ?? '');
		$services = (($services[0] ?? null) === null) ? [] : $services;
		$user['services'] = array_fill_keys($services, true);
		// create template variables
		$this['currentUser'] = $user;
		$this['currentUserId'] = $currentUserId;
	}
	/** Initialization. */
	public function __wakeup() {
		if ($this['lang'])
			$this->_redirectUrl = '/' . $this['lang'] . $this->_redirectUrl;
	}
	/** Redirection of the root action. */
	public function __invoke() {
		return $this->_redirect($this->_redirectUrl);
	}
	/** Logout of the currently connected user. */
	#[TµAuth(redirect: '/auth/login')]
	public function logout() {
		// remove the user ID from session
		unset($this->_session['currentUserId']);
		// set the status
		if ($this['currentUser'])
			$this->_session['__authStatus'] = 'logout';
		// redirection
		return $this->_redirect($this->_redirectUrl);
	}
	/**
	 * Login page.
	 * @param	?string	$token	(optional) Token given by the connection mail.
	 */
	#[TµAuth(authenticated: false, redirect: '/')]
	public function login(?string $token=null) {
		$conf = $this->_config->xtra('security', 'auth');
		$this['registration'] = $conf['registration'] ?? false;
		// SSO providers
		$this['ssoProviders'] = $this->_loader['\Temma\Auth\Sso']->getProviders();
		// management of the token
		if ($token)
			$this['token'] = $token;
		// template
		$this->_template('auth/login.tpl');
	}
	/** Process the authentication form and send the magic link by email. */
	#[TµPost]
	#[TµAuth(authenticated: false, redirect: '/')]
	public function authentication() {
		$this->_redirect($this->_redirectUrl);
		// get the configuration
		$conf = $this->_config->xtra('security', 'auth');
		// check email address
		$email = trim($_POST['email'] ?? null);
		if (!$email || filter_var($email, FILTER_VALIDATE_EMAIL) === false ||
		    !checkdnsrr(explode('@', $email)[1], 'MX')) {
			TµLog::log('Temma/App', 'DEBUG', "Invalid email address '$email'.");
			$this->_session['__authStatus'] = 'email';
			return (self::EXEC_HALT);
		}
		// check rate limit
		$attempts = $this->_session['authAttempts'] ?? [];
		$attempts['hour'] ??= '';
		$attempts['nb'] ??= 0;
		if ($attempts['hour'] != date('YmdH')) {
			$attempts['hour'] = date('YmdH');
		} else {
			if ($attempts['nb'] > self::MAX_AUTH_ATTEMPTS_PER_HOUR) {
				TµLog::log('Temma/App', 'DEBUG', "Reached maximum authentication attempts per hour for '$email'.");
				$this->_session['__authStatus'] = 'attempts';
				return (self::EXEC_HALT);
			}
			$attempts['nb']++;
		}
		$this->_session['authAttempts'] = $attempts;
		// check hash (anti-robot system)
		if (!($conf['robotCheckDisabled'] ?? false)) {
			$hash = $_POST['hash'] ?? '';
			if (!$hash || !preg_match('/^([^#]*)#([^#]*)#([^#]*)$/', $hash, $matches)) {
				// empty hash or without '#' character
				$this->_session['__authStatus'] = 'robot';
				return (self::EXEC_HALT);
			}
			$timeDiff = intval($matches[1]);
			$loginTime = intval($matches[2]);
			$hash = $matches[3];
			$computedHash = md5($timeDiff . ':' . $loginTime . ':' . $email . ':' . $_SERVER['HTTP_USER_AGENT']);
			if ($timeDiff < 2000 || $timeDiff > 3600000 || // [1]
			    abs(time() - ($loginTime / 1000)) > 300 || // [2]
			    $hash != $computedHash                     // [3]
			) {
				// [1] time difference between page loading and form submission
				//     is less than 2 second or greater than 1 hour
				// [2] time difference between form submission and now
				//     is greater than 5 minutes
				// [3] received hash is different from the one calculated
				$this->_session['__authStatus'] = 'robot';
				return (self::EXEC_HALT);
			}
		}
		// create DAO objects
		$this->_createDao();
		// search the user (email addresses are stored and compared in lower case; the anti-robot
		// hash above is computed from the address as it was typed)
		$email = mb_strtolower($email);
		$criteria = $this->_userDao->criteria()->equal('email', $email);
		$user = $this->_userDao->get($criteria);
		if (!isset($user['id'])) {
			// user not registered
			TµLog::log('Temma/App', 'DEBUG', "Unknown email address '$email'.");
			// check if the user must be registered
			if (!($conf['registration'] ?? false)) {
				// no automatic registration
				$this->_session['__authStatus'] = 'tokenSent';
				return (self::EXEC_HALT);
			}
			// register the user
			TµLog::log('Temma/App', 'DEBUG', "Register user '$email'.");
			$this->_userDao->create([
				'email'         => $email,
				'date_creation' => date('c'),
			]);
			$user = $this->_userDao->get($criteria);
			if (!isset($user['id'])) {
				// unable to register the user
				TµLog::log('Temma/App', 'DEBUG', "Unable to register user '$email'.");
				$this->_session['__authStatus'] = 'tokenSent';
				return (self::EXEC_HALT);
			}
		}
		// create the connection token
		$token = bin2hex(random_bytes(8));
		$token = \Temma\Utils\BaseConvert::convertToSpecialBase($token, 16, 31);
		$token = substr($token, 0, 12);
		// store the token in database
		TµLog::log('Temma/Web', 'DEBUG', "Token : '$token'");
		$this->_tokenDao->create([
			$this->_tokenFieldName      => hash('sha256', $token),
			$this->_expirationFieldName => date('Y-m-d H:i:s', strtotime('+1 hour')),
			$this->_userIdFieldName     => $user['id'],
		]);
		// send the token by email
		$this->_sendTokenEmail($email, $token);
		// store the token as a template variable (for testing purpose)
		$this['token'] = $token;
		// redirect
		$this->_session['__authStatus'] = 'tokenSent';
		return (self::EXEC_HALT);
	}
	/**
	 * Token check.
	 * @param	string	$token	Authentication token.
	 */
	#[TµAuth(authenticated: false, redirect: '/')]
	public function check(string $token) {
		$this->_createDao();
		// remove expired tokens
		$this->_tokenDao->remove(
			$this->_tokenDao->criteria()->lessThan($this->_expirationFieldName, date('Y-m-d H:i:s'))
		);
		// get user ID from the token
		$token = hash('sha256', $token);
		$criteria = $this->_tokenDao->criteria()->equal($this->_tokenFieldName, $token);
		$tokenData = $this->_tokenDao->get($criteria);
		// remove the token from database
		$this->_tokenDao->remove($criteria);
		// get the user
		$currentUser = null;
		if (($tokenData['user_id'] ?? null))
			$currentUser = $this->_userDao->get($tokenData['user_id']);
		// check the user (hence the token)
		if (!$currentUser) {
			$this->_session['__authStatus'] = 'badToken';
			return $this->_redirect($this->_redirectUrl);
		}
		return ($this->_login($currentUser));
	}
	/**
	 * SSO: redirection to the authentication page of an identity provider.
	 * @param	string	$provider	Name of the provider.
	 */
	#[TµGet]
	#[TµAuth(authenticated: false, redirect: '/')]
	public function sso(string $provider) {
		$sso = $this->_loader['\Temma\Auth\Sso'];
		if (!$sso->hasProvider($provider))
			return ($this->_httpError(404));
		try {
			$url = $sso->getAuthorizationUrl($provider, $this->_getSsoRedirectUri($provider));
		} catch (TµApplicationException $e) {
			// the provider can't be reached
			TµLog::log('Temma/Web', 'WARN', $e->getMessage());
			$this->_session['__authStatus'] = 'ssoError';
			return ($this->_redirect($this->_redirectUrl));
		}
		return ($this->_redirect($url));
	}
	/**
	 * SSO: return from the authentication page of an identity provider.
	 * @param	string	$provider	Name of the provider.
	 */
	#[TµGet]
	#[TµAuth(authenticated: false, redirect: '/')]
	public function callback(string $provider) {
		$sso = $this->_loader['\Temma\Auth\Sso'];
		if (!$sso->hasProvider($provider))
			return ($this->_httpError(404));
		// get the identity of the user
		try {
			$identity = $sso->authenticate($provider, $_GET);
		} catch (TµApplicationException $e) {
			$cancelled = (($_GET['error'] ?? null) === 'access_denied');
			TµLog::log('Temma/Web', ($cancelled ? 'NOTE' : 'WARN'), $e->getMessage());
			$this->_session['__authStatus'] = $cancelled ? 'ssoCancelled' : 'ssoError';
			return ($this->_redirect($this->_redirectUrl));
		}
		// get the user linked to the identity
		$this->_createDao();
		$created = false;
		$currentUser = $this->_resolveSsoUser($identity, $created);
		if (!$currentUser)
			return ($this->_redirect($this->_redirectUrl));
		$this->_onSsoLogin($currentUser, $identity, $created);
		return ($this->_login($currentUser));
	}

	/* ********** PROTECTED METHODS ********** */
	/**
	 * Method called when a user is authenticated through an SSO provider, before the session is updated.
	 * It does nothing; it may be overridden to use the data given by the provider (name, avatar...),
	 * in a derived controller used for the "auth" route (the pre-plugin stays \Temma\Controllers\Auth).
	 * @param	array				$user		Data of the user.
	 * @param	\Temma\Auth\Sso\Identity	$identity	Identity given by the provider.
	 * @param	bool				$created	True if the user has just been created.
	 */
	protected function _onSsoLogin(array $user, TµSsoIdentity $identity, bool $created) : void {
	}

	/* ********** PRIVATE METHODS ********** */
	/**
	 * Send the connection email.
	 * @param	string	$email	Recipient email address.
	 * @param	string	$token	Connection token.
	 */
	protected function _sendTokenEmail(string $email, string $token) : void {
		$conf = $this->_config->xtra('security', 'auth');
		$sender = $conf['emailSender'] ?? ('contact@' . $_SERVER['SERVER_NAME']);
		$subject = $conf['emailSubject'] ?? 'Your connection link';
		$protocol = ($_SERVER['SERVER_PORT'] == '443') ? 'https' : 'http';
		$authUrl = "$protocol://" . $_SERVER['SERVER_NAME'] . "/auth/check/$token";
		$message = ($conf['emailText'] ?? null) ?: "Hi,

Here is your connection link:
%s

It is valid for 1 hour and can only be used once.

Best regards";
		$message = sprintf($message, $authUrl);
		$this->_loader['\Temma\Utils\Email']->textMail($sender, $email, $subject, $message);
	}
	/**
	 * Ends the authentication of a user: the session identifier is renewed, the user is stored
	 * in session, and redirected to the URL they requested (or to the configured one).
	 * @param	array	$currentUser	Data of the user.
	 * @return	int	self::EXEC_HALT
	 */
	private function _login(array $currentUser) : int {
		// update user last login
		$this->_userDao->update($currentUser['id'], ['date_last_login' => date('c')]);
		// renew the session identifier before the user is stored in session (protection against session fixation)
		$this->_session?->regenerateId();
		// store the user identifier in session
		$currentUserId = $currentUser['id'] ?? null;
		$this->_session['currentUserId'] = $currentUserId;
		// reset the rate limit
		unset($this->_session['authAttempts']);
		// redirection
		$url = $this->_session['authRequestedUrl'];
		unset($this->_session['authRequestedUrl']);
		if (!$url) {
			$conf = $this->_config->xtra('security', 'auth');
			$url = ($conf['redirection'] ?? null) ?: '/';
		}
		return ($this->_redirect($url));
	}
	/**
	 * Returns the redirect URI of an SSO provider (the URL of the "callback" action).
	 * @param	string	$provider	Name of the provider.
	 * @return	string	The URL.
	 */
	private function _getSsoRedirectUri(string $provider) : string {
		$conf = $this->_config->xtra('security', 'auth');
		$baseUrl = $conf['baseUrl'] ?? null;
		if (!$baseUrl) {
			$protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] != 'off') ? 'https' : 'http';
			$baseUrl = "$protocol://" . ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
		}
		return (rtrim($baseUrl, '/') . "/auth/callback/$provider");
	}
	/**
	 * Returns the user linked to an identity given by an SSO provider.
	 * A known identity gives its user. An unknown identity is linked to the user who has the same
	 * email address (created if the registration is enabled), if this address is verified.
	 * @param	\Temma\Auth\Sso\Identity	$identity	The identity.
	 * @param	bool				$created	Set to true if the user has been created.
	 * @return	?array	Data of the user. Null if the identity is refused (the authentication status is then set).
	 */
	private function _resolveSsoUser(TµSsoIdentity $identity, bool &$created) : ?array {
		// known identity
		$criteria = $this->_identityDao->criteria()
		            ->equal('provider', $identity->provider)
		            ->equal('subject', $identity->subject);
		$knownIdentity = $this->_identityDao->get($criteria);
		if (isset($knownIdentity['id'])) {
			$user = $this->_userDao->get($knownIdentity['user_id']);
			if (isset($user['id'])) {
				// keep the last email address given by the provider (informative only)
				if ($identity->email !== null && $identity->email !== ($knownIdentity['email'] ?? null))
					$this->_identityDao->update($knownIdentity['id'], ['email' => $identity->email]);
				return ($user);
			}
			// the user doesn't exist anymore
			TµLog::log('Temma/Web', 'NOTE', "SSO provider '{$identity->provider}': removal of an identity without user.");
			$this->_identityDao->remove($knownIdentity['id']);
		}
		// unknown identity: a verified email address is needed
		if ($identity->email === null || !$identity->emailVerified) {
			TµLog::log('Temma/Web', 'NOTE', "SSO provider '{$identity->provider}': no verified email address.");
			$this->_session['__authStatus'] = 'ssoEmail';
			return (null);
		}
		// search the user
		$criteria = $this->_userDao->criteria()->equal('email', $identity->email);
		$user = $this->_userDao->get($criteria);
		if (!isset($user['id'])) {
			// check if the user must be registered
			$conf = $this->_config->xtra('security', 'auth');
			if (!($conf['registration'] ?? false)) {
				TµLog::log('Temma/Web', 'NOTE', "SSO provider '{$identity->provider}': unknown user, and no automatic registration.");
				$this->_session['__authStatus'] = 'ssoNoAccount';
				return (null);
			}
			// register the user
			TµLog::log('Temma/App', 'DEBUG', "Register user '{$identity->email}'.");
			$userData = [
				'email'         => $identity->email,
				'date_creation' => date('c'),
			];
			// the name is truncated to the size of the field (255 bytes)
			if ($identity->name !== null)
				$userData['name'] = mb_strcut($identity->name, 0, 255);
			$this->_userDao->create($userData);
			$user = $this->_userDao->get($criteria);
			if (!isset($user['id'])) {
				TµLog::log('Temma/Web', 'WARN', "Unable to register user '{$identity->email}'.");
				$this->_session['__authStatus'] = 'ssoError';
				return (null);
			}
			$created = true;
		}
		// link the identity to the user
		$this->_identityDao->create([
			'provider' => $identity->provider,
			'subject'  => $identity->subject,
			'user_id'  => $user['id'],
			'email'    => $identity->email,
		]);
		return ($user);
	}
	/** Creates the DAO objects. */
	private function _createDao() : void {
		if ($this->_userDao && $this->_tokenDao)
			return;
		$conf = $this->_config->xtra('security', 'auth');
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
		// Token DAO
		if (($conf['tokenDao'] ?? null)) {
			$this->_tokenDao = $this->_loadDao($conf['tokenDao']);
		} else {
			$params = [
				'cache' => false,
				'table' => 'AuthToken',
			];
			if (isset($conf['tokenData'])) {
				if (isset($conf['tokenData']['base']))
					$params['base'] = $conf['tokenData']['base'];
				if (isset($conf['tokenData']['table']))
					$params['table'] = $conf['tokenData']['table'];
				$params['fields'] = [];
				if (isset($conf['tokenData']['token'])) {
					$params['id'] = $conf['tokenData']['token'];
					$params['fields'][$conf['tokenData']['token']] = 'token';
					$this->_tokenFieldName = $conf['tokenData']['token'];
				} else {
					$params['id'] = 'token';
					$params['fields'][] = 'token';
				}
				if (isset($conf['tokenData']['expiration'])) {
					$params['fields'][$conf['tokenData']['expiration']] = 'expiration';
					$this->_expirationFieldName = $conf['tokenData']['expiration'];
				} else
					$params['fields'][] = 'expiration';
				if (isset($conf['tokenData']['user_id'])) {
					$params['fields'][$conf['tokenData']['user_id']] = 'user_id';
					$this->_userIdFieldName = $conf['tokenData']['user_id'];
				} else
					$params['fields'][] = 'user_id';
			}
			$this->_tokenDao = $this->_loadDao($params);
		}
		// Identity DAO (only used by the SSO)
		if (!($conf['sso'] ?? null))
			return;
		if (($conf['identityDao'] ?? null)) {
			$this->_identityDao = $this->_loadDao($conf['identityDao']);
			return;
		}
		$params = [
			'cache' => false,
			'table' => 'AuthIdentity',
		];
		if (isset($conf['identityData'])) {
			if (isset($conf['identityData']['base']))
				$params['base'] = $conf['identityData']['base'];
			if (isset($conf['identityData']['table']))
				$params['table'] = $conf['identityData']['table'];
			$params['id'] = $conf['identityData']['id'] ?? 'id';
			$params['fields'] = [];
			foreach (['id', 'provider', 'subject', 'user_id', 'email'] as $key) {
				$fieldName = $conf['identityData'][$key] ?? $key;
				if ($fieldName == $key)
					$params['fields'][] = $key;
				else
					$params['fields'][$fieldName] = $key;
			}
		}
		$this->_identityDao = $this->_loadDao($params);
	}
}

