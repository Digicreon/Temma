---
name: temma-auth
description: Set up user authentication, access control and sessions in a Temma PHP framework project. Use when adding login/logout, passwordless magic-link authentication, SSO (Google, Microsoft, LinkedIn, GitHub, OpenID Connect), user roles and services, the Auth attribute to protect controllers or actions, or when working with sessions and flash variables.
license: MIT
---

# Authentication and sessions in Temma

Temma ships a complete **passwordless** authentication system: the user enters their
email address, receives a single-use magic link (valid one hour), and clicking it logs
them in. Users can also sign in with an external identity provider (SSO). Components:

- `\Temma\Controllers\Auth`: controller + pre-plugin managing the login form, email
  sending, SSO and the user session;
- `\Temma\Auth\Sso`: SSO providers (Google, Microsoft, LinkedIn, GitHub, OpenID Connect);
- `#[TµAuth]` (`\Temma\Attributes\Auth`): restricts access to controllers/actions.

## Database

Two tables in the `db` data source (`roles` and `services` SETs to customize):

```sql
CREATE TABLE User (
	id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
	date_creation    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	date_last_login  DATETIME,
	date_last_access DATETIME,
	email            TINYTEXT CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
	name             TINYTEXT,
	roles            SET('admin', 'writer', 'reviewer'), -- customize
	services         SET('articles', 'news', 'images'),  -- customize
	PRIMARY KEY (id),
	UNIQUE INDEX email (email(255))
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;

CREATE TABLE AuthToken (
	token      CHAR(64) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
	expiration DATETIME NOT NULL,
	user_id    INT UNSIGNED NOT NULL,
	PRIMARY KEY (token),
	INDEX expiration (expiration),
	FOREIGN KEY (user_id) REFERENCES User (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
```

Email addresses are stored and compared in lower case (login form, SSO, `User` command):
lower-case the address too when the application writes in `User.email` itself.

**Roles** describe what users are (admin, writer...); **services** describe which modules
they can access. Table/field names are remappable under `x-security` → `auth` (`userData`
and `tokenData` arrays).

## Configuration

The Auth controller is declared twice in `etc/temma.php`: as a **pre-plugin** (checks the
session on every request) and as a **route** (exposes `/auth/login` and `/auth/logout`):

```php
'plugins' => [
	'_pre' => ['\Temma\Controllers\Auth'],
],
'routes' => [
	'auth' => '\Temma\Controllers\Auth',
],
```

The login form template is `templates/auth/login.tpl` (a minimal one is provided; create
your own). It POSTs an `email` field to `/auth/authentication`, with a `hash` field computed
in JavaScript (anti-robot check: copy it from the provided template, or disable it with
`robotCheckDisabled`). The result is given by the `__authStatus` flash variable: `tokenSent`
(link sent; also shown for an unknown address), `email` (invalid address), `attempts` (too
many attempts), `robot`, `badToken` (invalid or expired link), `logout`.

Options under `x-security` → `auth`: `emailSender`, `emailSubject`, `emailText` (with
`%s` replaced by the login URL; write `%%` for a literal `%`; empty = default message),
`registration` (`true` to auto-register unknown emails), `redirection` (URL after login;
default home page), `robotCheckDisabled` (`true` to skip the anti-robot check). Logout: link
to `/auth/logout`.
Emails are sent through the `temma-email` machinery (configure a transport if the local
MTA can't send).

## Single Sign-On (SSO)

Users can also sign in through external identity providers (OAuth 2.0 / OpenID Connect):
Google, Microsoft, LinkedIn, GitHub, or any OpenID Connect provider (Keycloak, Okta,
Auth0...). Providers are declared under `x-security` → `auth` → `sso`. Each key is a
provider name (lower-case letters, digits, dashes), which is also its type unless a `type`
key is given (`google`, `microsoft`, `linkedin`, `github`, `oidc`, or a class name starting
with a backslash, implementing `\Temma\Auth\Sso\Provider`):

```php
'x-security' => [
	'auth' => [
		'sso' => [
			'google'    => ['clientId' => '...', 'clientSecret' => '...'],
			'microsoft' => ['clientId' => '...', 'clientSecret' => '...', 'tenant' => 'contoso.com'],
			'github'    => ['clientId' => '...', 'clientSecret' => '...'],
			'staff'     => [
				'type'         => 'oidc',
				'label'        => 'Staff account',
				'issuer'       => 'https://sso.example.com/realms/main',
				'clientId'     => '...',
				'clientSecret' => '...',
			],
		],
	],
],
```

- Redirect URI to register at each provider: `https://<host>/auth/callback/<provider name>`
  (never with a language prefix). Behind a TLS-terminating proxy, set `baseUrl`
  (`https://www.example.com`) under `auth`.
- Login page: the `ssoProviders` template variable (name => label) lists the providers;
  link each one to `/auth/sso/<name>`.
- Common keys: `label`, `scopes` (replaces the default list), `timeout` (seconds, 10 by default).
- Specific keys: `hostedDomain` (Google: only the accounts of this Workspace domain, or of
  this list of domains), `tenant` (Microsoft: tenant ID or domain, `organizations`,
  `consumers`, `common` by default), `issuer` (OIDC, mandatory), `authorizationEndpoint` +
  `tokenEndpoint` + `userinfoEndpoint` (OIDC, to skip the discovery document), `trustEmail`
  (OIDC: `true` if the provider's addresses are trusted without `email_verified` claim).

A third table links the identities to the users (remappable with `identityData`, or
`identityDao`):

```sql
CREATE TABLE AuthIdentity (
	id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
	date_creation DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	provider      VARCHAR(50) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
	subject       VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
	user_id       INT UNSIGNED NOT NULL,
	email         TINYTEXT CHARACTER SET ascii COLLATE ascii_general_ci,
	PRIMARY KEY (id),
	UNIQUE INDEX identity (provider, subject),
	INDEX user_id (user_id),
	FOREIGN KEY (user_id) REFERENCES User (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
```

Account matching: a known identity (provider + subject) logs its user in, whatever its
email address. An unknown identity is linked to the user who has the same email address
(created when `registration` is `true`), **only if the provider certifies the address**:
Google for `@gmail.com` and Workspace accounts; Microsoft for a single tenant, personal
accounts, or with the `xms_edov` optional claim; GitHub for a verified primary address;
others with `email_verified`. `User.email` is never updated from the provider;
`AuthIdentity.email` keeps the last address given by the provider (informative).
Identities must be removed with their user (the foreign key does it; with SQLite, on the
connections opened by Temma's SQL data source, elsewhere only after `PRAGMA foreign_keys = ON`):
an identity left behind would log in a later user who gets the same identifier.

Failures redirect to the login page with the `__authStatus` flash variable: `ssoCancelled`
(refused by the user), `ssoEmail` (no certified address for a first connection),
`ssoNoAccount` (unknown user, registration disabled), `ssoError` (anything else).

To use the provider's data (name, avatar, raw claims), override
`_onSsoLogin(array $user, \Temma\Auth\Sso\Identity $identity, bool $created)` in a controller
extending `\Temma\Controllers\Auth`, used for the `auth` route (the pre-plugin stays
`\Temma\Controllers\Auth`). The flow is also usable without this controller:
`$this->_loader['\Temma\Auth\Sso']` offers `getAuthorizationUrl($name, $redirectUri)` and
`authenticate($name, $_GET)`, which returns the identity.

## Protecting controllers and actions

`#[TµAuth]` relies on the `currentUser` template variable set by the pre-plugin:

```php
use \Temma\Attributes\Auth as TµAuth;

#[TµAuth]                                  // the whole controller requires authentication
class Account extends \Temma\Web\Controller { ... }

class Blog extends \Temma\Web\Controller {
	public function list() { }         // public

	#[TµAuth('writer')]                // role required
	public function create() { }

	#[TµAuth(['admin', 'writer'])]     // any of these roles
	public function edit() { }

	#[TµAuth(service: 'images')]       // service access required
	public function uploadImage() { }

	#[TµAuth(authenticated: false)]    // only for NON-authenticated users
	public function register() { }
}
```

A role or service prefixed with a dash is forbidden: the user is refused if they have it.

```php
#[TµAuth('-rookie')]                   // authenticated users who are not rookies
#[TµAuth(service: '-video')]           // authenticated users without access to the videos
#[TµAuth(['-rookie', 'manager'])]      // managers who are not rookies
```

- The other names of a list are expected: the user must have at least one of them. A list
  with only forbidden names accepts every user who has none of them.
- **Order matters**: a list is read in its order, and the reading stops at the first
  expected name the user has. Put the forbidden names first: `['manager', '-rookie']`
  accepts a manager who is also a rookie (`-rookie` is never checked for them).
- Several attributes on the same action must all be satisfied: `#[TµAuth('writer')]` plus
  `#[TµAuth('reviewer')]` requires both roles.
- In `currentUser`, `roles` and `services` are associative arrays (`['admin' => true]`); a
  name associated with a false value (`false`, `null`, `0`, `''`) is not owned by the user.

By default, a refused access yields an HTTP error: 401 when the user is not authenticated
(or is authenticated while `authenticated: false` is required), 403 when an authenticated
user doesn't have the required role or service (or has a forbidden one). To redirect to
the login form instead: globally with `'x-security' => ['authRedirect' => '/auth/login']`,
or per attribute with `#[TµAuth(redirect: '/auth/login', storeUrl: true)]` (`storeUrl`
saves the requested URL to return to it after login). Without session
(`enableSessions: false`), the URL and the `__authError` flash variable are not stored
(NOTE log); the redirection still happens.

To know if an action is accessible without executing it (to list the accessible actions,
to show or hide a link), instantiate its attributes and call `isAuthorized()`, which does
the same checks without exception, redirection, session write nor log:

```php
$method = new \ReflectionMethod('\MyApp\Controllers\Article', 'edit');
$accessible = true;
foreach ($method->getAttributes(\Temma\Attributes\Auth::class) as $attribute) {
	$auth = $attribute->newInstance();
	$auth->init($this->_loader);
	if (!$auth->isAuthorized())
		$accessible = false;
}
```

The attributes set on the controller class (`ReflectionClass::getAttributes()`) must be
checked the same way.

## Using the authenticated user

The pre-plugin sets two template variables, readable everywhere:

```php
$userId = $this['currentUserId'];              // null when not authenticated
$user = $this['currentUser'];                  // ['id', 'email', 'name', 'roles', 'services', ...]
$isAdmin = $user['roles']['admin'] ?? false;
```

```smarty
{if $currentUserId}
    <p>Hello, {$currentUser.name}!</p>
    {if $currentUser.roles.admin}<a href="/admin">Administration</a>{/if}
    <a href="/auth/logout">Logout</a>
{else}
    <a href="/auth/login">Login</a>
{/if}
```

The same `User` table, `currentUser` variable and `#[TµAuth]` attribute are shared with
the API plugin's key-based authentication (see the `temma-api` skill), and the
`bin/comma "\Temma\Cli\User"` command manages users from the command line.

## Sessions

Sessions work out of the box (cookie-based, storage configurable). Configuration
(`application` section): `sessionSource` (data source; PHP native sessions if unset),
`sessionName` (cookie name, `TemmaSession` by default, also for native sessions),
`cookieDomain` (unset: host-only for native sessions, last two host labels for data-source
sessions; empty/false: host-only; string: that domain and its sub-domains), `sessionSecure`
(force the `Secure` flag, useful behind a TLS-terminating proxy), `sessionDuration`
(data-source sessions only; ignored for native sessions, which use php.ini). In controllers and
plugins, `$this->_session` (elsewhere: `$this->_loader->session`) with array-like access:

```php
$this->_session['basket'] = $items;            // write (null deletes)
$items = $this->_session['basket'] ?? [];      // read
unset($this->_session['basket']);              // delete
```

Also: `get($key, $default)`, `getAll()`, `getPrefix($prefix)`.

**Session identifier**: it is not renewed at each request. The `Auth` controller renews it when
a user logs in (magic link and SSO), to protect against session fixation. A custom
authentication must do the same, **before** writing the user in session:

```php
$this->_session->regenerateId();               // false if the HTTP headers were already sent
$this->_session['currentUserId'] = $userId;
```

The previous session is not authenticated and expires by itself (after 5 minutes in a data
source with data lifetime); a request sent in parallel with the previous identifier keeps it.
With a session data source, an identifier received in cookie which matches no stored session
is replaced by a new one (native PHP sessions: `session.use_strict_mode = 1` in `php.ini`).

**Flash variables** (name
prefixed with `__`) live one request: set `$this->_session['__status'] = 'saved';` before
a redirection, and on the next request it is extracted (removed from the session) and made
available as the `__status` template variable (`$this['__status']` in controllers,
`{$__status}` in templates; double-underscore variables are the only underscore-prefixed
ones passed to templates).

## Further reading

- https://www.temma.net/en/documentation/auth
- https://www.temma.net/en/documentation/helper-ctrl_auth
- https://www.temma.net/en/documentation/helper-attr_auth
- https://www.temma.net/en/documentation/sessions
