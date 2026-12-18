<?php

/**
 * BaseProvider
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-ctrl_auth
 */

namespace Temma\Auth\Sso;

use \Temma\Exceptions\Application as TµApplicationException;
use \Temma\Exceptions\Framework as TµFrameworkException;

/**
 * Base object of the SSO providers, which implements the OAuth 2.0 authorization code flow:
 * generation of the authorization URL, exchange of the authorization code, HTTP requests.
 *
 * A derived class must give the endpoints of the provider (_getAuthorizationEndpoint() and
 * _getTokenEndpoint()) and build the identity of the user from the response of the token
 * endpoint (_buildIdentity()). It may also redefine the constants and the other protected methods.
 */
abstract class BaseProvider implements Provider {
	/** Default display name of the provider. If empty, the provider name is used, with an upper-case first letter. */
	const string LABEL = '';
	/** Default scopes. */
	const array SCOPES = [];
	/** Tell if PKCE is used. */
	const bool PKCE = true;
	/** Default maximum duration of the requests sent to the provider, in seconds. */
	const int DEFAULT_TIMEOUT = 10;
	/** Maximum duration of the connection to the provider, in seconds. */
	const int CONNECT_TIMEOUT = 5;
	/** Maximum size of the responses of the provider, in bytes. */
	const int MAX_RESPONSE_SIZE = 1048576;
	/** Name of the provider, as defined in the configuration. */
	protected string $_name;
	/** Configuration of the provider. */
	protected array $_conf;
	/** Dependency injection container. */
	protected \Temma\Base\Loader $_loader;
	/** Client identifier. */
	protected string $_clientId;
	/** Client secret. */
	protected string $_clientSecret;
	/** Requested scopes. */
	protected array $_scopes;
	/** Maximum duration of the requests sent to the provider, in seconds. */
	protected int $_timeout;

	/**
	 * Constructor.
	 * @param	string			$name	Name of the provider, as defined in the configuration.
	 * @param	array			$conf	Configuration of the provider.
	 * @param	\Temma\Base\Loader	$loader	Dependency injection container.
	 * @throws	\Temma\Exceptions\Framework	If the configuration is not valid.
	 */
	public function __construct(string $name, array $conf, \Temma\Base\Loader $loader) {
		$this->_name = $name;
		$this->_conf = $conf;
		$this->_loader = $loader;
		// client credentials
		foreach (['clientId', 'clientSecret'] as $key) {
			if (!is_string($conf[$key] ?? null) || $conf[$key] === '')
				throw new TµFrameworkException("SSO provider '$name': missing '$key' configuration.", TµFrameworkException::CONFIG);
		}
		$this->_clientId = $conf['clientId'];
		$this->_clientSecret = $conf['clientSecret'];
		// scopes
		$scopes = $conf['scopes'] ?? static::SCOPES;
		if (!is_array($scopes) || array_filter($scopes, fn(mixed $scope) => (!is_string($scope) || $scope === '')))
			throw new TµFrameworkException("SSO provider '$name': 'scopes' must be a list of strings.", TµFrameworkException::CONFIG);
		$this->_scopes = array_values($scopes);
		// timeout
		$timeout = $conf['timeout'] ?? static::DEFAULT_TIMEOUT;
		if (!is_int($timeout) || $timeout < 1)
			throw new TµFrameworkException("SSO provider '$name': 'timeout' must be a positive integer.", TµFrameworkException::CONFIG);
		$this->_timeout = $timeout;
		// label
		if (isset($conf['label']) && (!is_string($conf['label']) || $conf['label'] === ''))
			throw new TµFrameworkException("SSO provider '$name': 'label' must be a non-empty string.", TµFrameworkException::CONFIG);
		// specific configuration
		$this->_checkConfiguration();
	}
	/**
	 * Returns the display name of the provider.
	 * @return	string	The display name.
	 */
	public function getLabel() : string {
		return ($this->_conf['label'] ?? (static::LABEL ?: ucfirst($this->_name)));
	}
	/**
	 * Returns the URL of the provider's authorization page, where the user must be redirected.
	 * @param	string	$redirectUri	URL where the provider sends the user back.
	 * @param	string	$state		Random value, sent back by the provider.
	 * @param	string	$nonce		Random value, written by the provider in the ID token.
	 * @param	string	$codeChallenge	PKCE code challenge (S256 method).
	 * @return	string	The URL.
	 * @throws	\Temma\Exceptions\Application	If the URL can't be generated (provider not reachable).
	 */
	public function getAuthorizationUrl(string $redirectUri, string $state, string $nonce, string $codeChallenge) : string {
		$endpoint = $this->_getAuthorizationEndpoint();
		if (!$this->_isSecureUrl($endpoint))
			throw new TµApplicationException("SSO provider '{$this->_name}': insecure authorization endpoint.", TµApplicationException::DEPENDENCY);
		$params = [
			'response_type' => 'code',
			'client_id'     => $this->_clientId,
			'redirect_uri'  => $redirectUri,
			'scope'         => implode(' ', $this->_scopes),
			'state'         => $state,
		];
		if (static::PKCE) {
			$params['code_challenge'] = $codeChallenge;
			$params['code_challenge_method'] = 'S256';
		}
		$params = array_merge($params, $this->_getAuthorizationParams($nonce));
		return ($endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986));
	}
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
	public function getIdentity(string $code, string $redirectUri, string $nonce, string $codeVerifier) : Identity {
		// request to the token endpoint
		$params = [
			'grant_type'   => 'authorization_code',
			'code'         => $code,
			'redirect_uri' => $redirectUri,
		];
		if (static::PKCE)
			$params['code_verifier'] = $codeVerifier;
		$headers = [];
		if ($this->_getClientAuthMethod() == 'basic') {
			$headers['Authorization'] = 'Basic ' . base64_encode(urlencode($this->_clientId) . ':' . urlencode($this->_clientSecret));
		} else {
			$params['client_id'] = $this->_clientId;
			$params['client_secret'] = $this->_clientSecret;
		}
		$response = $this->_request($this->_getTokenEndpoint(), $params, $headers);
		$tokens = $response['data'];
		// error returned by the provider
		if (isset($tokens['error'])) {
			$error = self::_cleanText($tokens['error']);
			$description = self::_cleanText($tokens['error_description'] ?? '');
			throw new TµApplicationException("SSO provider '{$this->_name}': authorization code refused ($error" . ($description ? ": $description" : '') . ').',
			                                 TµApplicationException::AUTHENTICATION);
		}
		// unusable response
		if ($response['code'] != 200 || !$tokens || array_is_list($tokens))
			throw new TµApplicationException("SSO provider '{$this->_name}': invalid response from the token endpoint (HTTP status {$response['code']}).", TµApplicationException::DEPENDENCY);
		return ($this->_buildIdentity($tokens, $nonce));
	}

	/* ********** PROTECTED METHODS ********** */
	/**
	 * Returns the URL of the authorization endpoint.
	 * @return	string	The URL.
	 * @throws	\Temma\Exceptions\Application	If the URL is not known (provider not reachable).
	 */
	abstract protected function _getAuthorizationEndpoint() : string;
	/**
	 * Returns the URL of the token endpoint.
	 * @return	string	The URL.
	 * @throws	\Temma\Exceptions\Application	If the URL is not known (provider not reachable).
	 */
	abstract protected function _getTokenEndpoint() : string;
	/**
	 * Builds the identity of the user from the response of the token endpoint.
	 * @param	array	$tokens	Response of the token endpoint (decoded JSON object).
	 * @param	string	$nonce	Nonce of the authentication flow.
	 * @return	\Temma\Auth\Sso\Identity	The identity of the user.
	 * @throws	\Temma\Exceptions\Application	If the identity can't be fetched (DEPENDENCY code) or is not valid (AUTHENTICATION code).
	 */
	abstract protected function _buildIdentity(array $tokens, string $nonce) : Identity;
	/**
	 * Checks the configuration keys which are specific to the provider.
	 * Called by the constructor; does nothing by default.
	 * @throws	\Temma\Exceptions\Framework	If the configuration is not valid.
	 */
	protected function _checkConfiguration() : void {
	}
	/**
	 * Returns the parameters added to the authorization URL, besides the standard OAuth 2.0 ones.
	 * @param	string	$nonce	Nonce of the authentication flow.
	 * @return	array	Associative array of parameters (none by default).
	 */
	protected function _getAuthorizationParams(string $nonce) : array {
		return ([]);
	}
	/**
	 * Tells how the client authenticates itself on the token endpoint.
	 * @return	string	'post' (credentials in the request body, by default) or 'basic' (HTTP Basic authentication).
	 */
	protected function _getClientAuthMethod() : string {
		return ('post');
	}
	/**
	 * Tells if a URL can be used to talk to the provider: HTTPS is mandatory, except for the
	 * loopback hosts ("localhost" and "127.0.0.1"), used by tests and local identity providers.
	 * @param	string	$url	The URL.
	 * @return	bool	True if the URL can be used.
	 */
	protected function _isSecureUrl(string $url) : bool {
		$parts = parse_url($url);
		$scheme = mb_strtolower($parts['scheme'] ?? '');
		$host = mb_strtolower($parts['host'] ?? '');
		if (!$host)
			return (false);
		return ($scheme == 'https' || ($scheme == 'http' && in_array($host, ['localhost', '127.0.0.1'])));
	}
	/**
	 * Sends an HTTP request to the provider.
	 * @param	string	$url		URL of the request.
	 * @param	?array	$post		(optional) Associative array of parameters, sent in a form-urlencoded POST request.
	 *					Null (by default) to send a GET request.
	 * @param	array	$headers	(optional) Associative array of HTTP headers, added to the default ones.
	 * @return	array	Associative array with the 'code' (HTTP status code) and 'data' (decoded response if it is
	 *			a JSON object or array, null otherwise) keys.
	 * @throws	\Temma\Exceptions\Application	If the URL is not secure or if the request fails (DEPENDENCY code).
	 */
	protected function _request(string $url, ?array $post=null, array $headers=[]) : array {
		// the query string is not written in the error messages
		$shortUrl = self::_cleanText(preg_replace('/\?.*$/s', '', $url));
		if (!$this->_isSecureUrl($url))
			throw new TµApplicationException("SSO provider '{$this->_name}': insecure URL '$shortUrl'.", TµApplicationException::DEPENDENCY);
		// headers
		$headers = array_merge([
			'Accept'     => 'application/json',
			'User-Agent' => 'Temma/' . \Temma\Web\Framework::TEMMA_VERSION,
		], $headers);
		$headerLines = [];
		foreach ($headers as $name => $value) {
			// a value received from the provider (access token) must not add headers
			if (preg_match('/[\x00-\x1F\x7F]/', $value))
				throw new TµApplicationException("SSO provider '{$this->_name}': invalid value for the '$name' header.", TµApplicationException::DEPENDENCY);
			$headerLines[] = "$name: $value";
		}
		// request (the size of the response is limited)
		$body = '';
		$maxSize = static::MAX_RESPONSE_SIZE;
		$options = [
			CURLOPT_URL            => $url,
			CURLOPT_WRITEFUNCTION  => function(\CurlHandle $curl, string $chunk) use (&$body, $maxSize) : int {
				$body .= $chunk;
				return ((mb_strlen($body, 'ascii') > $maxSize) ? -1 : mb_strlen($chunk, 'ascii'));
			},
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			CURLOPT_CONNECTTIMEOUT => static::CONNECT_TIMEOUT,
			CURLOPT_TIMEOUT        => $this->_timeout,
			CURLOPT_HTTPHEADER     => $headerLines,
		];
		if ($post !== null) {
			$options[CURLOPT_POST] = true;
			$options[CURLOPT_POSTFIELDS] = http_build_query($post, '', '&');
		}
		$curl = curl_init();
		curl_setopt_array($curl, $options);
		if (curl_exec($curl) === false)
			throw new TµApplicationException("SSO provider '{$this->_name}': request to '$shortUrl' failed (" . curl_error($curl) . ').', TµApplicationException::DEPENDENCY);
		// response
		$data = json_decode($body, true);
		return ([
			'code' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
			'data' => (is_array($data) ? $data : null),
		]);
	}
	/**
	 * Returns a value of an associative array if it is a non-empty string.
	 * @param	array	$data	The associative array (ID token claims, API response...).
	 * @param	string	$key	The key.
	 * @return	?string	The value, or null if it is not a non-empty string.
	 */
	static protected function _getString(array $data, string $key) : ?string {
		$value = $data[$key] ?? null;
		return ((is_string($value) && $value !== '') ? $value : null);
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

