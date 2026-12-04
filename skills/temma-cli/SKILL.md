---
name: temma-cli
description: Write command-line scripts and cron jobs in a Temma PHP framework project, executed with bin/comma. Use when creating CLI commands, batch scripts, scheduled tasks, terminal output (colors, progress bars) or interactive prompts in a Temma application.
license: MIT
---

# Temma command-line scripts (Comma)

Comma (COMmand-line MAnager) runs CLI controllers with the whole framework initialized:
configuration, log, autoloader, dependency injection and data sources. Commands are
invoked as:

```
bin/comma <Controller>/<action> [--param1=value1] [--flag]...   # canonical form
bin/comma <Controller>/<action>/<value1>/<value2>...            # URL-like positional parameters
bin/comma <Controller>/<action> <value1> <value2>...            # space-separated positional parameters
bin/comma <Controller> <action>, <Controller>:<action>, <Controller>::<action>   # equivalent forms
bin/comma "\MyApp\Cli\CrmManager/pushData"        # namespaced controller: quote the name
bin/comma help [Controller[/action]]              # built-in documentation, from PHPDoc
```

Positional parameters fill the action's parameters from left to right, like a Temma URL;
named parameters (`--param=value`) map to the action's parameters by name; both can be
combined. A positional value cannot contain `/` in the URL-like form (use the
space-separated form or a named parameter, e.g. for file paths). For a value starting
with a dash, use the standard `--` end-of-options marker: `bin/comma Math/add 3 -- -5`.

## Writing a CLI controller

Same rules as web controllers (see the `temma-controller` skill), but the file lives in
the project's **`cli/`** directory:

```php
/** Users management. */
class User extends \Temma\Web\Controller {
	protected $_temmaAutoDao = true;

	/**
	 * Add a user.
	 * @param	string	$name	Name of the user.
	 * @param	string	$email	Email address of the user.
	 * @param	bool	$admin	(optional) Administrator rights. False by default.
	 */
	public function add(string $name, string $email, bool $admin=false) {
		$id = $this->_dao->create([
			'name'  => $name,
			'email' => $email,
			'roles' => $admin ? 'admin' : '',
		]);
		print("User created with identifier '$id'.\n");
	}
}
```

Invocation: `bin/comma User/add --name="Luke Skywalker" --email=luke@rebellion.org --admin`
or, with positional parameters: `bin/comma User/add "Luke Skywalker" luke@rebellion.org`

- Parameters map to **named** command-line options (`--email=...`) or **positional**
  values (URL-like or space-separated); a named parameter given without a value is `true`
  (boolean flags). Optional method parameters have defaults.
- `__invoke()` (root action, no parameters), `__call()`, `__proxy()`, `__wakeup()`,
  `__sleep()` behave as in web controllers. Attributes run too (when they make sense
  outside a web context).
- Available as usual: `$this->_loader`, `$this->_config`, data sources (`$this->db`),
  DAOs (`$_temmaAutoDao`, `$this->_dao`). The PHPDoc of the controller and its actions
  feeds `bin/comma help`.
- Differences with web: no routing, no plugins, no views (write to stdout), and
  `$this->_request` only carries the command-line parameters. The `controllers/`
  directory is not in the include paths: no class of this directory can be loaded by
  Comma (web controllers, but also their parent classes, helpers or attribute classes
  placed there); put the classes shared by web and CLI controllers in `lib/`.
- Put command-line controllers in `cli/` or in a namespace: a controller placed in `lib/`
  (or another include path of the web application) without namespace is also reachable
  through a URL, and so is a controller whose namespace is the `defaultNamespace` of the
  web application (e.g. `\App\Cleanup` in `lib/App/` with `defaultNamespace` `\App`).
  Only the built-in commands of Temma (`\Temma\Cli` namespace, see below) are
  protected: they are never executed by a web request (404, NOTE log).

Options placed **before** the controller name tune Comma itself: `bin/comma
conf=etc/temma-test.php User/add ...` (alternate configuration file), `inc=/path`
(additional include path), `nostderr` (do not log to stderr). CLI logs go to stderr, to
the log file (`logFile` configuration, `log/temma.log` by default) and to the log
managers (`logManager`). The log file is used only if it already exists, can be written
by the user running the command and is not a symbolic link: the command line never
creates it (a file created by another user could not be written by the web server;
create it with the web server's user); `php://` streams (`php://stdout`...) are used,
except `php://stderr` when messages are already written on stderr. If the log file can
no longer be written (full disk...), the messages that can't be written in it are lost,
without stopping the command. A log manager which doesn't exist or doesn't implement
`\Temma\Web\LogManager` makes the command fail before the controller is executed: the
error is logged as ERROR (log file, and stderr unless `nostderr` is given), then
displayed on the standard output (exit code 1).

The status returned by the action (`self::EXEC_HALT`...) is the exit code of the command
(0 when the action returns nothing). A flow control exception
(`\Temma\Exceptions\FlowHalt`, `FlowStop`...) thrown by the command ends it like the
matching return value, without any message or log: the exit code is its status (e.g. 2 for
`EXEC_HALT`). An exception or a PHP error (`\Error`) which stops the command is
displayed (exit code 1). Any exception or PHP error other than `\Temma\Exceptions\Http`
and `\Temma\Exceptions\Application` raised by `__wakeup()`, the action or `__sleep()` is
converted by the controller into an HTTP 500 error whose `getPrevious()` is the original
exception: the controller logs it as ERROR (with its file and its line), and Comma
displays the message of the original exception without logging it again. A missing
parameter, a parameter whose value can't be converted to the type declared by the
action, an option which matches no parameter of the action (`--limt=5` for `$limit`),
or an option which gives again the value of a parameter already set by a positional
value, is not converted into an HTTP 500 error: the controller logs it at NOTE level
and throws an HTTP 404 error. Only the HTTP 500 error created by `\Temma\Web\Controller`
is not logged again: any other exception or PHP error (`Http` or `Application`
exception, including an HTTP 500 error thrown by the application with a previous
exception; HTTP 404 error of a missing or invalid parameter; exception or PHP error
raised in the constructor of the controller or in an attribute of the action, which are
not converted) is logged as ERROR by Comma (with the file and the line where it was
thrown), then its own message is displayed (prefixed with `Controller::method: ` when
the controller threw it or created it, e.g. `User::add: Too few arguments to function
User::add(), ...`). When the log level of the `Temma/Cli` class is DEBUG (given by its
own key `'Temma/Cli' => 'DEBUG'`, by the `default` key, or by a single level
`'loglevels' => 'DEBUG'`), the stack trace of the original exception is also displayed
on stderr; the exit code is still 1.

Built-in commands: when a controller name doesn't start with a backslash and doesn't
match a class of the project, it is searched in the `\Temma\Cli` namespace:
`bin/comma Cache/clear` (cache clearing), `bin/comma User ...` (user management for the
Auth system), `bin/comma 'Asynk\Worker/crontab'` (async tasks),
`bin/comma AsynkManager/stats` (async tasks management, see the `temma-asynk` skill); a
project class with the same name takes precedence.

## Development server

`bin/comma Temma/serve` launches a standalone development server (PHP built-in web
server, 8 workers) on `http://<project>.localhost:8000/`; the host name comes from the
project's directory name. `bin/comma Temma/serve/8080` changes the port. The `--env`
parameter sets the platform exported in the `ENVIRONMENT` variable (`dev` by default,
used to load `etc/temma.<env>.php`). Files existing under `www/` are served as-is,
everything else goes through the front controller. Development only: production
deserves a real web server (Apache, Nginx, FrankenPHP).

## Terminal output: `\Temma\Utils\Ansi`

Static helpers producing ANSI-decorated strings:

```php
use \Temma\Utils\Ansi as TµAnsi;

print(TµAnsi::bold("Important\n"));
print(TµAnsi::color('green', 'OK') . ' ' . TµAnsi::faint('details') . "\n");
print(TµAnsi::backColor('red', 'white', 'Error') . "\n");
print(TµAnsi::title1('Big section title'));
```

- Styles: `bold()`, `faint()`, `italic()`, `underline()`, `negative()`, `strikeout()`.
- Colors: `color($textColor, $text)`, `backColor($backColor, $textColor, $text)` with
  named colors (`red`, `green`, `blue`, `yellow`...) or xterm-256 codes.
- Structure: `title1()`...`title4()`, `block()`, plus a mini-markup language via
  `style()`/`setStyle()` (`<b>`, `<color t='red'>`... tags). The text given to the titles
  and to `block()` is not interpreted (tags displayed as is); its control and formatting
  characters (ESC, C1 characters, bidirectional controls, line and paragraph separators...,
  except tabs and line feeds), U+FFFE, U+FFFF and its invalid UTF-8 characters are
  replaced by `?`. `style()` returns the text without its tags if the XML is not valid.
- Animations: `throbberStart()`/`throbberGo()`/`throbberEnd()` (spinner) and
  `progressStart()`/`progressGo()`/`progressEnd()` (progress bar, styled with
  `setProgressStyle()`).
- `TµAnsi::strlen()` and `wordwrap($text, $width)` count the columns of the visible
  characters: CSI and OSC escape sequences (styles, colors, cursor, hyperlinks; other
  sequences are counted as characters), C0 control characters and DEL count for 0, a tab
  for 8, every other character for 1 (no-break space and invalid UTF-8 characters
  included; `wordwrap()` replaces the invalid ones with `?`). `wordwrap()` splits
  the words longer than the width (it never produces a line longer than the width, which
  is 1 at least), removes the spaces at which a line is wrapped (no wrapped line starts
  with spaces, no empty line is produced), and keeps the leading spaces of each line if
  its first word fits on the line. Both accept null.
- To reuse a terminal output elsewhere: `\Temma\Utils\Text::ansiToHtml()` converts ANSI
  styles, colors and hyperlinks into escaped HTML (`|ansi2html` in Smarty templates), and
  `\Temma\Utils\Text::ansiToText()` removes all escape sequences (logs, plain text emails).

## Terminal interaction: `\Temma\Utils\Term`

Static helpers to read input and control the terminal:

```php
use \Temma\Utils\Term as TµTerm;

print('Path of the file to import: ');
$path = TµTerm::input();               // read a line from the user
print('Password: ');
$pass = TµTerm::password();            // read without echoing
```

Also: `clear()`, `clearLine()`, `hideCursor()`/`showCursor()`, cursor movement
(`moveCursorTo($x, $y)`, `moveCursorUp()`...), `getScreenSize()` (the `COLUMNS` and `LINES`
environment variables if they are defined, otherwise the size of the terminal, or 80x24
without terminal, e.g. under cron; updated on terminal resize if the pcntl extension is
available), `getCursorPosition()`.

## Cron jobs

A Comma command is directly usable in a crontab; use absolute paths:

```
42 3 * * * /path/to/project/bin/comma nostderr Backup/run
```

For long or deferred processing triggered from web requests, see the `temma-asynk` skill.

## Further reading

- https://www.temma.net/en/documentation/cli
- https://www.temma.net/en/documentation/helper-ansi
- https://www.temma.net/en/documentation/helper-term
