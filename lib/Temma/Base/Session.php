<?php

/**
 * Session
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2010-2026, Amaury Bouchard
 */

namespace Temma\Base;

use \Temma\Base\Log as TµLog;

/**
 * Session management object.
 *
 * This object should be called as soon as possible during the process of a web
 * application. It creates a session ID which is stored on the client side in
 * a cookie. If a session ID was already existing in cookie, the session is
 * fetched from this ID. An identifier received in cookie which matches no stored
 * session is not used: a new one is created.
 *
 * The session ID is not renewed at each request. It must be renewed when the user
 * authenticates, to protect against session fixation:
 * <code>
 * $session->regenerateId();
 * $session['currentUserId'] = $userId;
 * </code>
 *
 * Example of a script which creates a session and store a session variable:
 * <code>
 * // creation of the session object
 * $session = \Temma\Base\Session::factory($cache);
 *
 * // store a data in session (two equivalent syntaxes)
 * $session->set('foo', 'bar');
 * $session['foo'] = 'bar';
 * </code>
 *
 * Example of a script which fetch the data back, and then delete all
 * session data:
 * <code>
 * $session = \Temma\Base\Session::factory($cache);
 *
 * // get the session data (two equivalent syntaxes)
 * $foo = $session->get('foo');
 * $foo = $session['foo'];
 *
 * // delete one session data (two equivalent syntaxes)
 * $session->set('foo', null);
 * unset($session['foo']);
 *
 * // delete all session data
 * $session->clean();
 * </code>
 */
class Session implements \ArrayAccess {
	/** Constant: Short session duration (1 day). */
	const SHORT_DURATION = 86400;
	/** Constant: Medium session duration (1 month). */
	const MEDIUM_DURATION = 2592000;
	/** Constant: Long session duration (1 year). */
	const LONG_DURATION = 31536000;
	/** Constant: Lifetime of a session whose identifier has been replaced by regenerateId() (5 minutes). */
	const REPLACED_DURATION = 300;
	/** Cache management object. */
	private ?\Temma\Base\Datasource $_cache = null;
	/** Name of the session cookie. */
	private ?string $_cookieName = null;
	/** Session duration. */
	private ?int $_duration = null;
	/**
	 * Cookie domain name.
	 * null   = domain is not set: sessions stored in a data source use the level 1 domain name of the current host;
	 *          native PHP sessions use PHP's configuration ('session.cookie_domain', empty by default, so the
	 *          cookie is restricted to the current host)
	 * false  = domain should not be defined, so the browser restricts the cookie to the current host
	 * string = use the defined value as the cookie domain
	 */
	private null|false|string $_domain = null;
	/** Tell if the cookie must be sent only on HTTPS connections (even if the current connection is not secured). */
	private bool $_secure = false;
	/** Associative array of session data. */
	private ?array $_data = null;
	/** Session identifier. */
	private ?string $_sessionId = null;
	/** Tell if the cookie was sent. */
	private bool $_cookieSent = false;

	/* ********** CONSTRUCTION ********** */
	/**
	 * Factory.
	 * @param	\Temma\Base\Datasource	$cache		(optional) Cache management object.
	 * @param	string			$cookieName	(optional) Name of the session cookie. "TEMMA_SESSION" by default.
	 *							Also used by native PHP sessions, unless the name is not valid for PHP
	 *							(numeric, or containing one of "=,;.[" or a whitespace): PHP's default
	 *							name is used in this case.
	 * @param	int			$duration	(optional) Session duration. One year by default.
	 *							Only used when sessions are stored in a data source. Native PHP sessions
	 *							use PHP's configuration.
	 * @param	null|false|string	$domain		(optional) Cookie domain name. null by default.
	 *							- null   = domain is not set: sessions stored in a data source use the level 1
	 *							           domain name of the current host (e.g. "example.com" for
	 *							           "www.example.com"); native PHP sessions use PHP's configuration
	 *							           ('session.cookie_domain', empty by default, so the cookie is
	 *							           restricted to the current host)
	 *							- false  = domain should not be defined, so the browser restricts the cookie
	 *							           to the current host (an empty string has the same meaning)
	 *							- string = use the defined value as the cookie domain
	 * @param	bool			$secure		(optional) True to send the cookie only on HTTPS connections. False by default
	 *							(the cookie is secured anyway if the current connection uses HTTPS).
	 * @return	\Temma\Base\Session	The created instance.
	 */
	static public function factory(?\Temma\Base\Datasource $cache=null, string $cookieName='TEMMA_SESSION',
	                               int $duration=31536000, null|false|string $domain=null,
	                               bool $secure=false) : \Temma\Base\Session {
		return (new \Temma\Base\Session($cache, $cookieName, $duration, $domain, $secure));
	}
	/**
	 * Constructor.
	 * @param	\Temma\Base\Datasource	$cache		(optional) Cache management object.
	 * @param	?string			$cookieName	(optional) Name of the session cookie. "TEMMA_SESSION" by default.
	 *							Also used by native PHP sessions, unless the name is not valid for PHP
	 *							(numeric, or containing one of "=,;.[" or a whitespace): PHP's default
	 *							name is used in this case.
	 * @param	?int			$duration	(optional) Session duration. One year by default.
	 *							Only used when sessions are stored in a data source. Native PHP sessions
	 *							use PHP's configuration.
	 * @param	null|false|string	$domain		(optional) Cookie domain name. null by default.
	 *							- null   = domain is not set: sessions stored in a data source use the level 1
	 *							           domain name of the current host (e.g. "example.com" for
	 *							           "www.example.com"); native PHP sessions use PHP's configuration
	 *							           ('session.cookie_domain', empty by default, so the cookie is
	 *							           restricted to the current host)
	 *							- false  = domain should not be defined, so the browser restricts the cookie
	 *							           to the current host (an empty string has the same meaning)
	 *							- string = use the defined value as the cookie domain
	 * @param	bool			$secure		(optional) True to send the cookie only on HTTPS connections. False by default
	 *							(the cookie is secured anyway if the current connection uses HTTPS).
	 */
	private function __construct(?\Temma\Base\Datasource $cache=null, ?string $cookieName=null,
	                             ?int $duration=null, null|false|string $domain=null, bool $secure=false) {
		TµLog::log('Temma/Base', 'DEBUG', "Session object creation.");
		$this->_domain = is_string($domain) ? trim($domain) : $domain;
		if ($this->_domain === '')
			$this->_domain = false;
		$this->_secure = $secure;
		// fetch the cache
		if (isset($cache) && $cache->isEnabled())
			$this->_cache = clone $cache;
		// if the cache is not active, use the standard PHP session engine
		if (!isset($this->_cache) && session_status() == PHP_SESSION_NONE) {
			// name of the session cookie
			if ($cookieName) {
				if (is_numeric($cookieName) || strpbrk($cookieName, "=,;.[ \t\r\n\013\014") !== false)
					TµLog::log('Temma/Base', 'WARN', "Invalid session name '$cookieName'. PHP's default session name is used.");
				else
					session_name($cookieName);
			}
			// cookie parameters (the session duration is the one defined by PHP's configuration, because it is
			// also used by the garbage collector, which is shared with the other applications)
			// the cookie domain is set only if it was explicitly configured; if the domain was configured as
			// empty, the cookie is restricted to the current host; otherwise, PHP's configuration is used
			// (no level 1 domain computation, which could give a public suffix like "co.uk")
			$params = session_get_cookie_params();
			$domain = is_string($this->_domain) ? $this->_domain :
			          (($this->_domain === false) ? '' : $params['domain']);
			session_set_cookie_params([
				'lifetime' => $params['lifetime'],
				'path'     => $params['path'],
				'domain'   => $domain,
				'secure'   => $this->_isSecure(),
				'httponly' => true,
				'samesite' => 'Lax',
			]);
			session_start();
			return;
		}
		$this->_data = [];
		$this->_cookieName = $cookieName;
		// search for the session ID in the received cookies
		$oldSessionId = $_COOKIE[$cookieName] ?? null;
		$this->_sessionId = $oldSessionId;
		// creation of the new session ID, using a cryptographically secure pseudo-random generator
		$newSessionId = bin2hex(random_bytes(16));
		// fetch session data
		if (empty($oldSessionId)) {
			$this->_sessionId = $newSessionId;
		} else {
			// get data from cache
			$data = $this->_cache->get("sess:$oldSessionId");
			if (isset($data['_magic']) && $data['_magic'] == 'Ax')
				$this->_data = $data['data'] ?? null;
			else {
				// unknown session: the received identifier is not used (protection against session fixation)
				unset($_COOKIE[$cookieName]);
				$this->_sessionId = $newSessionId;
			}
			$newSessionId = $this->_sessionId;
			$mustSendCookie = true;
		}
		$this->_sessionId = $newSessionId;
		// compute expiration date
		if (!isset($this->_data))
			$duration = self::SHORT_DURATION;
		$this->_duration = $duration;
		// send cookie right now if needed
		if ($this->_data) {
			// data were fetched from cache
			$this->sendCookie();
		}
	}
	/** Send the cookie to store the session ID on the browser. */
	public function sendCookie() : void {
		if ($this->_cookieSent)
			return;
		$timestamp = time() + $this->_duration;
		// set cookie's domain
		$host = $this->_getCookieDomain();
		// store the session ID in cookie
		$oldSessionId = $_COOKIE[$this->_cookieName] ?? null;
		if ((empty($_COOKIE[$this->_cookieName]) || $this->_sessionId != $oldSessionId) && !headers_sent()) {
			TµLog::log('Temma/Base', 'DEBUG', "Send cookie '{$this->_cookieName}' - '{$this->_sessionId}' - '$timestamp' - '.$host'");
			$options = [
				'expires'	=> $timestamp,
				'path'		=> '/',
				'secure'	=> $this->_isSecure(),
				'httponly'	=> true,
				'samesite'	=> 'Lax'
			];
			if ($host !== false)
				$options['domain'] = $host;
			setcookie($this->_cookieName, $this->_sessionId, $options);
			$this->_cookieSent = true;
		}
	}

	/* ********** MANAGEMENT ********** */
	/**
	 * Replace the session identifier by a new one; the session data are kept.
	 * To be called when the user authenticates, BEFORE the authentication is written in the session: it protects
	 * against session fixation (someone who knew the previous identifier doesn't get the authenticated session).
	 * The previous session is not removed immediately. It is kept with the data it had before the call, so a
	 * request sent at the same time with the previous identifier still finds its session, and doesn't receive
	 * another identifier (its cookie could replace the right one). It is kept REPLACED_DURATION seconds when
	 * sessions are stored in a data source (as long as any other session if the data source has no data
	 * lifetime, like files), and until PHP's garbage collection for native PHP sessions. If a late request
	 * writes data in the previous session, it becomes an ordinary unauthenticated session, with the session lifetime.
	 * Nothing is done if the HTTP headers were already sent, because the new cookie couldn't be sent.
	 * @return	bool	True if the identifier has been replaced.
	 */
	public function regenerateId() : bool {
		if (headers_sent()) {
			TµLog::log('Temma/Base', 'WARN', "Unable to regenerate the session identifier: HTTP headers already sent.");
			return (false);
		}
		if (!isset($this->_cache)) {
			// standard PHP session: the previous session file is kept
			if (session_status() != PHP_SESSION_ACTIVE)
				return (false);
			TµLog::log('Temma/Base', 'DEBUG', "Regenerating session identifier.");
			return (session_regenerate_id(false));
		}
		TµLog::log('Temma/Base', 'DEBUG', "Regenerating session identifier.");
		$oldSessionId = $this->_sessionId;
		if (($_COOKIE[$this->_cookieName] ?? null) === $oldSessionId) {
			// the browser has the previous identifier: its session is kept for a short time
			$cacheData = [
				'_magic' => 'Ax',
				'data'   => $this->_data,
			];
			$this->_cache->set("sess:$oldSessionId", $cacheData, $this->_getStorageOptions(self::REPLACED_DURATION));
		} else {
			// the browser never received the previous identifier
			$this->_cache->set("sess:$oldSessionId", null);
		}
		// creation of the new session ID, using a cryptographically secure pseudo-random generator
		$this->_sessionId = bin2hex(random_bytes(16));
		// store the data under the new identifier, and send the new cookie
		$this->_cookieSent = false;
		$this->_storeData();
		return (true);
	}
	/** Delete all data in the current session. */
	public function clean() : void {
		TµLog::log('Temma/Base', 'DEBUG', "Cleaning session.");
		if (!isset($this->_cache)) {
			// standard PHP session
			$_SESSION = [];
			return;
		}
		// reset internal array
		unset($this->_data);
		$this->_data = [];
		// delete cache data
		$this->_cache->set('sess:' . $this->_sessionId, null);
	}
	/** Delete the current session. */
	public function remove() : void {
		TµLog::log('Temma/Base', 'DEBUG', "Removing current session.");
		if (!isset($this->_cache)) {
			// standard PHP session
			foreach ($_SESSION as $key => $val)
				unset($_SESSION[$key]);
			return;
		}
		// delete the session
		$this->_cache->set('sess:' . $this->_sessionId, null);
		// reset internal variables
		unset($this->_data);
		$this->_data = null;
	}
	/**
	 * Return the current session's identifier.
	 * @return	string	The session ID.
	 */
	public function getSessionId() : string {
		if (!isset($this->_cache))
			return (session_id());
		return ($this->_sessionId);
	}

	/* ********** DATA MANAGEMENT ********** */
	/**
	 * Store data in database and send cookie if needed.
	 */
	protected function _storeData() : void {
		if (!isset($this->_cache))
			return;
		// data sync
		$cacheData = [
			'_magic' => 'Ax',
			'data'   => $this->_data,
		];
		$this->_cache->set('sess:' . $this->_sessionId, $cacheData, $this->_getStorageOptions($this->_duration));
		// send the cookie to the browser
		$this->sendCookie();
	}
	/**
	 * Add a data in session.
	 * @param	string	$key	Data name.
	 * @param	mixed	$value	(optional) Data value. The data is removed if the value is null. Null by default.
	 * @link	http://php.net/manual/function.serialize.php
	 */
	public function set(string $key, mixed $value=null) : void {
		TµLog::log('Temma/Base', 'DEBUG', "Setting value for key '$key'.");
		if (!isset($this->_cache)) {
			if (is_null($value))
				unset($_SESSION[$key]);
			else
				$_SESSION[$key] = $value;
			return;
		}
		// update internal array
		if (is_null($value))
			unset($this->_data[$key]);
		else
			$this->_data[$key] = $value;
		// data sync
		$this->_storeData();
	}
	/**
	 * Add data in session, array-like syntax.
	 * @param	mixed	$key	Data name.
	 * @param	mixed	$value	Data value. The data is removed if the value is null.
	 */
	public function offsetSet(mixed $key, mixed $value) : void {
		$this->set($key, $value);
	}
	/**
	 * Remove data from session, array-like syntax.
	 * @param	mixed	$key	Data name.
	 */
	public function offsetUnset(mixed $key) : void {
		$this->set($key, null);
	}
	/**
	 * Store a data from an associative array in session.
	 * The array is created if it doesn't exist.
	 * @param	string	$key		Name of the session variable.
	 * @param	string	$arrayKey	Name of the associative array key.
	 * @param	mixed	$value		(optional) Data value. The data is removed if the value is null. Null by default.
	 */
	public function setArray(string $key, string $arrayKey, mixed $value=null) : void {
		TµLog::log('Temma/Base', 'DEBUG', "Setting value for array '$key\[$arrayKey\]'.");
		if (!isset($this->_cache)) {
			if (is_null($value)) {
				if (isset($_SESSION[$key][$arrayKey]))
					unset($_SESSION[$key][$arrayKey]);
			} else {
				if (!isset($_SESSION[$key]) || !is_array($_SESSION[$key]))
					$_SESSION[$key] = [];
				$_SESSION[$key][$arrayKey] = $value;
			}
			return;
		}
		// update the internal array
		if (is_null($value)) {
			if (isset($this->_data[$key][$arrayKey]))
				unset($this->_data[$key][$arrayKey]);
		} else {
			if (!isset($this->_data[$key]) || !is_array($this->_data[$key]))
				$this->_data[$key] = [];
			$this->_data[$key][$arrayKey] = $value;
		}
		// data sync
		$this->_storeData();
	}
	/**
	 * Fetch a session data, and remove it from the session.
	 * @param	string	$key		Data name.
	 * @param	mixed	$default	(optional) Default value, used if the data doesn't exist in session.
	 * @return	mixed	Value of the session data.
	 */
	public function extract(string $key, mixed $default=null) : mixed {
		TµLog::log('Temma/Base', 'DEBUG', "Extracting value for key '$key'.");
		$data = $this->get($key, $default);
		$this->set($key, null);
		return ($data);
	}
	/**
	 * Fetch all session data that starts with the given prefix, and remove them from the session.
	 * @param	string	$prefix	Prefix of the session data's name.
	 * @return	array	Associative array with the variables.
	 */
	public function extractPrefix(string $prefix) : array {
		$list = [];
		if (!isset($this->_cache))
			$from = &$_SESSION;
		else
			$from = &$this->_data;
		foreach ($from as $key => $val) {
			if (!str_starts_with($key, $prefix))
				continue;
			$list[$key] = $val;
			unset($from[$key]);
		}
		// data sync
		if ($list)
			$this->_storeData();
		return ($list);
	}
	/**
	 * Tell if a data exists, array-like syntax.
	 * @param	mixed	$key	Data name.
	 * @return	bool	True if the data exists, false otherwise.
	 */
	public function offsetExists(mixed $key) : bool {
		if (!isset($this->_cache))
			return (isset($_SESSION[$key]));
		return (isset($this->_data[$key]));
	}
	/**
	 * Fetch a session data.
	 * @param	string	$key		Data name.
	 * @param	mixed	$default	(optional) Default value, used if the data doesn't exist in session.
	 * @return	mixed	Value of the session data.
	 * @link	http://php.net/manual/function.unserialize.php
	 */
	public function get(string $key, mixed $default=null) : mixed {
		TµLog::log('Temma/Base', 'DEBUG', "Returning value for key '$key'.");
		if (!isset($this->_cache)) {
			if (!isset($_SESSION[$key]) && isset($default))
				return ($default);
			if (isset($_SESSION[$key]))
				return ($_SESSION[$key]);
			return (null);
		}
		if (!isset($this->_data[$key]) && isset($default))
			return ($default);
		if (isset($this->_data[$key]))
			return ($this->_data[$key]);
		return (null);
	}
	/**
	 * Fetch all session data that starts with the given prefix.
	 * @param	string	$prefix	Prefix of the session data's name.
	 * @return	array	Associative array with the variables.
	 */
	public function getPrefix(string $prefix) : array {
		$list = [];
		if (!isset($this->_cache))
			$from = &$_SESSION;
		else
			$from = &$this->_data;
		foreach ($from as $key => $val) {
			if (!str_starts_with($key, $prefix))
				continue;
			$list[$key] = $val;
		}
		return ($list);
	}
	/**
	 * Fetch a session data, array-like syntax.
	 * @param	mixed	$key	Data name.
	 * @return	mixed	Value of the session data.
	 */
	public function offsetGet(mixed $key) : mixed {
		return ($this->get($key));
	}
	/**
	 * Return all session variables.
	 * @return	array	Session data.
	 */
	public function getAll() : ?array {
		if (!isset($this->_data))
			return (null);
		return ($this->_data); 
	}

	/* ********** PRIVATE METHODS ********** */
	/**
	 * Return the options given to the data source when a session is written: the lifetime of the session (used by
	 * the data sources which manage a data lifetime), and the permissions of the written file (used by the File
	 * data source: session files are restricted to their owner).
	 * @param	?int	$duration	Lifetime of the session, in seconds.
	 * @return	array	The options.
	 */
	private function _getStorageOptions(?int $duration) : array {
		return ([
			'expiration'  => $duration ?? 0,
			'permissions' => 0600,
		]);
	}
	/**
	 * Compute the domain of the session cookie, for sessions stored in a data source.
	 * If no domain was given, the level 1 domain name of the current host is used (the last two labels of
	 * the host name, e.g. "example.com" for "www.example.com"). Be careful with multi-level public
	 * suffixes ("co.uk", "com.br"...): browsers reject such a domain, so it must be configured explicitly.
	 * @return	false|string	The cookie domain, or false if the cookie must be restricted to the current host.
	 */
	private function _getCookieDomain() : false|string {
		if ($this->_domain === false)
			return (false);
		if ($this->_domain)
			return ($this->_domain);
		// no defined domain: use the level 1 domain name of the current host (without port number)
		$host = preg_replace('/:\d*$/', '', ($_SERVER['HTTP_HOST'] ?? ''));
		// IP addresses and hosts without dot (like "localhost") can't be extended: the cookie is restricted to the host
		if (!str_contains($host, '.') || (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false))
			return (false);
		if (preg_match('/([^.]+\.[^.]+)$/', $host, $matches))
			return ($matches[1]);
		return (false);
	}
	/**
	 * Tell if the session cookie must be sent only on HTTPS connections.
	 * @return	bool	True if the cookie is secured by configuration or if the current connection uses HTTPS.
	 */
	private function _isSecure() : bool {
		return ($this->_secure || (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] != 'off'));
	}
}

