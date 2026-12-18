---
name: temma-plugin
description: Write and configure pre-plugins and post-plugins in a Temma PHP framework project. Use when adding cross-cutting behavior around controllers (authentication checks, URL rewriting, common template variables, request/response transformations) or when configuring the plugins chain in etc/temma.php.
license: MIT
---

# Temma plugins

Plugins are controllers with an extra capability: they run **before** (pre-plugins)
and/or **after** (post-plugins) the controller, for all requests or a subset of them.
Typical uses: access control, extracting a language prefix from URLs, injecting template
variables common to all pages, post-processing generated data.

Plugin source files live in the project's `controllers/` directory, like controllers.
The same class can be both a plugin and a controller.

## Writing a plugin

A plugin extends `\Temma\Web\Plugin` (which extends `\Temma\Web\Controller`, so
everything from the `temma-controller` skill applies: template variables, `$this->_loader`,
`$this->_session`, flow control...):

```php
class CheckPlugin extends \Temma\Web\Plugin {
	public function plugin() {
		$this['checked'] = true;
	}
}
```

Method resolution:
- `plugin()` is called whether the class is used as a pre- or post-plugin;
- if `preplugin()` exists, it is preferred when running in the pre-plugin chain;
- if `postplugin()` exists, it is preferred in the post-plugin chain.
- these methods may be defined by the plugin class or inherited from a parent class (a
  plugin can extend another plugin without redefining them); a plugin which has neither
  the dedicated method nor `plugin()` raises a 500 error.

Plugins communicate with each other and with the controller through template variables.
They control the execution flow with the same return values as actions (`self::EXEC_STOP`,
`EXEC_HALT`, `EXEC_RESTART`...; see the `temma-controller` skill). For example an
authentication pre-plugin returns `$this->_redirect('/login')` to short-circuit the
controller.

## Configuration

The `plugins` key of `etc/temma.php` declares the chains. Plugins run in declaration
order. The global pre-plugins (`_pre` at the first level of `plugins`) are executed first;
then the pre-plugins specific to the controller and to the action are listed with the
final names of the controller and of the action (after the URL rewriting done by the
global plugins, like Language or KebabCaseUrl), and executed.

The key of a configuration specific to a controller is either the full name of the
controller object, with or without leading backslash (`'Admin'`, `'\Admin'`,
`'\MyApp\Controllers\Admin'`; with a `defaultNamespace`, the full name is required), or
the name of the controller as it is in the URL, after the rewriting done by the global
pre-plugins (`'admin'`; `'v1\user'` with the Api plugin). Prefer the object name: it
designates the controller whatever the way it is reached (route, root controller,
default controller, Api plugin...), whereas the URL name applies only when the
controller is reached by this name. The same rule applies to the inverse keys
(leading hyphen). For access control, prefer the attributes (`#[TµAuth]`, see the
`temma-auth` skill): they apply whatever the way the controller is reached.

```php
'plugins' => [
	// global plugins, for all requests
	'_pre'  => ['AuthenticationPlugin', '\MyApp\SomePlugin'],
	'_post' => ['CleanSessionPlugin'],

	// plugins for one controller only (full name of the controller object)
	'\MyApp\Controllers\Homepage' => [
		'_pre'  => ['SomePlugin'],
		'_post' => ['LastPlugin'],
		// plugins for one action of this controller
		'show' => [
			'_pre' => ['SpecialPlugin'],
		],
		// for all actions of this controller except one (leading hyphen)
		'-remove' => [
			'_pre' => ['BarPlugin'],
		],
	],

	// for all controllers except one (leading hyphen), here the Auth controller of Temma
	'-\Temma\Controllers\Auth' => [
		'_pre' => ['AuthPlugin'],
	],
],
```

Built-in plugins, ready to enable: `\Temma\Plugins\Api` (see the `temma-api` skill),
`\Temma\Plugins\Router` (advanced routing, see `temma-controller`),
`\Temma\Plugins\Cache` (full-page cache), `\Temma\Plugins\Debug` (debug toolbar, never in
production), `\Temma\Plugins\Language` (localization), `\Temma\Plugins\KebabCaseUrl`
(kebab-case URLs, see below). The advanced router also supports per-route `_pre`/`_post`
lists.

### KebabCaseUrl plugin

`/my-controller/some-action/first-param` runs `MyController::someAction('first-param')`
(the parameters are not converted):
- a controller or action name with an upper case character, a non-ASCII character, or
  not in canonical kebab case (underscore, dash at the beginning or at the end, double
  dash, dash not followed by a letter), gives a 404 error (NOTE log); with the Api
  plugin, the check applies to the controller name without the version
  (`/v1/-my-thing/...` gives a 404 error);
- each upper case letter of a method or controller name matches a dash followed by a
  letter: write acronyms as words (`showPdf()` is reachable as `/show-pdf`; `showPDF()`
  would need `/show-p-d-f`; the `PdfExport` controller is reachable as `/pdf-export`);
  a digit is not preceded by a dash (`show2fa()` is reachable as `/show2fa`, and
  `/show-2fa` gives a 404 error; `tab2Edit()` is reachable as `/tab2-edit`);
- place it after the Language and Api plugins in `_pre`: it also converts the controller
  with a namespace set by the Api plugin (`/v1/my-thing/some-action` runs
  `\v1\MyThing::someAction()`);
- it is not used with the Router plugin: the routes give the controllers and the actions
  directly (`'GET:/my-ctrl/show-pdf' => '\MyApp\Controllers\MyCtrl::showPdf()'`);
- the `CONTROLLER` and `ACTION` template variables receive the converted names, without
  the namespace added by another plugin (`myThing` and `someAction`);
- the keys of the `routes` configuration (controller aliases) are compared to the
  converted name: write `'aboutUs' => '\MyApp\Controllers\About'` for `/about-us`.

## Modifying the request (controller/action rewriting)

A plugin can rewrite what the framework will execute, through `$this->_request`:
`getController()`, `getAction()`, `getParams()`, `getParam($i)`, and their setters
`setController()`, `setAction()`, `setParams()`, `setParam($i, $v)`. When changing
controller or action, also update the `CONTROLLER`, `ACTION` and `URL` template
variables. Classic example, a language-prefix extractor (`/en/article/show/123` handled
as `/article/show/123`):

```php
class LangExamplePlugin extends \Temma\Web\Plugin {
	public function preplugin() {
		$lang = $this['CONTROLLER'];                     // first URL chunk
		$newController = $this['ACTION'];
		$params = $this->_request->getParams();
		$newAction = array_shift($params);
		// shift everything one chunk left
		$this->_request->setController($newController);
		$this->_request->setAction($newAction);
		$this->_request->setParams($params);
		// keep template variables in sync
		$this['lang'] = $lang;
		$this['CONTROLLER'] = $newController;
		$this['ACTION'] = $newAction;
		$this['URL'] = mb_substr($this['URL'], mb_strlen($lang) + 1);
	}
}
```

A plugin can also read and rewrite the plugins chain itself through
`$this->_loader->config->plugins` (get, modify, set back); return `EXEC_RESTART` or
`EXEC_REBOOT` to make the new chain effective.

## Further reading

- https://www.temma.net/en/documentation/plugins
- https://www.temma.net/en/documentation/flow
