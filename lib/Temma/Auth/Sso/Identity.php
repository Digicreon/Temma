<?php

/**
 * Identity
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-ctrl_auth
 */

namespace Temma\Auth\Sso;

use \Temma\Exceptions\Application as TµApplicationException;

/**
 * Identity of a user, as returned by an SSO provider.
 *
 * The given values are normalized: the email address is converted to lower case, an invalid one
 * is replaced by null (and is then not verified), as well as an empty name or an avatar which is
 * not an HTTP(S) URL.
 */
class Identity {
	/** Name of the provider, as defined in the configuration (not its type). */
	public readonly string $provider;
	/** Stable identifier of the user at the provider (printable ASCII characters, 255 at most). */
	public readonly string $subject;
	/** Email address of the user (in lower case), null if the provider gave none or an invalid one. */
	public readonly ?string $email;
	/** True if the provider certifies that the user owns the email address. */
	public readonly bool $emailVerified;
	/** Display name of the user, if known. */
	public readonly ?string $name;
	/** URL of the user's picture, if known. */
	public readonly ?string $avatar;
	/** Raw data returned by the provider (ID token claims or API response). */
	public readonly array $claims;

	/**
	 * Constructor.
	 * @param	string	$provider	Name of the provider.
	 * @param	string	$subject	Identifier of the user at the provider.
	 * @param	?string	$email		(optional) Email address.
	 * @param	bool	$emailVerified	(optional) True if the provider certifies that the user owns the email address.
	 * @param	?string	$name		(optional) Display name.
	 * @param	?string	$avatar		(optional) URL of the user's picture.
	 * @param	array	$claims		(optional) Raw data returned by the provider.
	 * @throws	\Temma\Exceptions\Application	If the identifier of the user is not valid.
	 */
	public function __construct(string $provider, string $subject, ?string $email=null, bool $emailVerified=false,
	                            ?string $name=null, ?string $avatar=null, array $claims=[]) {
		// identifier: printable ASCII characters, without leading or trailing space
		if (!preg_match('/^[\x21-\x7E]([\x20-\x7E]{0,253}[\x21-\x7E])?$/D', $subject))
			throw new TµApplicationException("SSO provider '$provider': invalid user identifier.", TµApplicationException::AUTHENTICATION);
		// email address (in lower case)
		$email = mb_strtolower(trim($email ?? ''));
		if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email, 'ascii') > 255)
			$email = null;
		// name
		$name = trim($name ?? '');
		if ($name === '' || !mb_check_encoding($name, 'UTF-8'))
			$name = null;
		// avatar
		if (!preg_match('/^https?:\/\//i', ($avatar ?? '')) || filter_var($avatar, FILTER_VALIDATE_URL) === false)
			$avatar = null;
		$this->provider = $provider;
		$this->subject = $subject;
		$this->email = $email;
		$this->emailVerified = ($emailVerified && $email !== null);
		$this->name = $name;
		$this->avatar = $avatar;
		$this->claims = $claims;
	}
}

