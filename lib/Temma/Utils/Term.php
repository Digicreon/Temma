<?php

/**
 * Term
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2023-2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/helper-term
 */

namespace Temma\Utils;

// declare ticks for SIGWINCH management
declare(ticks = 1);

/**
 * Helper object used to manage terminals (TTY).
 *
 * @see	https://gist.github.com/fnky/458719343aabd01cfb17a3a4f7296797
 * @see	https://gist.github.com/JBlond/2fea43a3049b38287e5e9cefc87b2124
 */
class Term {
	/** Constant: default terminal width (without terminal). */
	const DEFAULT_WIDTH = 80;
	/** Constant: default terminal height (without terminal). */
	const DEFAULT_HEIGHT = 24;
	/** Terminal width. */
	static private int $_width = 0;
	/** Terminal height. */
	static private int $_height = 0;

	/**
	 * Read user input.
	 * @return      string  The typed text.
	 */
	static public function input() : string {
		return trim(fread(STDIN, 4096));
	}
	/**
	 * Read user input, with invisible characters displayed on the terminal.
	 * @return      string  The typed text.
	 */
	static public function password() : string {
		print("\e[8m");
		$s = self::input();
		print("\e[28m");
		return ($s);
	}
	/** Clear the terminal. */
	static public function clear() : void {
		print("\e[H\e[J");
	}
	/** Clear the terminal from the position of the cursor. */
	static public function clearFromCursor() : void {
		print("\e[0J");
	}
	/** Reset the terminal. */
	static public function reset() : void {
		print("\ec");
	}
	/** Clear the current line and move the cursor at the beginning of the line. */
	static public function clearLine() : void {
		print("\e[2K\r");
	}
	/** Clear the current line after the cursor. */
	static public function clearLineFromCursor() : void {
		print("\e[K");
	}
	/** Hide the cursor. */
	static public function hideCursor() : void {
		print("\e[?25l");
	}
	/** Show the cursor. */
	static public function showCursor() : void {
		print("\e[?25h");
	}
	/** Move cursor home (1,1 position). */
	static public function moveCursorHome() : void {
		print("\e[H");
	}
	/**
	 * Move cursor to the given coordinates.
	 * @param	int	$x	Column position.
	 * @param	int	$y	Line position.
	 */
	static public function moveCursorTo(int $x, int $y) : void {
		print("\e[" . ($y + 1) . ";{$x}H");
	}
	/** Move cursor to the beginning of the current line. */
	static public function moveCursorLineStart() : void {
		print("\r");
	}
	/**
	 * Move the cursor up.
	 * @param	int	$rows	(optional) Number of lines to move up. Default to 1.
	 */
	static public function moveCursorUp(int $rows=1) : void {
		print("\e[{$rows}A");
	}
	/**
	 * Move the cursor down.
	 * @param	int	$rows	(optional) Number of lines to move down. Default to 1.
	 */
	static public function moveCursorDown(int $rows=1) : void {
		print("\e[{$rows}B");
	}
	/**
	 * Move the cursor right.
	 * @param	int	$columns	(optional) Number of columns to move right. Default to 1.
	 */
	static public function moveCursorRight(int $columns=1) : void {
		print("\e[{$columns}C");
	}
	/**
	 * Move the cursor left.
	 * @param	int	$columns	(optional) Number of columns to move left. Default to 1.
	 */
	static public function moveCursorLeft(int $columns=1) : void {
		print("\e[{$columns}D");
	}
	/** Save cursor position, in order to restore it later (with restoreCursor() method). */
	static public function saveCursor() : void {
		print("\e7");
	}
	/** Restore cursor position (previously saved with the saveCursor() method). */
	static public function restoreCursor() : void {
		print("\e8");
	}
	/**
	 * Returns cursor position.
	 * @return	array	Array with x and y coordinates (column, line).
	 */
	static public function getCursorPosition() : array {
		$tty = shell_exec('stty -g');
		shell_exec('stty -icanon -echo');
		fwrite(STDIN, "\e[6n");
		$result = fread(STDIN, 256);
		if (!preg_match('/(\d*);(\d*)/', $result, $matches))
			return [1, 1];
		shell_exec("stty $tty");
		return [$matches[2], $matches[1]];
	}
	/**
	 * Fetch screen size.
	 * The COLUMNS and LINES environment variables are used if they are defined; otherwise the size is read on the
	 * terminal. Without terminal (e.g. execution by cron), the default size is 80 columns and 24 lines.
	 * The size is kept in cache; if the pcntl extension is available, it is updated when the terminal is resized
	 * (SIGWINCH signal).
	 * @param	bool	$force	(optional) True to get real values.
	 * @return	array	Screen width and height.
	 */
	static public function getScreenSize(bool $force=false) : array {
		// the pending signals are processed, to take into account a resizing of the terminal
		if (!$force && function_exists('pcntl_signal_dispatch'))
			pcntl_signal_dispatch();
		if (!$force && self::$_width && self::$_height)
			return [self::$_width, self::$_height];
		// the COLUMNS and LINES environment variables have priority, if they are defined
		$width = (int)getenv('COLUMNS');
		$height = (int)getenv('LINES');
		if ($width < 1 || $height < 1) {
			// the stty command gives the size of the terminal linked to its standard input (lines then columns; its
			// error messages are not displayed); it reads the controlling terminal, to get the size even when the
			// standard input and outputs are redirected; if there is no controlling terminal (command executed by
			// "su -c", for example), it reads the error output, or the standard input, if they are terminals
			$size = explode(' ', trim((string)shell_exec('stty size 2>/dev/null </dev/tty || stty size <&2 2>/dev/null || stty size 2>/dev/null')));
			if ($width < 1)
				$width = (int)($size[1] ?? 0);
			if ($height < 1)
				$height = (int)$size[0];
		}
		self::$_width = ($width > 0) ? $width : self::DEFAULT_WIDTH;
		self::$_height = ($height > 0) ? $height : self::DEFAULT_HEIGHT;
		// the size is updated when the terminal is resized (if the pcntl extension is available)
		if (function_exists('pcntl_signal')) {
			pcntl_signal(SIGWINCH, function() {
				\Temma\Utils\Term::getScreenSize(true);
			});
		}
		return [self::$_width, self::$_height];
	}
}

