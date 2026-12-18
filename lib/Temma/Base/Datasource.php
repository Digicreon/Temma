<?php

/**
 * Datasource
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2012-2026, Amaury Bouchard
 */

namespace Temma\Base;

use \Temma\Base\Log as TµLog;

/**
 * Object for data sources management.
 *
 * A data source can be disabled temporarily (see disable() and enable()). A disabled data source behaves
 * like an empty one, and writings are ignored:
 * - isSet() returns false, count() returns 0, find() and search() return an empty array;
 * - read() and get() return the default value (or call the callback and return its result, without storing it);
 * - copyFrom() writes the default value (or the callback's result) in the local file, and returns false if there is none;
 * - mRead() and mGet() associate every requested key to null; mCopyFrom() returns 0;
 * - write(), set() and copyTo() do nothing and return false (or null if their return type is nullable);
 * - mWrite(), mSet() and mCopyTo() return 0; remove(), mRemove(), clear() and flush() do nothing.
 *
 * Must be used in an autoloader-enabled environment.
 */
abstract class Datasource implements \ArrayAccess, \Countable {
	/** Defines if the datasource could be accessed or not. */
	protected bool $_enabled = true;
	/** True for key-value data sources, where the "$source[] = $data" syntax (without key) is forbidden. */
	protected bool $_keyValue = false;

	/**
	 * Meta-factory.
	 * Create a concrete instance of the object, from a DSN string or an array of parameters.
	 * @param	string|array	$param	Parameter string or associative array of parameters.
	 * @return	\Temma\Base\Datasource	The created object.
	 * @throws	\Temma\Exceptions\Database	If the given parameters are not correct.
	 */
	static public function metaFactory(string|array $param) : \Temma\Base\Datasource {
		// check this method is not called on subclasses
		if (get_called_class() != __CLASS__) {
			TµLog::log('Temma/Base', 'ERROR', "Method metaFactory() must not be called on subclasses.");
			throw new \Temma\Exceptions\Database("Method metaFactory() must not be called on subclasses.", \Temma\Exceptions\Database::FUNDAMENTAL);
		}
		// manage DSN string
		if (is_string($param))
			return (self::factory($param));
		// search for object name
		if (!($object = $param['object'])) {
			TµLog::log('Temma/Base', 'ERROR', "Unable to find 'object' key on data source parameter array.");
			throw new \Temma\Exceptions\Database("Unable to find 'object' key on data source parameter array.", \Temma\Exceptions\Database::FUNDAMENTAL);
		}
		if (!is_a($object, '\Temma\Base\Datasource', true)) {
			TµLog::log('Temma/Base', 'ERROR', "Object '$object' is not a valid data source object.");
			throw new \Temma\Exceptions\Database("Object '$object' is not a valid data source object.", \Temma\Exceptions\Database::FUNDAMENTAL);
		}
		unset($param['object']);
		return (new $object(...$param));
	}
	/**
	 * Factory.
	 * Create a concrete instance of the object, depending of the given parameters.
	 * @param	string	$dsn	Parameter string.
	 * @return	\Temma\Base\Datasource	The created object.
	 * @throws	\Exception	If the given DSN is not correct.
	 */
	static public function factory(string $dsn) : \Temma\Base\Datasource {
		TµLog::log('Temma/Base', 'DEBUG', "Datasource object creation with DSN: '" . self::_maskDsn($dsn) . "'.");
		// manage specified data source objects
		if (preg_match('/^\[([^\]]+)\](.*)$/', $dsn, $matches)) {
			$object = $matches[1];
			$dsn = $matches[2];
			if (is_a($object, '\Temma\Base\Datasource', true)) {
				TµLog::log('Temma/Web', 'DEBUG', "Load data source '$object'.");
				return ($object::factory($dsn));
			}
		}
		// SQL databases
		foreach (\Temma\Datasources\Sql::DATABASE_TYPES as $prefix) {
			if (str_starts_with($dsn, "$prefix:"))
				return (\Temma\Datasources\Sql::factory($dsn));
		}
		// socket connexion
		foreach (\Temma\Datasources\Socket::SOCKET_TYPES as $prefix) {
			if (str_starts_with($dsn, "$prefix:"))
				return (\Temma\Datasources\Socket::factory($dsn));
		}
		// other data sources managed by Temma
		if (str_starts_with($dsn, 'memcache://'))
			return (\Temma\Datasources\Memcache::factory($dsn));
		if (str_starts_with($dsn, 'redis://') ||
		    str_starts_with($dsn, 'redis-sock://'))
			return (\Temma\Datasources\Redis::factory($dsn));
		if (str_starts_with($dsn, 'file://'))
			return (\Temma\Datasources\File::factory($dsn));
		if (str_starts_with($dsn, 's3://'))
			return (\Temma\Datasources\S3::factory($dsn));
		if (str_starts_with($dsn, 'zmq://') ||
		    str_starts_with($dsn, 'zmq-bind://'))
			return (\Temma\Datasources\ZeroMQ::factory($dsn));
		if (str_starts_with($dsn, 'sqs://'))
			return (\Temma\Datasources\Sqs::factory($dsn));
		if (str_starts_with($dsn, 'beanstalk://'))
			return (\Temma\Datasources\Beanstalk::factory($dsn));
		if (str_starts_with($dsn, 'smsmode://'))
			return (\Temma\Datasources\Smsmode::factory($dsn));
		if (str_starts_with($dsn, 'smtp://') ||
		    str_starts_with($dsn, 'smtp+tls://') ||
		    str_starts_with($dsn, 'smtps://'))
			return (\Temma\Datasources\Smtp::factory($dsn));
		if (str_starts_with($dsn, 'slack://'))
			return (\Temma\Datasources\Slack::factory($dsn));
		if (str_starts_with($dsn, 'pushover://'))
			return (\Temma\Datasources\Pushover::factory($dsn));
		if (str_starts_with($dsn, 'discord://'))
			return (\Temma\Datasources\Discord::factory($dsn));
		if (str_starts_with($dsn, 'googlechat://'))
			return (\Temma\Datasources\GoogleChat::factory($dsn));
		if (str_starts_with($dsn, 'telegram://'))
			return (\Temma\Datasources\Telegram::factory($dsn));
		if (str_starts_with($dsn, 'ai://'))
			return (\Temma\Datasources\Ai::factory($dsn));
		if (str_starts_with($dsn, 'openai://'))
			return (\Temma\Datasources\OpenAi::factory($dsn));
		if (str_starts_with($dsn, 'dummy://'))
			return (\Temma\Datasources\Dummy::factory(''));
		if (str_starts_with($dsn, 'env://')) {
			$dsn = getenv(substr($dsn, 6));
			return (self::factory($dsn));
		}
		throw new \Exception("No valid DSN provided '" . self::_maskDsn($dsn) . "'.");
	}

	/* ********** CONNECTION ********** */
	/** Open the connection. */
	public function connect() {
	}
	/** Re-open the connection. */
	public function reconnect() {
	}
	/** Close the connection. */
	public function disconnect() {
	}

	/* ********** DATA ACCESS MANAGEMENT ********** */
	/**
	 * For compatibility: Tell if the datasource is enabled or not.
	 * @return	bool	True if the datasource is enabled.
	 * @see		\Temma\Base\Cache
	 */
	public function isEnabled() : bool {
		return ($this->_enabled);
	}
	/**
	 * Enable the datasource.
	 * @return	\Temma\Base\Datasource	The current object.
	 */
	public function enable() : \Temma\Base\Datasource {
		$this->_enabled = true;
		return ($this);
	}
	/**
	 * Disable the datasource temporarily.
	 * @return	\Temma\Base\Datasource	The current object.
	 */
	public function disable() : \Temma\Base\Datasource {
		$this->_enabled = false;
		return ($this);
	}

	/* ********** STANDARD REQUESTS ********** */
	/**
	 * Squeleton method for a data existence checker implemented by derived classes.
	 * @param	string	$key	Key of the data.
	 * @return	bool	True if the data exists, false otherwise.
	 * @throws	\Temma\Exceptions\Database	Always throws an exception.
	 */
	public function isSet(string $key) : bool {
		throw new \Temma\Exceptions\Database("No isSet() method on this object.", \Temma\Exceptions\Database::FUNDAMENTAL);
	}
	/**
	 * Squeleton method for a deleter method implemented by derived classes.
	 * @param	string	$key	The key to remove.
	 * @throws	\Temma\Exceptions\Database	Always throws an exception.
	 */
	public function remove(string $key) : void {
		throw new \Temma\Exceptions\Database("No remove() method on this object.", \Temma\Exceptions\Database::FUNDAMENTAL);
	}
	/**
	 * Multiple remove.
	 * @param	array	$keys	List of keys to remove.
	 */
	public function mRemove(array $keys) : void {
		if (!$this->_enabled)
			return;
		foreach ($keys as $key)
			$this->remove($key);
	}
	/**
	 * Squeleton method for a remover method implemented by derived classes.
	 * @param	string	$pattern	The pattern to match or the key prefix. The syntax depends on the datasource.
	 */
	public function clear(string $pattern) : void {
		if (!$this->_enabled)
			return;
		$keys = $this->search($pattern);
		$this->mRemove($keys);
	}
	/**
	 * Squeleton method for a flusher method implemented by derived classes.
	 */
	public function flush() : void {
		throw new \Temma\Exceptions\Database("No flush() method on this object.", \Temma\Exceptions\Database::FUNDAMENTAL);
	}

	/* ********** RAW REQUESTS ********** */
	/**
	 * Squeleton method for a lister method implemented by derived classes.
	 * @param	string			$pattern	The pattern to match. The syntax depends on the datasource.
	 * @param	bool			$getValues	(optional) True to fetch the associated values. False by default.
	 * @param	null|bool|string|array	$sort		(optional) Sort criteria:
	 *							- null: natural order (default).
	 *							- true: descending order (natural order reversed).
	 *							- false: random order.
	 *							- string: field name, optionally prefixed with '-' for descending order.
	 *							- array: list of fields. Simple values are field names ('field' for asc,
	 *							  '-field' for desc); associative entries set the direction explicitly
	 *							  ('field' => 'asc'|'desc'); both forms can be mixed.
	 *							String/array sort is only supported by datasources that handle it.
	 * @param	int			$offset		(optional) Number of items to skip. 0 by default.
	 * @param	int			$limit		(optional) Maximum number of items to return. 0 means no limit.
	 * @return	array	List of keys, or associative array of key-value pairs.
	 * @throws	\Temma\Exceptions\Database	Always throws an exception.
	 */
	public function find(string $pattern, bool $getValues=false, null|bool|string|array $sort=null, int $offset=0, int $limit=0) : array {
		throw new \Temma\Exceptions\Database("No find() method on this object.", \Temma\Exceptions\Database::FUNDAMENTAL);
	}
	/**
	 * Squeleton method for a reader method implemented by derived classes.
	 * @param	string	$key			Key of the data.
	 * @param	mixed	$defaultOrCallback	(optional) Default scalar value or function called if the data is not found.
	 *						If scalar: the value is returned.
	 *						If callback: the value returned by the function is stored in the data source, and returned.
	 * @param	mixed	$options		(optional) Options used to store the data returned by the callback.
	 * @return	mixed	The fetched data.
	 * @throws	\Temma\Exceptions\Database	Always throws an exception.
	 */
	public function read(string $key, mixed $defaultOrCallback=null, mixed $options=null) : mixed {
		throw new \Temma\Exceptions\Database("No read() method on this object.", \Temma\Exceptions\Database::FUNDAMENTAL);
	}
	/**
	 * Multiple read.
	 * If the data source is disabled, every requested key is associated to null (like on an empty data source).
	 * @param	array	$keys	List of keys.
	 * @return	array	Associative array with the keys and their associated values (null for missing keys).
	 */
	public function mRead(array $keys) : array {
		if (!$this->_enabled)
			return (array_fill_keys($keys, null));
		$result = [];
		foreach ($keys as $key)
			$result[$key] = $this->read($key);
		return ($result);
	}
	/**
	 * Squeleton method for a getter method (writing to a local file) implemented by derived classes.
	 * @param	string	$key			Key of the data.
	 * @param	string	$localPath		Path to the local file where the data will be written.
	 * @param	mixed	$defaultOrCallback	(optional) Default scalar value or function called if the data is not found.
	 *						If scalar: the value is written in the local file.
	 *						If callback: the value returned by the function is stored in the data source, and written in the file.
	 * @param	mixed	$options		(optional) Options used to store the data returned by the callback.
	 * @return	bool	True if the key has been found and its content has been written locally.
	 * @throws	\Temma\Exceptions\IO	If the local file is not writable.
	 */
	public function copyFrom(string $key, string $localPath, mixed $defaultOrCallback=null, mixed $options=null) : bool {
		// check if the local path is writable
		$this->_prepareFileWrite($localPath);
		// get the file's data (if the data source is disabled, read() behaves like on an empty data source)
		$data = $this->read($key, $defaultOrCallback, $options);
		if ($data === null)
			return (false);
		if (!is_string($data))
			$data = self::_jsonEncode($data);
		file_put_contents($localPath, $data);
		return (true);
	}
	/**
	 * Multiple copyFrom.
	 * Missing keys, and keys whose copy raised an exception, are not counted.
	 * @param	array	$keys	Associative array with keys and the path where their associated data must be written.
	 * @return	int	The number of written files.
	 */
	public function mCopyFrom(array $keys) : int {
		if (!$this->_enabled)
			return (0);
		$fetched = 0;
		foreach ($keys as $key => $path) {
			try {
				if ($this->copyFrom((string)$key, $path))
					$fetched++;
			} catch (\Exception $e) {
			}
		}
		return ($fetched);
	}
	/**
	 * Squeleton method for a writer method implemented by derived classes.
	 * @param	string	$key		Key of the new data.
	 * @param	string	$value		Value of the data.
	 * @param	mixed	$options	(optional) Options, which depend on the data source. Every data source accepts an
	 *					associative array with an "expiration" key (lifetime of the data, in seconds),
	 *					ignored by the data sources which don't manage a data lifetime.
	 * @return	mixed	Implementation-dependent.
	 * @throws 	\Temma\Exceptions\Database	Always throws an exception.
	 */
	public function write(string $key, string $value, mixed $options=null) : mixed {
		throw new \Temma\Exceptions\Database("No write() method on this object.", \Temma\Exceptions\Database::FUNDAMENTAL);
	}
	/**
	 * Multiple write.
	 * - Null values: on key-value data sources, the associated keys are removed; on the other data sources
	 *   (message queues, messaging services...), they are skipped. In both cases, they are not counted.
	 * - Numbers are converted to strings. Other non-string values (arrays, objects, booleans) are skipped
	 *   and not counted.
	 * - A value whose writing raises an exception is skipped and not counted; the other values are written.
	 * @param	array	$data		Associative array with keys and their associated values.
	 * @param	mixed	$options	(optional) Options.
	 * @return	int	The number of written data. 0 if the data source is disabled.
	 */
	public function mWrite(array $data, mixed $options=null) : int {
		if (!$this->_enabled)
			return (0);
		$written = 0;
		foreach ($data as $key => $value) {
			try {
				if ($value === null) {
					// null values remove the keys on key-value data sources, and are skipped on the other data sources
					if ($this->_keyValue)
						$this->remove((string)$key);
					continue;
				}
				// numbers are converted to strings, other non-string values raise an exception
				$this->write((string)$key, self::_toRawValue($value), $options);
				$written++;
			} catch (\Exception $e) {
			}
		}
		return ($written);
	}
	/**
	 * Squeleton method for a setter method (reading from a local file) implemented by derived classes.
	 * @param	string	$key		Key of the new data.
	 * @param	string	$localPath	Path to the local file.
	 * @param	mixed	$options	(optional) Options, which depend on the data source. Every data source accepts an
	 *					associative array with an "expiration" key (lifetime of the data, in seconds),
	 *					ignored by the data sources which don't manage a data lifetime.
	 * @return	mixed	Implementation-dependent (the value returned by write()). False if the data source is disabled.
	 * @throws	\Temma\Exceptions\IO	If the local file is not readable.
	 */
	public function copyTo(string $key, string $localPath, mixed $options=null) : mixed {
		if (!$this->_enabled)
			return (false);
		if (!is_readable($localPath))
			throw new \Temma\Exceptions\IO("Unable to read file '$localPath'.", \Temma\Exceptions\IO::UNREADABLE);
		$data = file_get_contents($localPath);
		return ($this->write($key, $data, $options));
	}
	/**
	 * Multiple copyTo.
	 * @param	array	$data		Associative array with keys and the associated source file's path.
	 * @param	mixed	$options	(optional) Options, which depend on the data source. Every data source accepts an
	 *					associative array with an "expiration" key (lifetime of the data, in seconds),
	 *					ignored by the data sources which don't manage a data lifetime.
	 * @return	int	The number of stored data.
	 */
	public function mCopyTo(array $data, mixed $options=null) : int {
		if (!$this->_enabled)
			return (0);
		$put = 0;
		foreach ($data as $key => $path) {
			try {
				$this->copyTo((string)$key, $path, $options);
				$put++;
			} catch (\Exception $e) {
			}
		}
		return ($put);
	}

	/* ********** KEY-VALUE REQUESTS ********** */
	/**
	 * Squeleton method for a lister method implemented by derived classes.
	 * @param	string			$pattern	The pattern to match. The syntax depends on the datasource.
	 * @param	bool			$getValues	(optional) True to fetch the associated values. False by default.
	 * @param	null|bool|string|array	$sort		(optional) Sort criteria. See find() for details.
	 * @param	int			$offset		(optional) Number of items to skip. 0 by default.
	 * @param	int			$limit		(optional) Maximum number of items to return. 0 means no limit.
	 * @return	array	List of keys, or associative array of key-value pairs. Values are JSON-decoded.
	 */
	public function search(string $pattern, bool $getValues=false, null|bool|string|array $sort=null, int $offset=0, int $limit=0) : array {
		if (!$this->_enabled)
			return ([]);
		$data = $this->find($pattern, $getValues, $sort, $offset, $limit);
		if ($getValues) {
			array_walk($data, function(&$value, $key) {
				if (is_string($value))
					$value = json_decode($value, true);
			});
		}
		return ($data);
	}
	/**
	 * Squeleton method for a getter method implemented by derived classes.
	 * @param	string	$key			Key of the data.
	 * @param	mixed	$defaultOrCallback	(optional) Default scalar value or function called if the data is not found.
	 *						If scalar: the value is returned.
	 *						If callback: the value returned by the function is stored JSON-encoded in the
	 *						data source, and returned.
	 * @param	mixed	$options		(optional) Options used to store the data returned by the callback.
	 * @return	mixed	The fetched data.
	 */
	public function get(string $key, mixed $defaultOrCallback=null, mixed $options=null) : mixed {
		// fetch the data (the callback is not given to read(), which would store the raw value)
		// if the data source is disabled, read() returns null and nothing is stored by set()
		$data = $this->read($key);
		if ($data !== null)
			return (json_decode($data, true));
		// manage default value
		if (!self::_isCallback($defaultOrCallback))
			return ($defaultOrCallback);
		$value = $defaultOrCallback();
		$this->set($key, $value, $options);
		return ($value);
	}
	/**
	 * Multiple get.
	 * If the data source is disabled, every requested key is associated to null (like on an empty data source).
	 * @param	array	$keys	List of keys.
	 * @return	array	Associative array with the keys and their associated values (null for missing keys).
	 */
	public function mGet(array $keys) : array {
		if (!$this->_enabled)
			return (array_fill_keys($keys, null));
		$result = $this->mRead($keys);
		if (!$result)
			return ($result);
		array_walk($result, function(&$value, $key) {
			if (is_string($value))
				$value = json_decode($value, true);
		});
		return ($result);
	}
	/**
	 * Setter method. Derived classes may override it.
	 * The value is JSON-encoded and written using the write() method.
	 * If the data source is disabled, nothing is done and false is returned.
	 * @param	string	$key		Key of the new data.
	 * @param	mixed	$value		Value of the data. Remove the data if null.
	 * @param	mixed	$options	(optional) Options, which depend on the data source. Every data source accepts an
	 *					associative array with an "expiration" key (lifetime of the data, in seconds),
	 *					ignored by the data sources which don't manage a data lifetime.
	 * @return	mixed	Implementation-dependent (the value returned by write()). False if the data source is disabled.
	 */
	public function set(string $key, mixed $value=null, mixed $options=null) : mixed {
		if (!$this->_enabled)
			return (false);
		if (is_null($value)) {
			$this->remove($key);
			return (null);
		}
		return ($this->write($key, self::_jsonEncode($value), $options));
	}
	/**
	 * Multiple set. The values are JSON-encoded, and written using the mWrite() method.
	 * - Null values: on key-value data sources, the associated keys are removed; on the other data sources
	 *   (message queues, messaging services...), they are skipped. In both cases, they are not counted.
	 * - A value whose writing raises an exception (or which can't be JSON-encoded) is skipped and not counted.
	 * @param	array	$data		Associative array with keys and their associated values.
	 * @param	mixed	$options	(optional) Options, which depend on the data source. Every data source accepts an
	 *					associative array with an "expiration" key (lifetime of the data, in seconds),
	 *					ignored by the data sources which don't manage a data lifetime.
	 * @return	int	The number of set data. 0 if the data source is disabled.
	 */
	public function mSet(array $data, mixed $options=null) : int {
		if (!$this->_enabled)
			return (0);
		// null values are not encoded, so mWrite() removes them (key-value data sources) or skips them (other data sources)
		array_walk($data, function(&$value, $key) {
			if ($value !== null)
				$value = self::_jsonEncode($value);
		});
		return ($this->mWrite($data, $options));
	}

	/* ********** ARRAY SYNTAX ********** */
	/**
	 * Return the number of elements.
	 * @param	?string	$pattern	(optional) Pattern to match. Null to count all elements.
	 * @return	int	The number of stored elements.
	 */
	public function count(?string $pattern=null) : int {
		throw new \Temma\Exceptions\Database("No count() method on this object.", \Temma\Exceptions\Database::FUNDAMENTAL);
	}
	/**
	 * Add data in source, array-like syntax.
	 * @param	mixed	$key	Index key. Null when no key is given ("$source[] = $data", for message queues).
	 * @param	mixed	$data	Data value. The data is deleted if the value is null.
	 * @throws	\Temma\Exceptions\Database	If no key is given on a key-value data source.
	 */
	public function offsetSet(mixed $key, mixed $data) : void {
		if (($key === null) && $this->_keyValue)
			throw new \Temma\Exceptions\Database('A key is mandatory on a key-value data source.', \Temma\Exceptions\Database::FUNDAMENTAL);
		$this->set(($key ?? ''), $data);
	}
	/**
	 * Remove data from source, array-like syntax.
	 * @param	mixed	$key	Index key.
	 */
	public function offsetUnset(mixed $key) : void {
		$this->remove($key);
	}
	/**
	 * Get a data from source, array-like syntax.
	 * @param	mixed	$key	Index key.
	 * @return	mixed	The data fetched from the cache, or null.
	 */
	public function offsetGet(mixed $key) : mixed {
		return ($this->get($key));
	}
	/**
	 * Tell if a file exists in source, array-like syntax.
	 * @param	mixed	$key	Index key.
	 * @return	bool	True if the variable is set, false otherwise.
	 */
	public function offsetExists(mixed $key) : bool {
		return ($this->isSet($key));
	}

	/* ********** PROTECTED HELPERS ********** */
	/**
	 * Normalize a sort criteria (string or array form) into a list of [field, direction] pairs.
	 *
	 * Accepts:
	 * - string: 'field' (asc) or '-field' (desc).
	 * - array of strings (numeric keys): ['name', '-date', 'priority'].
	 * - associative array: ['name' => 'asc', 'date' => 'desc'].
	 * - mixed array: ['name', 'date' => 'desc', '-priority'].
	 *
	 * @param	string|array	$sort	The sort criteria.
	 * @return	array	List of pairs, each pair being [string $field, string $direction]
	 *			where $direction is 'asc' or 'desc'.
	 * @throws	\Temma\Exceptions\Database	If a field name or direction value is invalid.
	 */
	protected function _normalizeSort(string|array $sort) : array {
		$result = [];
		$items = is_string($sort) ? [$sort] : $sort;
		foreach ($items as $key => $value) {
			if (is_int($key)) {
				if (!is_string($value) || !$value)
					throw new \Temma\Exceptions\Database("Invalid sort field.", \Temma\Exceptions\Database::FUNDAMENTAL);
				if (str_starts_with($value, '-'))
					$result[] = [mb_substr($value, 1), 'desc'];
				else
					$result[] = [$value, 'asc'];
			} else {
				if (!is_string($value))
					throw new \Temma\Exceptions\Database("Invalid sort direction for field '$key'.", \Temma\Exceptions\Database::FUNDAMENTAL);
				$direction = mb_strtolower($value);
				if ($direction !== 'asc' && $direction !== 'desc')
					throw new \Temma\Exceptions\Database("Invalid sort direction '$value' for field '$key'.", \Temma\Exceptions\Database::FUNDAMENTAL);
				$result[] = [$key, $direction];
			}
		}
		return ($result);
	}
	/**
	 * Prepare the writing of a local file: create its directory if needed, and check that the file
	 * (or its directory, if the file doesn't exist yet) is writable.
	 * @param	string	$path	Path to the local file.
	 * @throws	\Temma\Exceptions\IO	If the file is not writable.
	 */
	protected function _prepareFileWrite(string $path) : void {
		$dirname = dirname($path);
		if ((!file_exists($dirname) && !mkdir($dirname, 0777, true)) ||
		    !is_writeable(file_exists($path) ? $path : $dirname)) {
			TµLog::log('Temma/Base', 'INFO', "Unable to write file '$path'.");
			throw new \Temma\Exceptions\IO("Unable to write file '$path'.", \Temma\Exceptions\IO::UNWRITABLE);
		}
	}
	/**
	 * Extract the lifetime of a data from the options given to a writing method (write(), set(), mWrite(), mSet()...).
	 * The options may be an associative array with an "expiration" key, or the lifetime itself.
	 * Every data source accepts an "expiration" key in its array of options: the data sources which manage a data
	 * lifetime use it, the other ones ignore it. So a code which doesn't know the type of its data source can always
	 * give `['expiration' => $seconds]`.
	 * @param	mixed	$options	The options.
	 * @return	int	The lifetime in seconds. 0 if no lifetime was given (or if it is not a number).
	 */
	static protected function _getExpirationOption(mixed $options) : int {
		if (is_array($options))
			$options = $options['expiration'] ?? 0;
		return (is_numeric($options) ? (int)$options : 0);
	}
	/**
	 * JSON-encode a value which is stored in (or sent through) a data source. Every data source must encode its data
	 * with this method.
	 * The UTF-8 characters are not escaped: the size of the JSON string is the size of its text. The only exceptions are
	 * the line and paragraph separators (U+2028 and U+2029, always escaped by PHP), and the U+FFFE and U+FFFF characters,
	 * which are escaped because some services refuse them (SQS).
	 * @param	mixed	$value	The value to encode.
	 * @return	false|string	The JSON string, or false if the value can't be encoded (invalid UTF-8 characters...).
	 */
	static protected function _jsonEncode(mixed $value) : false|string {
		$json = json_encode($value, JSON_UNESCAPED_UNICODE);
		if ($json === false)
			return (false);
		return (str_replace(["\u{FFFE}", "\u{FFFF}"], ['\\ufffe', '\\uffff'], $json));
	}
	/**
	 * Tell if a default value given to a reading method (read(), get(), copyFrom()...) is a callback.
	 * Strings are never considered as callbacks, because a default value may be the name of a PHP function.
	 * @param	mixed	$value	The default value or callback.
	 * @return	bool	True if the value is a callback.
	 */
	static protected function _isCallback(mixed $value) : bool {
		return (!is_string($value) && is_callable($value));
	}
	/**
	 * Check a raw value given as default value, or returned by a callback, to a raw reading method (read(), copyFrom()...).
	 * Integers and floats are converted to strings.
	 * @param	mixed	$value	The value.
	 * @return	?string	The value as a string, or null.
	 * @throws	\Temma\Exceptions\Database	If the value is not null, a string or a number.
	 */
	static protected function _toRawValue(mixed $value) : ?string {
		if (is_null($value) || is_string($value))
			return ($value);
		if (is_int($value) || is_float($value))
			return ((string)$value);
		throw new \Temma\Exceptions\Database('A raw value must be a string (' . get_debug_type($value) . ' given).', \Temma\Exceptions\Database::FUNDAMENTAL);
	}
	/**
	 * Mask the credentials and tokens of a DSN, so it can be written in logs and exception messages.
	 * Only the scheme and the host following an '@' character are kept (e.g. "mysql://***@localhost").
	 * @param	string	$dsn	The DSN.
	 * @return	string	The masked DSN.
	 */
	static protected function _maskDsn(string $dsn) : string {
		if (($pos = mb_strpos($dsn, '://')) === false)
			return ((($pos = mb_strpos($dsn, ':')) === false) ? '***' : (mb_substr($dsn, 0, $pos + 1) . '***'));
		$scheme = mb_substr($dsn, 0, $pos + 3);
		// the query string and the fragment are removed before searching the '@' character (they may contain one)
		$rest = preg_replace('/[?#].*$/s', '', mb_substr($dsn, $pos + 3));
		if (($at = mb_strrpos($rest, '@')) === false)
			return ($scheme . '***');
		// only the host is kept (the path may contain tokens)
		$host = mb_substr($rest, $at + 1);
		if (($slash = mb_strpos($host, '/')) !== false)
			$host = mb_substr($host, 0, $slash);
		return ($scheme . '***@' . $host);
	}
}

