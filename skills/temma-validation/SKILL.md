---
name: temma-validation
description: Validate input and output data in a Temma PHP framework project with validation contracts. Use when checking URL parameters, GET/POST form fields, JSON payloads, uploaded files or output data, with Check attributes, Request validate methods or the DataFilter utility.
license: MIT
---

# Data validation in Temma

Everything revolves around **validation contracts**, a compact description of expected
data, usable at three levels: declaratively with the `Check\*` attributes (most common),
programmatically with the `Request::validate*()` methods, or anywhere with the low-level
`\Temma\Utils\DataFilter::process($data, $contract)`.

## Contracts

Two interchangeable forms:

```php
// string form: type then parameters, separated by semicolons
'int; min: 0; max: 100'
'string; minLen: 2; maxLen: 50'
'email; mask: @mydomain\.com$'

// array form
['type' => 'int', 'min' => 0, 'max' => 100]
[
	'type' => 'assoc',
	'keys' => [
		'id'    => 'int',
		'name'  => 'string; minLen: 2',
		'email' => 'email',
	],
]
```

**Types**: `null`, `bool`, `true`, `false`, `int`, `float`, `string`; `email`, `url`,
`slug`, `uuid`, `color`, `phone`; `date`, `time`, `datetime`; `ip`, `ipv4`, `ipv6`,
`mac`, `port`; `isbn`, `ean`, `hash` (`md5`, `sha1`, `sha256`, `sha512`); `geo`; `enum`,
`list`, `assoc`; `json`, `binary`, `base64`. Combine with a pipe (`'null|int|string'`),
make nullable with `?` (`'?bool'`). Type names are case-insensitive (`'NULL|INT'`,
`'?Email'`); class names of custom validators keep their case.

**Common parameters**: `default` (fallback on invalid data), `min`/`max`,
`minLen`/`maxLen` (K/M/G units allowed), `mask` (regex), `values` (for `enum`; for
`list`, one contract per position), `contract` (element contract of a `list` or `json`),
`keys` (for `assoc`), `mime` (for `binary`/`base64`), `format`/`inFormat`/`outFormat`
(dates).

**Lists with `values`**: `'list; values: int, string'` expects exactly an int then a
string in strict mode (in non-strict mode, extra elements are removed and a shorter list
is accepted). A trailing `...`
(or `…`) accepts any number of extra elements as is, even in strict mode:
`'list; values: int, string, ...'` accepts `[1, 'a']` and `[1, 'a', 3.5]`, and strict mode
rejects `[1]`. `maxLen: 0` only accepts an empty list (strict) or truncates to `[]`.

**Annotations** (no effect on validation, used by the JSON Schema conversion):
`description`, `title`, `examples`. `'bool; default: false; description: True to delete the document.'`
or `['type' => 'bool', 'default' => false, 'description' => 'True to delete the document.']`.
On an associative array contract, the `type` must be explicit
(`['type' => 'assoc', 'keys' => [...], 'description' => '...']`); otherwise `description`,
`title`, `examples` or `default` would be taken as keys. In a string contract,
`examples: a, b` is ONE example (`"a, b"`); use the array form for several
(`'examples' => ['a', 'b']`).

**Quoting in string contracts**: a parameter value containing a semicolon must be
quoted (`description: "First; second"`). Inside quotes, `\"` is a quote and `\\` a
backslash; any other backslash sequence is kept as is (`mask: "^\d+;\w*$"`). Double
quotes are never part of the value: an unquoted value containing `"` loses its quotes
(`default: a "b" c` gives `a b c`); to keep one, quote and escape it
(`default: "say \"hi\""`).

**Strict vs non-strict**: by default validation is non-strict (converts `"42"` to 42,
clamps out-of-range numbers, truncates long strings). Strict mode requires exact types
and errors on violations. Control it globally (`$strict` parameter) or per contract with
a type prefix: `'=int'` (strict), `'~string'` (non-strict). The prefixes also apply to
named contracts (`'=pos'` with `pos` defined as `'int; min: 0'` is strict).

**Optional keys and wildcard** (in `assoc` contracts and GET/POST contracts): suffix a
key with `?` to make it optional (`'firstname?' => 'string'`); add `'...'` to accept
extra keys (optionally typed: `'...' => 'int'`). Without the wildcard, extra keys are
removed (non-strict) or cause an error (strict).

**Bare-name shorthand**: in GET/POST contracts (`validateInput()`, `Check\Get`,
`Check\Post`) and file contracts (`validateFiles()`, `Check\Files`), an entry with a
numeric key and a string value means "this name must be present, content accepted
as-is": `['name', 'age' => 'int']` is equivalent to `['name' => null, 'age' => 'int']`.
For files, only the presence is checked (the content is not read). This does NOT apply
to `list` contracts (`validateParams()`, `Check\Params`), where numeric keys are
positional.

**Named contracts**: declare reusable contracts in `etc/temma.php` under
`validationTypes`: a contract string (`'pos' => 'int; min: 0'`), a contract array (an
array without `type` describes the keys of an `assoc`), or a custom validator class name
(`\Temma\Utils\Validation\Validator` implementation). Use their name anywhere a contract
is expected: `#[TµCheckPost('user')]`, `validateInput('user')`,
`DataFilter::process($data, 'user')`. A named contract behaves like a type: `'?pos'`,
`'pos|string'`, `'=pos'`/`'~pos'` (forced strictness), and usage parameters override the
definition (`'pos; max: 10'`). Names written in lowercase are case-insensitive (`'POS'`).
Registered programmatically with `DataFilter::registerAlias($name, $contract)` (or an
array of `name => contract`).

## Declarative input validation: the Check attributes

Five attributes, on a controller or an action (`\Temma\Attributes\Check\` namespace):
`Params` (URL parameters, ordered list), `Get`, `Post` (associative contracts),
`Files` (uploaded files), `Payload` (request body: JSON, base64, binary).

```php
use \Temma\Attributes\Check\Post as TµCheckPost;
use \Temma\Attributes\Check\Params as TµCheckParams;
use \Temma\Attributes\Check\Payload as TµCheckPayload;

class User extends \Temma\Web\Controller {
	#[TµCheckParams(['int; min: 1', 'slug'])]
	public function show(int $id, string $slug) { }

	// on failure: redirect to the referer, POST data copied to the '__form' flash variable
	#[TµCheckPost([
		'email' => 'email',
		'name'  => 'string; minLen: 2',
	])]
	public function create() { }

	// JSON body; validated data made available in $this['jsonData']
	#[TµCheckPayload(
		['type' => 'json', 'contract' => ['id' => 'int', 'role' => 'enum; values: user, admin']],
		dataVar: 'jsonData',
	)]
	public function import() { }
}
```

Common attribute parameters (all but `Output`): `strict` (bool), `redirect` (URL on
error), `redirectVar` (template variable holding the URL), `redirectReferer` (default
true: fall back to the HTTP referer), `flashVar` (flash variable receiving the submitted
data on redirection; default `'form'` → available as `__form`; `null` disables; not
stored, with a NOTE log, when sessions are disabled), `dataVar` (template variable
receiving the validated/filtered data; not for `Files`).

Redirection priority on invalid data: `redirect` > `redirectVar` > referer (if
`redirectReferer`) > `x-security` → `redirect` configuration. If none: HTTP 403.

## Programmatic validation

The `Request` methods throw a `\Temma\Exceptions\Application` exception on failure, and
can return the filtered data through an `&$output` by-reference parameter:

```php
$this->_request->validateParams(['int; min: 1', 'slug']);            // URL parameters
$this->_request->validateInput([                                     // GET and/or POST
	'name'       => 'string',
	'firstname?' => 'string',
	'age'        => '~int',
], 'POST', true);                                                    // source, strict
$this->_request->validatePayload('base64; mime: image/gif, image/png');
$this->_request->validateFiles([
	'definition' => 'json',
	'avatar?'    => 'binary; mime: image',
]);
$this->_request->validateFiles(['id_card']);   // presence only, content not read

$output = null;
$this->_request->validateInput(['email' => 'email'], 'POST', output: $output);
```

Low level, anywhere in the code (signature
`process($in, $contract, $strict=false, $inline=false, &$output=null)`: `$output` is the
5th parameter, `$inline` is internal and must stay false; pass `output:` by name):

```php
$clean = \Temma\Utils\DataFilter::process($data, ['type' => 'list', 'contract' => 'int']);
$clean = \Temma\Utils\DataFilter::process($data, 'binary; mime: image', output: $output);
```

## Output validation

`#[TµCheckOutput([...])]` (`\Temma\Attributes\Check\Output`) declares a contract on the
**template variables** produced by the action (no redirection parameters); the same
contract can be set programmatically with `$this->_response->setValidationContract($contract)`.
The view then validates/filters outgoing data before sending it (Smarty, PHP, JSON and
INI views; the CSV, RSS and iCal views don't use the contract). If the data don't
respect the contract, the view throws a `\Temma\Exceptions\Framework` (code `BAD_OUTPUT`,
the validation exception in `getPrevious()`): it is an error of the application, sent as
an HTTP 500 error and logged as ERROR.

## JSON Schema conversion

`\Temma\Utils\DataFilter::toJsonSchema($contract)` converts a contract to a JSON Schema
(draft 2020-12, as used by MCP), returned as an associative array to be encoded with
`json_encode()`. The schema describes the expected data (as in strict mode) and is
less precise than Temma's validation (no conversion, no checksum, approximate
patterns); its goal is to give information to the client. Optional keys (`key?` or
`'mandatory' => false`) are not listed in `required`; nullable types add `null` to the
allowed types; `description`, `title`, `default` and `examples` become annotations
(default and examples are typed from the schema: `'int; default: 20'` gives `20`).
Multiple types whose JSON types overlap (`string|email`, `int|port`, `date|datetime`)
become an `anyOf` unless their constraints are identical; others are merged
(`'string|port'` gives `"type": ["string", "integer"]`). `=`/`~` prefixes are ignored;
named contracts are expanded. `DataFilter::toJsonSubSchema($contract)` returns the same
without `$schema` (an empty `\stdClass`, encoded `{}`, when any value is accepted), to
nest schemas. Custom validators accept any value unless they implement
`\Temma\Utils\Validation\JsonSchemaExportable` (method
`toJsonSchema(array $contract) : array`, receiving the contract parameters, with the used
type in `currentType`; return `[]` for "any value"; annotations, nullable and multiple
types are handled by DataFilter).

```php
$schema = \Temma\Utils\DataFilter::toJsonSchema([
	'id'      => 'int; min: 1; description: Document identifier',
	'delete?' => 'bool; default: false; description: True to delete the document.',
]);
print(json_encode($schema));
```

## Further reading

- https://www.temma.net/en/documentation/validation
- https://www.temma.net/en/documentation/helper-attr_check
- https://www.temma.net/en/documentation/helper-datafilter
