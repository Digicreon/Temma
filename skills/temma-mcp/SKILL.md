---
name: temma-mcp
description: Expose a Temma PHP framework application to AI assistants as an MCP server (Model Context Protocol). Use when declaring MCP tools from controller actions, configuring the Temma MCP controller (routes, namespaces, several servers), describing tool inputs and outputs with validation contracts, restricting tools to authenticated users, or debugging an MCP client which can't list or call the tools.
license: MIT
---

# MCP servers in Temma

`\Temma\Controllers\Mcp` turns a Temma application into an MCP server over HTTP: the
actions which have the `#[TµMcp]` attribute are the **tools** that an AI assistant can list
and call. Only tools are supported (no resources, no prompts), with the stateless revision
`2026-07-28` of the protocol.

## Declaring a server

A server is a route to the controller, in `etc/temma.php`:

```php
'routes' => [
	'mcp' => '\Temma\Controllers\Mcp',        // server at /mcp
],
```

For a URL with several levels, use the Router plugin, with a route defined for **every**
HTTP method (`*`):

```php
'plugins'  => ['_pre' => ['\Temma\Plugins\Router']],
'x-router' => [
	'*:/api/mcp' => '\Temma\Controllers\Mcp::__invoke',
],
```

Configuration, in the `x-mcp` extended configuration:

```php
'x-mcp' => [
	// general configuration, shared by all the servers
	'cacheSource'    => 'redis',
	'allowedOrigins' => ['https://inspector.example.com'],
	// configuration of the server /mcp (same keys, which override the general ones)
	'/mcp' => [
		'namespace'    => 'Mcp',
		'name'         => 'Example API',
		'instructions' => 'All dates are expressed in the Europe/Paris timezone.',
	],
	'/api/admin/mcp' => [
		'namespace' => '\Admin\Mcp',
	],
],
```

| Key | Default | Role |
|---|---|---|
| `namespace` | none | Namespace of the controllers which contain the tools. |
| `cacheSource` | `cache`, if this data source exists | Data source which caches the list of tools. |
| `ttl` | `300` | Lifetime of the list of tools, in seconds (cache and clients). |
| `name` | host name and URL | Name of the server. |
| `version` | version of Temma | Version of the server. |
| `instructions` | none | Text which explains to the language model how to use the server. |
| `allowedOrigins` | `[]` | Accepted values of the `Origin` header (web pages of other sites). |

- `namespace` starting with a backslash is used as is; otherwise it is added to
  `application.defaultNamespace`. Without namespace at all, the tools are searched in the
  controllers of the global namespace. Only the classes placed directly in the directory of
  the namespace are searched (not its sub-namespaces).
- Give each server its own namespace: a server exposes every tool of its namespace.
- The cache needs a data source which manages a data lifetime (Memcache, Redis or Sql). With
  a cache, a new tool is listed by the server after `ttl` seconds at most (the clients keep
  their own copy of the list for the same duration); remove the
  `temma-mcp-registry:<server URL>` key to list it at once. A new tool can always be called
  at once. With `ttl` set to `0`, the cache is not used: the list is generated for each
  request (useful in development).
- A request without `Origin` header (every client which is not a web browser) is always
  accepted, like a request sent by a page of the site itself (same protocol, host name and
  port as the server). Any other origin must be listed in `allowedOrigins`, otherwise it gets
  a 403 error.
- The site itself is recognized by comparing `Origin` to the `Host` header, whose host name
  must be `SERVER_NAME`. So list the origin of the site in `allowedOrigins` when it is
  refused: alias of an nginx server (`SERVER_NAME` is the first name of `server_name`), or
  proxy which manages HTTPS without setting `$_SERVER['HTTPS']`. With Apache, `SERVER_NAME`
  comes from the `Host` header by default: a server which is not public must not be served
  over HTTP by the default virtual host, unless `UseCanonicalName On` is set.
- With `application.controllersSuffix`, the framework adds the suffix to the routed
  controllers too: create `class McpController extends \Temma\Controllers\Mcp { }` in the
  application, reachable at `/mcp`.

## Declaring tools

```php
namespace Mcp;

use \Temma\Attributes\Mcp as TµMcp;
use \Temma\Attributes\Check\Payload as TµCheckPayload;
use \Temma\Attributes\Check\Output as TµCheckOutput;

#[TµMcp(readOnly: true, openWorld: false)]
class Weather extends \Temma\Web\Controller {
	/**
	 * Get the current weather for a city.
	 * @param	string	$city	City name.
	 * @param	string	$unit	Temperature unit.
	 */
	#[TµMcp(title: 'Current weather')]
	#[TµCheckPayload([
		'city'  => 'string; description: "City name or zip code"',
		'unit?' => 'enum; values: celsius, fahrenheit; default: celsius',
	])]
	#[TµCheckOutput([
		'temperature' => 'float',
		'conditions'  => 'string',
	])]
	public function current(string $city, string $unit='celsius') {
		$this['temperature'] = 22.5;
		$this['conditions'] = 'Partly cloudy';
	}
}
```

- `#[TµMcp]` on a controller: every action is a tool, and the parameters of the attribute are
  the defaults of its tools. On an action: this action is a tool (its parameters override the
  ones of the controller). Actions are the public methods whose name starts with a lower-case
  letter, plus `__invoke()`; the actions inherited from a parent class are included.
- **Name**: `<controller>.<action>` (`weather.current`), or `<controller>` for `__invoke()`.
  The controllers suffix is removed. Names can't be chosen; use letters and digits only.
- **Description** (read by the language model, so write it for it): the `description`
  parameter, or the summary of the PHPDoc comment of the action (the text before the first
  `@` tag). `title` is a short name for human readers. Both are refused on a controller.
- **Annotations**: `readOnly`, `destructive`, `idempotent`, `openWorld` (booleans, sent only
  when given).
- **Arguments**: the contract of `Check\Payload` (see the `temma-validation` skill) gives the
  input schema, validates the arguments, and each of its keys must be a parameter of the
  action (same name); the arguments are given as named parameters. A parameter without
  default value must be a mandatory key. Without `Check\Payload`, the tool takes no argument.
  Use `description` in the sub-contracts: it documents each argument for the model.
- **Result**: the template variables listed by the contract of `Check\Output` (the other
  variables are not sent). Without `Check\Output`, the tool returns nothing.
- Both contracts must describe an associative array (not a scalar, not a nullable one). An
  optional key which is not given is not added by the validation: the default value of the
  PHP parameter applies, so keep it equal to the `default` of the contract. A value which
  doesn't respect a sub-contract with a `default` is replaced by this default, not refused
  (`unit: "kelvin"` gives `celsius`); don't set a `default` to get an error instead.
- A tool only sets template variables: no redirection, no HTTP error, no HTTP header, no view.
- An action which is a tool is **not a web page anymore**: its URL gives a 404 error.

Not allowed on a tool (the list of tools then fails, the reason is in the log): `Check\Payload`
or `Check\Output` on the controller class, `Check\Params`, `Check\Get`, `Check\Post` or
`Check\Files`, a `__proxy()` action in the controller, several `Check\Payload` or
`Check\Output` attributes.

## Errors

- Throw `\Temma\Exceptions\Application` for the errors that the model can fix or report
  (unknown city, quota exceeded...): its message is sent to the model.
- Any other exception gives `Internal error.` to the model; its details are in the log.
- Invalid arguments are refused before the action is executed, with the message of the
  validation.

## Access control

Users are authenticated with API keys, like with the Api plugin (HTTP Basic authentication
or bearer token, `User` and `ApiKey` tables: see the `temma-api` skill). A request without
keys is anonymous.

`#[TµAuth]` on a tool or on its controller (see the `temma-auth` skill) restricts it: a tool
which is not accessible to the user is not listed, and calling it gives the same error as an
unknown tool.

```php
#[TµMcp]
#[TµAuth]                       // every tool needs an authenticated user
class Account extends \Temma\Web\Controller {
	/** Delete the account. */
	#[TµAuth('admin')]      // this one needs the "admin" role too
	public function delete() { }
}
```

## Testing a server

```sh
curl -s https://example.com/mcp \
     -H 'Content-Type: application/json' \
     -H 'MCP-Protocol-Version: 2026-07-28' \
     -H 'Mcp-Method: tools/list' \
     -H 'Authorization: Bearer <token>' \
     -d '{"jsonrpc": "2.0", "id": 1, "method": "tools/list",
          "params": {"_meta": {"io.modelcontextprotocol/protocolVersion": "2026-07-28"}}}'
```

- The `MCP-Protocol-Version` and `Mcp-Method` headers must match the message (plus `Mcp-Name`,
  the name of the tool, for `tools/call`); otherwise the error `-32020` is returned.
- `-32603` on `tools/list` or `tools/call`: the definition of a tool is not valid; the reason
  is in the log.
- `Unknown tool` (`-32602`): wrong name (names are case-sensitive), wrong namespace, action
  without `#[TµMcp]`, or tool hidden by `#[TµAuth]`.
- `-32000` (403): the origin of the web page is not accepted; the refused origin is in the log.
- Only `POST` requests are accepted (405 otherwise).

## Further reading

- https://www.temma.net/en/documentation/mcp
- https://www.temma.net/en/documentation/helper-ctrl_mcp
- https://www.temma.net/en/documentation/helper-attr_mcp
- https://www.temma.net/en/documentation/helper-attr_check_payload
- https://www.temma.net/en/documentation/helper-attr_auth
