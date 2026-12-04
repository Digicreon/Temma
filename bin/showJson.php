#!/usr/bin/env php
<?php

/**
 * Helper script to visualize the content of a JSON file.
 *
 * @author	Amaury Bouchard <amaury@iamaury.net>
 * @copyright	© 2007-2023, Amaury Bouchard
 */

// param check
if ($_SERVER['argc'] != 2 || $_SERVER['argv'][1] == '-h' || $_SERVER['argv'][1] == '--help') {
	print("Usage: showJson.php file.json\n");
	exit(1);
}

// the UTF-8 characters are not escaped, except the C1 control characters and the formatting characters (bidirectional
// controls, zero-width characters...), which must not reach the terminal
$json = (string)json_encode(json_decode(file_get_contents($_SERVER['argv'][1]), true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
print(preg_replace_callback('/[\x{80}-\x{9F}\p{Cf}]/u', function(array $matches) : string {
	// json_encode() is called without the JSON_UNESCAPED_UNICODE option on purpose (unlike everywhere else in the
	// framework): it gives the escaped form of the character ("\u009b"...)
	return (trim(json_encode($matches[0]), '"'));
}, $json));

