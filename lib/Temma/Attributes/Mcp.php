<?php

/**
 * Mcp
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-attr_mcp
 */

namespace Temma\Attributes;

use \Temma\Base\Log as TµLog;
use \Temma\Controllers\Mcp as TµMcpController;
use \Temma\Exceptions\Http as TµHttpException;

/**
 * Attribute used to declare the tools of an MCP server (Model Context Protocol).
 *
 * The tools are executed by the \Temma\Controllers\Mcp controller. An action which has this attribute is
 * not a web page anymore: it can't be reached by its URL (404 error), only through the MCP server.
 *
 * - On a controller: every action of the controller is a tool. The parameters given to the attribute
 *   are the default values of all its tools. No action of the controller can be reached by its URL.
 * - On an action: the action is a tool. The parameters override the ones given on the controller.
 *
 * The name of a tool is generated from the names of the controller and of the action
 * ("weather.current" for Weather::current(), "weather" for Weather::__invoke()). Its description is the
 * "description" parameter or, if it is not given, the summary of the PHPDoc comment of the action.
 * Its input and output schemas are generated from the \Temma\Attributes\Check\Payload and
 * \Temma\Attributes\Check\Output attributes of the action.
 *
 * Examples:
 * - Every action of the controller is a tool, which only reads data:
 * ```php
 * use \Temma\Attributes\Mcp as TµMcp;
 *
 * #[TµMcp(readOnly: true)]
 * class Weather extends \Temma\Web\Controller {
 *     // Get the current weather for a city.
 *     public function current(string $city) { }
 * }
 * ```
 *
 * - Only one action of the controller is a tool, with a title and a description:
 * ```php
 * #[TµMcp(title: 'Current weather', description: 'Get the current weather for a city.')]
 * public function current(string $city) { }
 * ```
 *
 * - Tool which modifies data, without destroying anything, and which can be called several times
 *   with the same result:
 * ```php
 * #[TµMcp(readOnly: false, destructive: false, idempotent: true)]
 * ```
 *
 * @see	\Temma\Controllers\Mcp
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
class Mcp extends \Temma\Web\Attribute {
	/**
	 * Constructor.
	 * @param	string	$type		(optional) Type of the declared element. Only "tool" is supported.
	 * @param	?string	$title		(optional) Display name of the tool, for human readers. Not allowed on a controller.
	 * @param	?string	$description	(optional) Description of the tool, for the language model. Not allowed on a controller.
	 *					If it is not given, the summary of the PHPDoc comment of the action is used.
	 * @param	?bool	$readOnly	(optional) True if the tool doesn't modify its environment.
	 * @param	?bool	$destructive	(optional) True if the tool may destroy data, false if it only adds data.
	 * @param	?bool	$idempotent	(optional) True if calling the tool several times with the same arguments has
	 *					no more effect than calling it once.
	 * @param	?bool	$openWorld	(optional) True if the tool interacts with external entities (like the web).
	 */
	public function __construct(
		protected string $type='tool',
		protected ?string $title=null,
		protected ?string $description=null,
		protected ?bool $readOnly=null,
		protected ?bool $destructive=null,
		protected ?bool $idempotent=null,
		protected ?bool $openWorld=null,
	) {
	}
	/**
	 * Processing of the attribute: the access is refused, unless the action is executed by the MCP controller.
	 * @param	\Reflector	$context	Context of the element on which the attribute is applied
	 *						(ReflectionClass, ReflectionMethod or ReflectionFunction).
	 * @throws	\Temma\Exceptions\Http	If the action is not executed by the MCP controller (404).
	 */
	public function apply(\Reflector $context) : void {
		if ($this->_loader?->get(TµMcpController::LOADER_FLAG, null, false))
			return;
		TµLog::log('Temma/Web', 'NOTE', "Direct access to an MCP tool.");
		throw new TµHttpException("Direct access to an MCP tool.", 404);
	}
	/**
	 * Returns the type of the declared element.
	 * @return	string	The type.
	 */
	public function getType() : string {
		return ($this->type);
	}
	/**
	 * Returns the display name of the tool.
	 * @return	?string	The title, or null if it was not given.
	 */
	public function getTitle() : ?string {
		return ($this->title);
	}
	/**
	 * Returns the description of the tool.
	 * @return	?string	The description, or null if it was not given.
	 */
	public function getDescription() : ?string {
		return ($this->description);
	}
	/**
	 * Returns the annotations which were given to the attribute.
	 * @return	array	Associative array, with the names of the MCP annotations as keys ("readOnlyHint",
	 *			"destructiveHint", "idempotentHint", "openWorldHint") and booleans as values.
	 *			The annotations which were not given are not returned.
	 */
	public function getAnnotations() : array {
		$annotations = [
			'readOnlyHint'    => $this->readOnly,
			'destructiveHint' => $this->destructive,
			'idempotentHint'  => $this->idempotent,
			'openWorldHint'   => $this->openWorld,
		];
		return (array_filter($annotations, fn($value) => $value !== null));
	}
}

