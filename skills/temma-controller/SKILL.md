---
name: temma-controller
description: Create and modify controllers in a Temma PHP framework project. Use when adding pages, actions, routes or URL handlers, when working with template variables, redirections, HTTP errors, request parameters, sessions or execution flow (EXEC_FORWARD, EXEC_HALT) in a Temma application.
license: MIT
---

# Temma controllers

Temma maps URLs to controllers and actions: `/article/show/123` executes `Article::show(123)`
and renders the template `templates/article/show.tpl`. This skill explains how to write
controllers the Temma way.

## Creating a controller

A controller must:
1. extend `\Temma\Web\Controller`;
2. be named in StudlyCase (`ArticleViewer`), in a file with the exact same name (`ArticleViewer.php`);
3. live in the `controllers/` directory of the project (or, when namespaced, in a matching
   tree under `controllers/` or `lib/`);
4. define its actions as public methods whose names start with a lowercase letter.

Controller and action names containing a backslash are refused on the URL (404, NOTE
log): a namespaced controller can't be called directly by its object name; make it
reachable with the `defaultNamespace` configuration directive, routes, the Router plugin
(`x-router`), or a plugin which sets the controller with `setController()`. The check
applies to the first two chunks of the URL even when they are data (with a
`proxyController`, a Router parameter or a slug handled by `__call()`): such values
can't contain a backslash. Controller and action names of the URL containing a control
character (`%0A`, `%1B`...) are refused the same way (404, NOTE log with the URL encoded
in JSON), so that they can't forge lines in the log files; an action name with a control
character is also refused when it comes from a plugin which shifts the URL (Language),
even for a proxy action. All the chunks of the URL are url-decoded (a `+` is a space)
and not trimmed: a URL with spaces or `+` characters around a controller or action name
(`/%20article/show`, `/article+/show`) doesn't lead to the same controller or action,
and the data given on the URL (parameters, route variables, slugs) keep their spaces.
A URL with a dot segment (`.` or `..`, even encoded: `%2e%2e`, or between encoded slashes:
`..%2F`) gives a 404 error (NOTE log): the web server resolves the dot segments before
applying its rules, whereas Temma receives the raw URL (`/admin/purge/../../pub` is
`/pub` for the web server, and so is `/admin/purge/..%2F..%2Fpub` for a web server which
decodes encoded slashes, like nginx).

The command-line controllers of Temma (`\Temma\Cli` namespace) are never executed by a
web request, even when selected by a route or a plugin (404, NOTE log).

```php
<?php

/** Users controller. */
class User extends \Temma\Web\Controller {
	/** Root action, called for the "/user" URL. */
	public function __invoke() {
		$this['title'] = 'User list';
	}
	/**
	 * Called for URLs like "/user/show/123".
	 * @param	int	$id	User identifier.
	 */
	public function show(int $id) {
		$this['user'] = $this->_loader->UserDao->get($id);
	}
}
```

URL parameters are passed as method parameters, in order. Declare them with types and
default values as needed; validate them with a validation contract for anything non-trivial
(see the `temma-validation` skill).

Only public methods declared by the application, whose name starts with a lowercase letter,
are actions. Never callable from a URL (404, even when the controller has `__call()`):
methods starting with `_` (framework helpers like `_redirect()`, magic methods other
than `__invoke()`) or with an uppercase letter, protected/private methods, public
methods inherited from the framework's `Temma\Web\*` classes (`offsetGet()`,
`offsetSet()`...), and the `preplugin()`, `postplugin()` and `plugin()` methods of a
controller which is also a plugin (whatever the case of the name in the URL; NOTE log).

HTTP errors:
- 404: unknown controller or action (with no default controller/action to handle it), a
  URL with a dot segment, a class which is not a controller (e.g. `/arrayObject/count`)
  or an abstract controller, a method that is not an action, an action name whose case
  differs from the method name (`/page/oK` for `ok()`, `/admin/dELETE` for `delete()`,
  even when the controller has `__call()`; a `__proxy()` action receives the name as
  is), or URL parameters that don't match the action's signature (missing parameter,
  value not convertible to the declared type, e.g. `/article/show/abc` for
  `show(int $id)`); unknown actions, classes which are not controllers, wrong cases and
  parameters which don't match are logged at NOTE level;
- 500 (ERROR log): any other exception or error raised inside the action, `__wakeup()` or
  `__sleep()` (including a `TypeError` in the action's own code); the original exception
  is given by `getPrevious()` of the `\Temma\Exceptions\Http` exception (code 500);
- a `\Temma\Exceptions\Http` thrown there keeps its code:
  `throw new \Temma\Exceptions\Http('Gone.', 410);`; a `\Temma\Exceptions\Application`
  is converted to 401 (`AUTHENTICATION` code), 403 (`UNAUTHORIZED`), 449 (`RETRY`) or 400
  (other codes). The names of the controller and of the method are added at the beginning
  of their message (`Article::show: Unknown article.`), then they are thrown again (they
  are logged by the entry point of the framework).

Logs (`Temma/Web` class, see the `temma-log` skill): the URLs refused by the framework
(names with a backslash, a control character or a wrong case, URLs with dot segments,
classes which are not controllers or are abstract, methods which are not actions,
command-line controllers, camel case or non-canonical kebab case URL with the KebabCaseUrl
plugin, wrong API version with the Api plugin) and the refusals of the attributes
(`Auth`, `Method`, `Methods\*`, `Referer`, `Check\*`) are logged at NOTE level. An
exception reaching the entry point of the framework (`\Temma\Web\Bootloader`) is logged at
NOTE level for client errors (HTTP 4xx, including the `\Temma\Exceptions\Application`
converted to 400, 401, 403 or 449), and at ERROR level otherwise (with the stack trace of
the exceptions which are neither `Http` nor `Application`, `\Temma\Exceptions\Framework`
included). An HTTP error set with `_httpError()` (by a controller or a plugin, e.g.
KebabCaseUrl or Api) is also logged (`HTTP error 'CODE'`), at NOTE level for HTTP 4xx
codes and at ERROR level otherwise.

## Special methods

| Method | Role |
|---|---|
| `__invoke()` | root action, used when the URL names the controller without an action (`/user`) |
| `__call(string $name, array $params)` | default action, used when the requested action doesn't exist |
| `__proxy(string $name, array $params)` | proxy action; when defined, ALWAYS called instead of any action, with the raw action name from the URL (even `_redirect` or `offsetSet`): validate it before dispatching |
| `__wakeup()` | initialization, called before the action (open resources, set common template variables) |
| `__sleep()` | finalization, called after the action |

Template resolution for these: `__invoke()` uses `templates/<controller>/__invoke.tpl`;
`__call()` and `__proxy()` use the action name from the URL (e.g. `/user/list` handled by
`__call()` renders `templates/user/list.tpl`).

The configuration file (`etc/temma.php`) can also define a `rootController` (used for the
site home page), a `defaultController` (used when the requested controller doesn't exist)
and a `proxyController` (always used).

## Template variables

Template variables carry data from the controller (and plugins) to the template, using
array-like access on `$this`:

```php
$this['articles'] = $articleList;             // create/update
$title = $this['title'] ?? 'Default title';   // read with default
unset($this['articles']);                     // remove
```

Variables whose name starts with `_` are private (available to plugins/controller, never
sent to templates). Temma pre-defines `$URL` (requested URL), `$CONTROLLER` and `$ACTION`,
and imports everything under the `autoimport` key of the configuration.

## Controller methods

- `$this->_template('ctrl/action.tpl')`: override the template (default: `<controller>/<action>.tpl`).
- `$this->_templatePrefix('subdir')`: prefix the template path.
- `$this->_view('\Temma\Views\Json')`: override the view (default: Smarty; see the `temma-view` skill).
  `_view(null)` restores the default view; `_view(false)` disables the view (the action
  sends its output by itself).
- `$this->_contentType('text/markdown')`: override the content type sent by the view, with a
  MIME type or an alias (`'json'`, `'csv'`...); `null` restores the view's default.
- `$this->_redirect($url)` / `$this->_redirect301($url)`: HTTP redirection (302 / 301). With
  `referer: true` as second parameter, redirects to the HTTP referer, using `$url` as fallback.
  The third parameter sets another redirection code: `$this->_redirect($url, code: 303)`.
- `$this->_httpError(404)`: interrupt with an HTTP error code.
- `$this->_httpCode(201)`: set the HTTP response code without interrupting.
- `$this->_header('X-Robots-Tag: noindex')`: add an HTTP response header.
- `$this->_subProcess('OtherController', 'action')`: delegate the request to another controller.
  Third parameter: the parameters given to the action. Fourth parameter (`skipAttributes`): list
  of attribute classes which are not applied on the action (the attributes which extend them
  neither), e.g. `skipAttributes: ['\Temma\Attributes\Check\Payload']`.

`_redirect()`, `_redirect301()`, `_httpError()` and `_httpCode()` return an execution-flow
value; in an action, return their result: `return $this->_redirect('/login');`

Getters return what was defined so far (by the action, plugins or attributes): `_getView()`,
`_getTemplate()`, `_getTemplatePrefix()`, `_getContentType()`, `_getHeaders()`,
`_getRedirect()`, `_getHttpCode()` (200 by default; the redirection code after `_redirect()`),
`_getHttpError()`.

## Objects available in a controller

- `$this->_loader`: the dependency injection component; any object may be fetched through it
  (`$this->_loader->UserDao`, `$this->_loader['\Temma\Utils\Email']`...); an undefined key is
  instantiated as a class, except the keys starting with two underscores (`__myKey`), which
  return null when they are not defined (never instantiated, nor resolved by the loader's
  prefixes; e.g. `$this->_loader->__asynkCurrentTask?->touch()`).
- `$this->_session`: the session (`$this->_session['userId'] = 42;` array-like access).
- `$this->_config`: access to the configuration (`$this->_config->xtra('section', 'key')`);
  `getTimezone()` / `setTimezone('Europe/Paris')` read or change PHP's timezone (`setTimezone()`
  returns the previous one, to restore it afterwards).
- `$this->_request`: the request (`getMethod()`, `getParam(0)`, `getPathInfo()`, `isAjax()`...).
- `$this->_response`: the response object.
- **Data sources** are directly available as properties, named as declared in the
  configuration: `$this->db`, `$this->cache`... (see the `temma-datasource` skill).

## Execution flow

The chain is: pre-plugins → controller (`__wakeup()`, action, `__sleep()`) → post-plugins →
view. Any of these methods can alter the flow by returning:

- `self::EXEC_FORWARD` (or nothing/null): continue normally;
- `self::EXEC_STOP`: stop the current phase, go to the next one;
- `self::EXEC_HALT`: stop everything, go straight to the view (used by redirections);
- `self::EXEC_RESTART`: restart the current phase;
- `self::EXEC_REBOOT`: restart the whole chain from the first pre-plugin;
- `self::EXEC_QUIT`: stop the framework without executing the view.

The same effects can be obtained by throwing `\Temma\Exceptions\FlowHalt()`,
`FlowStop()`, `FlowRestart()`, `FlowReboot()` or `FlowQuit()` from anywhere in the call
stack, which is handy deep inside business code.

## Attributes

PHP attributes provide declarative behavior, on a controller class (applies to all actions)
or on a single action:

```php
use \Temma\Attributes\Template as TµTemplate;
use \Temma\Attributes\View as TµView;
use \Temma\Attributes\Auth as TµAuth;
use \Temma\Attributes\Methods\Post as TµPost;

class Admin extends \Temma\Web\Controller {
	#[TµAuth('admin')]
	#[TµTemplate('admin/dashboard.tpl')]
	public function dashboard() { }

	#[TµPost]
	#[TµView('~Json')]
	public function saveSettings() { }
}
```

- `#[TµTemplate('path.tpl')]`, `#[TµTemplate(prefix: 'special')]`: template selection.
- `#[TµView('~Json')]`: view selection (`~` is a shortcut for `\Temma\Views\`).
- `#[TµContentType('text/markdown')]`: content type of the response (see the `temma-view` skill).
- `#[TµAuth(...)]`: access control (see the `temma-auth` skill).
- `#[TµGet]`, `#[TµPost]`, `#[TµPut]`, `#[TµPatch]`, `#[TµDelete]`, `#[TµHead]`
  (namespace `\Temma\Attributes\Methods\`) or `#[TµMethod('POST')]`: restrict the HTTP method
  (throws an error 405 otherwise).
- `#[TµRedirect('/url')]` (other codes: `#[TµRedirect('/url', code: 301)]`), `#[TµReferer]`:
  redirections and referer checks.
- Input validation attributes are covered by the `temma-validation` skill.

## Routing

Basic routing is convention-based (URL → controller/action). The `routes` configuration key
defines virtual controllers (aliases): `'routes' => ['sitemap.xml' => '\App\Ctrl\Sitemap']`.

For parameterized routes, enable the advanced router as a pre-plugin and describe routes in
the `x-router` extended configuration:

```php
'plugins'  => ['_pre' => ['\Temma\Plugins\Router']],
'x-router' => [
	'GET:/articles/[sort:enum:alpha,date]/[page:int]' => '\MyApp\Ctrl\Cms::list($sort, $page)',
	'*:/article/[id:int]/[title:string]'              => '\MyApp\Ctrl\Cms::show($id, $title)',
],
```

Each route starts with its HTTP method in upper case (`GET`, `POST`, `PUT`, `DELETE`...), or
`*` for a route used whatever the method, followed by a colon. The method is mandatory: a
route without it (`'/articles' => ...`) or with a method in lower case is a configuration
error.

Routes can also declare per-route `_pre`/`_post` plugins alongside an `action` key.

When a route is used, the `CONTROLLER` and `ACTION` template variables are the ones of the
route; the `URL` template variable stays the requested path (`/article/12/my-title`).

## Further reading

- https://www.temma.net/en/documentation/controllers
- https://www.temma.net/en/documentation/flow
- https://www.temma.net/en/documentation/routing
- https://www.temma.net/en/documentation/internal_objects
- https://www.temma.net/en/documentation/loader
