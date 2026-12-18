<?php

/**
 * Redis
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2012-2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/datasource-redis
 */

namespace Temma\Datasources;

use \Temma\Base\Log as TµLog;

/**
 * Redis database management object.
 *
 * Connection setting is passed using a DSN string:
 * <ul>
 *   <li><pre>redis://host[:port][/base]</pre></li>
 *   <li><pre>redis-sock:///path/to/unix/socket[#base]</pre></li>
 * </ul>
 * Examples:
 * <ul>
 *   <li><tt>redis://localhost/1</tt></li>
 *   <li><tt>redis://db.temma.net:6379/2</tt></li>
 *   <li><tt>redis-sock:///var/run/redis/redis-server.sock</tt></li>
 *   <li><tt>redis-sock:///var/run/redis/redis-server.sock#2</tt></li>
 * </ul>
 *
 * Full example:
 * <code>
 * try {
 *     // object creation
 *     $ndb = \Temma\Datasources\Redis::factory('redis://localhost');
 *     $ndb = \Temma\Base\Datasource::factory('redis://localhost');
 *     // insertion of a key-value pair (the value is JSON-encoded)
 *     $ndb->set('key', 'value');
 *     $ndb['key'] = 'value';
 *     // insertion of a key-value pair, with a 1 hour expiration
 *     $ndb->set('key', 'value', 3600);
 *     $ndb->set('key', 'value', ['expiration' => 3600]);
 *     // insertion of many key-value pairs
 *     $ndb->mSet([
 *         'key1' => 'val1',
 *         'key2' => 'val2',
 *     ]);
 *     // fetch a value (JSON-decoded)
 *     $result = $ndb->get('key');
 *     $result = $ndb['key'];
 *     print($result);
 *     // raw values (not JSON-encoded)
 *     $ndb->write('raw-key', 'raw value');
 *     $raw = $ndb->read('raw-key');
 *     // remove a key
 *     $ndb->remove('key');
 *     unset($ndb['key']);
 *     // fetch many values (null for missing keys)
 *     $result = $ndb->mGet(['key1', 'key2', 'key3']);
 *     // display results
 *     foreach ($result as $key => $val)
 *         print("$key -> $val\n");
 *     // search keys
 *     $keys = $ndb->find('ugc:*');
 *     // search keys and their JSON-decoded values
 *     $result = $ndb->search('ugc:*', true);
 *
 *     // lists (JSON-encoded elements)
 *     $ndb->lPush('tasks', ['id' => 12]);
 *     $ndb->rPush('tasks', ['id' => 13]);
 *     $task = $ndb->rPop('tasks');
 *     $all = $ndb->lRange('tasks');
 *     // sorted sets (JSON-encoded elements, sorted by score)
 *     $ndb->zAdd('reminders', time() + 3600, ['id' => 12]);
 *     $due = $ndb->zRangeByScore('reminders', '-inf', time());
 *     $ndb->zRem('reminders', ['id' => 12]);
 *     // hashes (JSON-encoded values)
 *     $ndb->hSet('users', 'u12', ['name' => 'Alice']);
 *     $created = $ndb->hSetNx('locks', 'import', time());
 *     $user = $ndb->hGet('users', 'u12');
 *     $ndb->hDel('users', 'u12');
 *     $cursor = null;
 *     do {
 *         $users = $ndb->hScan('users', $cursor);
 *     } while ($cursor);
 * } catch (\Exception $e) {
 *     print("Database error: " . $e->getMessage());
 * }
 * </code>
 */
class Redis extends \Temma\Base\Datasource {
	/** Default Redis connection port. */
	const DEFAULT_REDIS_PORT = 6379;
	/** Number of the default Redis base. */
	const DEFAULT_REDIS_BASE = 0;
	/** Connection object. */
	protected ?\Redis $_ndb = null;
	/** Connection parameters. */
	protected ?array $_params = null;
	/** Key-value data source. */
	protected bool $_keyValue = true;

	/* ********** CONSTRUCTION ********** */
	/**
	 * Factory
	 * @param	string	$dsn	Connection string.
	 * @return	\Temma\Datasources\Redis	The created object.
	 * @throws	\Temma\Exceptions\Database	If the DSN is not correct.
	 */
	static public function factory(string $dsn) : \Temma\Datasources\Redis {
		TµLog::log('Temma/Base', 'DEBUG', "\\Temma\\Datasources\\Redis object creation with DSN: '" . self::_maskDsn($dsn) . "'.");
		// extraction of connection parameters
		$type = $host = $port = null;
		$base = '';
		if (preg_match('/^redis-sock:\/\/(\/[^#]*)#?(.*)$/', $dsn, $matches)) {
			$type = 'redis';
			$host = $matches[1];
			$base = $matches[2];
			$port = null;
		} else if (preg_match('/^([^:]+):\/\/([^\/:@?#\s]+):?(\d+)?\/?(.*)$/', $dsn, $matches)) {
			$type = $matches[1];
			$host = $matches[2];
			$port = (!empty($matches[3]) && ctype_digit($matches[3])) ? $matches[3] : self::DEFAULT_REDIS_PORT;
			$base = $matches[4];
		}
		// the socket path must be absolute, and the base must be a number (a DSN with a password, a path, a query string
		// or a fragment is refused)
		if ($type != 'redis' || ($base !== '' && !ctype_digit($base)))
			throw new \Temma\Exceptions\Database("Invalid Redis DSN '" . self::_maskDsn($dsn) . "'.", \Temma\Exceptions\Database::FUNDAMENTAL);
		$base = !empty($base) ? $base : self::DEFAULT_REDIS_BASE;
		// instance creation
		$instance = new self($host, $base, $port);
		return ($instance);
	}
	/**
	 * Constructor.
	 * @param	string	$host		Hostname, or path to the Unix socket.
	 * @param	string	$base		Number of the base to connect to.
	 * @param	?int	$port		(optional) Port number (null for a Unix socket).
	 */
	public function __construct(string $host, string $base, ?int $port=null) {
		$this->_params = [
			'host'	=> $host,
			'base'	=> $base,
			'port'	=> $port,
		];
	}
	/** Destructor. Close the connection. */
	public function __destruct() {
		if ($this->_ndb)
			$this->_ndb->close();
	}

	/* ********** CONNECTION ********** */
	/**
	 * Open the connection, if it is not already opened.
	 * A connection marked as lost by phpredis (failed connection) is opened again. After a failed command, the
	 * connection is closed (see _ndbCall()), so the next command opens a new one, which selects the base.
	 * @throws	\Temma\Exceptions\Database	If the connection failed.
	 */
	public function connect() : void {
		if (!$this->_enabled || ($this->_ndb && $this->_ndb->isConnected()))
			return;
		$this->reconnect();
	}
	/**
	 * Reconnection.
	 * @throws	\Temma\Exceptions\Database	If the connection failed.
	 */
	public function reconnect() {
		if (!$this->_enabled)
			return;
		unset($this->_ndb);
		$this->_ndb = null;
		try {
			$this->_ndb = new \Redis();
			// no port for a Unix socket
			if (isset($this->_params['port']))
				$this->_ndb->connect($this->_params['host'], $this->_params['port']);
			else
				$this->_ndb->connect($this->_params['host']);
			// the base is always selected, even the default one: it checks that the server accepts the commands (a
			// server which has reached its maximum number of clients accepts the connection, then closes it)
			if (!$this->_ndb->select($this->_params['base']))
				throw new \Exception("Unable to select database '" . $this->_params['base'] . "'.");
		} catch (\Throwable $e) {
			// the connection is not kept: if the base was not selected, phpredis could execute the next commands on the
			// base 0 (the next command opens a new connection)
			$this->_ndb = null;
			throw new \Temma\Exceptions\Database('Redis database connection error: ' . $e->getMessage(), \Temma\Exceptions\Database::CONNECTION);
		}
	}
	/** Disconnection. */
	public function disconnect() {
		unset($this->_ndb);
		$this->_ndb = null;
	}

	/* ********** SPECIAL REQUESTS ********** */
	/**
	 * Add an item at the beginning of a list.
	 * @param	string	$list	Name of the list.
	 * @param	mixed	$data	Data added to the list (JSON-encoded).
	 * @return	int	The size of the list (0 if the data source is disabled).
	 * @throws	\Temma\Exceptions\Database	If the data can't be JSON-encoded.
	 */
	public function lPush(string $list, mixed $data) : int {
		if (!$this->_enabled)
			return (0);
		$this->connect();
		return ((int)$this->_ndbCall(fn(\Redis $ndb) => $ndb->lPush($list, self::_encode($data))));
	}
	/**
	 * Add an item at the end of a list.
	 * @param	string	$list	Name of the list.
	 * @param	mixed	$data	Data added to the list (JSON-encoded).
	 * @return	int	The size of the list (0 if the data source is disabled).
	 * @throws	\Temma\Exceptions\Database	If the data can't be JSON-encoded.
	 */
	public function rPush(string $list, mixed $data) : int {
		if (!$this->_enabled)
			return (0);
		$this->connect();
		return ((int)$this->_ndbCall(fn(\Redis $ndb) => $ndb->rPush($list, self::_encode($data))));
	}
	/**
	 * Remove and return the last item of a list.
	 * @param	string	$list	Name of the list.
	 * @return	mixed	The fetched data, or null.
	 */
	public function rPop(string $list) : mixed {
		if (!$this->_enabled)
			return (null);
		$this->connect();
		$data = $this->_ndbCall(fn(\Redis $ndb) => $ndb->rPop($list));
		if ($data === false)
			return (null);
		return (json_decode($data, true));
	}
	/**
	 * Remove the occurrences of an element from a list.
	 * @param	string	$list		Name of the list.
	 * @param	int	$count		Number of occurrences to remove: from the beginning of the list if positive,
	 *					from the end if negative, all occurrences if zero.
	 * @param	mixed	$element	(optional) Element to remove (it is JSON-encoded, like the elements added with lPush()).
	 * @return	int	The number of removed elements.
	 * @throws	\Temma\Exceptions\Database	If the element can't be JSON-encoded.
	 */
	public function lRem(string $list, int $count, mixed $element=null) : int {
		if (!$this->_enabled)
			return (0);
		$this->connect();
		$result = $this->_ndbCall(fn(\Redis $ndb) => $ndb->lRem($list, self::_encode($element), $count));
		if ($result === false)
			return (0);
		return ($result);
	}
	/**
	 * Remove the last element of a list, return it and move it to the beginning of another list.
	 * @param	string	$inputList	Name of the source list.
	 * @param	string	$outputList	Name of the destination list.
	 * @return	mixed	The moved element, or null if the source list is empty (or if the data source is disabled).
	 */
	public function rPopLPush(string $inputList, string $outputList) : mixed {
		if (!$this->_enabled)
			return (null);
		$this->connect();
		$result = $this->_ndbCall(fn(\Redis $ndb) => $ndb->rPopLPush($inputList, $outputList));
		if ($result === false)
			return (null);
		return (json_decode($result, true));
	}
	/**
	 * Return the size of a list.
	 * @param	string	$list	Name of the list.
	 * @return	int	The size of the list.
	 */
	public function lLen(string $list) : int {
		if (!$this->_enabled)
			return (0);
		$this->connect();
		$result = $this->_ndbCall(fn(\Redis $ndb) => $ndb->lLen($list));
		return (($result === false) ? 0 : $result);
	}
	/**
	 * Return elements of a list, without removing them.
	 * @param	string	$list	Name of the list.
	 * @param	int	$start	(optional) Index of the first element (0 by default; negative values count from the end of the list).
	 * @param	int	$stop	(optional) Index of the last element (-1 by default, for the last element of the list).
	 * @return	array	The list of JSON-decoded elements.
	 */
	public function lRange(string $list, int $start=0, int $stop=-1) : array {
		if (!$this->_enabled)
			return ([]);
		$this->connect();
		$result = $this->_ndbCall(fn(\Redis $ndb) => $ndb->lRange($list, $start, $stop));
		if (!is_array($result))
			return ([]);
		return (array_map(fn($data) => json_decode($data, true), $result));
	}
	/**
	 * Add an element to a sorted set, or update its score if it is already in the set.
	 * @param	string		$set	Name of the sorted set.
	 * @param	int|float	$score	Score of the element (elements are sorted by score).
	 * @param	mixed		$data	Element (JSON-encoded).
	 * @return	int	1 if the element was added, 0 if it was already in the set (or if the data source is disabled).
	 * @throws	\Temma\Exceptions\Database	If the element can't be JSON-encoded.
	 */
	public function zAdd(string $set, int|float $score, mixed $data) : int {
		if (!$this->_enabled)
			return (0);
		$this->connect();
		return ((int)$this->_ndbCall(fn(\Redis $ndb) => $ndb->zAdd($set, $score, self::_encode($data))));
	}
	/**
	 * Return the elements of a sorted set whose score is between two values, without removing them.
	 * @param	string			$set	Name of the sorted set.
	 * @param	int|float|string	$min	Minimum score (included; '-inf' for no minimum).
	 * @param	int|float|string	$max	Maximum score (included; '+inf' for no maximum).
	 * @param	int			$offset	(optional) Number of elements to skip (0 by default; only used if a
	 *						maximum number of elements is given).
	 * @param	int			$count	(optional) Maximum number of elements (0 by default, for no limit).
	 * @return	array	The list of JSON-decoded elements, sorted by score.
	 */
	public function zRangeByScore(string $set, int|float|string $min, int|float|string $max, int $offset=0, int $count=0) : array {
		if (!$this->_enabled)
			return ([]);
		$this->connect();
		$options = $count ? ['limit' => [$offset, $count]] : [];
		$result = $this->_ndbCall(fn(\Redis $ndb) => $ndb->zRangeByScore($set, (string)$min, (string)$max, $options));
		if (!is_array($result))
			return ([]);
		return (array_map(fn($data) => json_decode($data, true), $result));
	}
	/**
	 * Remove an element from a sorted set.
	 * @param	string	$set	Name of the sorted set.
	 * @param	mixed	$data	Element to remove (it is JSON-encoded, like the elements added with zAdd()).
	 * @return	int	1 if the element was removed, 0 if it was not in the set (or if the data source is disabled).
	 * @throws	\Temma\Exceptions\Database	If the element can't be JSON-encoded.
	 */
	public function zRem(string $set, mixed $data) : int {
		if (!$this->_enabled)
			return (0);
		$this->connect();
		return ((int)$this->_ndbCall(fn(\Redis $ndb) => $ndb->zRem($set, self::_encode($data))));
	}
	/**
	 * Return the number of elements of a sorted set.
	 * @param	string	$set	Name of the sorted set.
	 * @return	int	The number of elements.
	 */
	public function zCard(string $set) : int {
		if (!$this->_enabled)
			return (0);
		$this->connect();
		return ((int)$this->_ndbCall(fn(\Redis $ndb) => $ndb->zCard($set)));
	}
	/**
	 * Set the value of a field of a hash.
	 * @param	string	$hash	Name of the hash.
	 * @param	string	$field	Name of the field.
	 * @param	mixed	$data	Value (JSON-encoded).
	 * @return	int	1 if the field was created, 0 if it was updated (or if the data source is disabled).
	 * @throws	\Temma\Exceptions\Database	If the value can't be JSON-encoded.
	 */
	public function hSet(string $hash, string $field, mixed $data) : int {
		if (!$this->_enabled)
			return (0);
		$this->connect();
		return ((int)$this->_ndbCall(fn(\Redis $ndb) => $ndb->hSet($hash, $field, self::_encode($data))));
	}
	/**
	 * Set the value of a field of a hash, only if the field doesn't exist yet (atomic operation).
	 * @param	string	$hash	Name of the hash.
	 * @param	string	$field	Name of the field.
	 * @param	mixed	$data	Value (JSON-encoded).
	 * @return	bool	True if the field was created, false if it already existed (or if the data source is disabled).
	 * @throws	\Temma\Exceptions\Database	If the value can't be JSON-encoded.
	 */
	public function hSetNx(string $hash, string $field, mixed $data) : bool {
		if (!$this->_enabled)
			return (false);
		$this->connect();
		return ((bool)$this->_ndbCall(fn(\Redis $ndb) => $ndb->hSetNx($hash, $field, self::_encode($data))));
	}
	/**
	 * Return the value of a field of a hash.
	 * @param	string	$hash	Name of the hash.
	 * @param	string	$field	Name of the field.
	 * @return	mixed	The JSON-decoded value, or null if the field doesn't exist.
	 */
	public function hGet(string $hash, string $field) : mixed {
		if (!$this->_enabled)
			return (null);
		$this->connect();
		$result = $this->_ndbCall(fn(\Redis $ndb) => $ndb->hGet($hash, $field));
		if (!is_string($result))
			return (null);
		return (json_decode($result, true));
	}
	/**
	 * Return all the fields of a hash.
	 * @param	string	$hash	Name of the hash.
	 * @return	array	Associative array (field names => JSON-decoded values).
	 */
	public function hGetAll(string $hash) : array {
		if (!$this->_enabled)
			return ([]);
		$this->connect();
		$result = $this->_ndbCall(fn(\Redis $ndb) => $ndb->hGetAll($hash));
		if (!is_array($result))
			return ([]);
		return (array_map(fn($data) => json_decode($data, true), $result));
	}
	/**
	 * Return the fields of a hash by batches, to iterate on a large hash without loading it entirely.
	 * The hash may be modified during the iteration: the fields added or removed in the meantime may be returned or
	 * not, and a field may be returned several times.
	 * <code>
	 * $cursor = null;
	 * do {
	 *     $fields = $ndb->hScan('users', $cursor, 500);
	 *     foreach ($fields as $field => $value) {
	 *         // ...
	 *     }
	 * } while ($cursor);
	 * </code>
	 * @param	string	$hash	Name of the hash.
	 * @param	?int	&$cursor	Iteration cursor: null for the first call, then the value set by the previous call.
	 *				It is set to 0 when the iteration is finished.
	 * @param	int	$count	(optional) Approximate number of fields returned by each call (100 by default).
	 * @return	array	Associative array (field names => JSON-decoded values), which may be empty even if the
	 *			iteration is not finished.
	 */
	public function hScan(string $hash, ?int &$cursor, int $count=100) : array {
		if (!$this->_enabled || ($cursor === 0)) {
			$cursor = 0;
			return ([]);
		}
		$this->connect();
		$result = $this->_ndbCall(function(\Redis $ndb) use ($hash, &$cursor, $count) {
			return ($ndb->hScan($hash, $cursor, '', $count));
		});
		if (!is_array($result)) {
			$cursor = 0;
			return ([]);
		}
		return (array_map(fn($data) => json_decode($data, true), $result));
	}
	/**
	 * Remove a field of a hash.
	 * @param	string	$hash	Name of the hash.
	 * @param	string	$field	Name of the field.
	 * @return	int	1 if the field was removed, 0 if it didn't exist (or if the data source is disabled).
	 */
	public function hDel(string $hash, string $field) : int {
		if (!$this->_enabled)
			return (0);
		$this->connect();
		return ((int)$this->_ndbCall(fn(\Redis $ndb) => $ndb->hDel($hash, $field)));
	}

	/* ********** ARRAY-LIKE REQUESTS ********* */
	/**
	 * Return the number of keys.
	 * @param	?string	$pattern	(optional) Pattern to match. Null to count all keys.
	 * @return	int	The number of stored keys.
	 */
	public function count(?string $pattern=null) : int {
		if (!$this->_enabled)
			return (0);
		$this->connect();
		if ($pattern === null)
			return ($this->_ndbCall(fn(\Redis $ndb) => $ndb->dbSize()));
		$count = 0;
		$it = null;
		do {
			$keys = $this->_ndbCall(function(\Redis $ndb) use (&$it, $pattern) {
				return ($ndb->scan($it, $pattern));
			});
			if (is_array($keys))
				$count += count($keys);
		} while ($it > 0);
		return ($count);
	}

	/* ********** STANDARD REQUESTS ********** */
	/**
	 * Tell if a variable is set in Redis.
	 * @param	string	$key	Index key.
	 * @return	bool	True if the variable is set, false otherwise.
	 */
	public function isSet(string $key) : bool {
		if (!$this->_enabled)
			return (false);
		$this->connect();
		return ($this->_ndbCall(fn(\Redis $ndb) => $ndb->exists($key)) ? true : false);
	}
	/**
	 * Remove a key-value pair.
	 * @param	string	$key	Key to remove.
	 */
	public function remove(string $key) : void {
		if (!$this->_enabled)
			return;
		$this->connect();
		$this->_ndbCall(fn(\Redis $ndb) => $ndb->del($key));
	}
	/**
	 * Multiple remove.
	 * @param	array	$keys	List of keys.
	 */
	public function mRemove(array $keys) : void {
		if (!$this->_enabled || !$keys)
			return;
		$this->connect();
		$this->_ndbCall(fn(\Redis $ndb) => $ndb->del($keys));
	}
	/**
	 * Remove keys from a pattern.
	 * @param	string	$pattern	Search pattern.
	 */
	public function clear(string $pattern) : void {
		if (!$this->_enabled)
			return;
		$this->connect();
		// SCAN may return an empty batch before the end of the iteration
		$it = null;
		do {
			$keys = $this->_ndbCall(function(\Redis $ndb) use (&$it, $pattern) {
				return ($ndb->scan($it, $pattern));
			});
			if ($keys)
				$this->mRemove($keys);
		} while ($it > 0);
	}
	/**
	 * Remove all data from Redis.
	 */
	public function flush() : void {
		if (!$this->_enabled)
			return;
		$this->connect();
		$this->_ndbCall(fn(\Redis $ndb) => $ndb->flushDb());
	}

	/* ********** RAW REQUESTS ********** */
	/**
	 * Search keys from a pattern.
	 * @param	string			$pattern	The pattern to match.
	 * @param	bool			$getValues	(optional) True to fetch the associated values. False by default.
	 * @param	null|bool|string|array	$sort		(optional) Sort criteria. Null and true are silently ignored
	 *							(Redis SCAN does not guarantee any order). False shuffles the result
	 *							(all matching keys are fetched before applying offset/limit). String and
	 *							array forms are not supported and trigger an exception.
	 * @param	int			$offset		(optional) Number of items to skip. 0 by default.
	 * @param	int			$limit		(optional) Maximum number of items to return. 0 means no limit.
	 * @return	array	List of keys, or associative array of key-value pairs.
	 * @throws	\Temma\Exceptions\Database	If $sort is a string or an array.
	 */
	public function find(string $pattern, bool $getValues=false, null|bool|string|array $sort=null, int $offset=0, int $limit=0) : array {
		if (!$this->_enabled)
			return ([]);
		if (is_string($sort) || is_array($sort))
			throw new \Temma\Exceptions\Database("Redis datasource does not support field-based sort.", \Temma\Exceptions\Database::FUNDAMENTAL);
		$this->connect();
		$result = [];
		$it = null;
		if ($sort === false) {
			do {
				$keys = $this->_ndbCall(function(\Redis $ndb) use (&$it, $pattern) {
					return ($ndb->scan($it, $pattern));
				});
				if (is_array($keys)) {
					foreach ($keys as $key)
						$result[] = $key;
				}
			} while ($it > 0);
			shuffle($result);
			$result = array_slice($result, $offset, $limit > 0 ? $limit : null);
		} else {
			$skipped = 0;
			$collected = 0;
			do {
				$keys = $this->_ndbCall(function(\Redis $ndb) use (&$it, $pattern) {
					return ($ndb->scan($it, $pattern));
				});
				if (!is_array($keys))
					continue;
				foreach ($keys as $key) {
					if ($skipped < $offset) {
						$skipped++;
						continue;
					}
					$result[] = $key;
					$collected++;
					if ($limit > 0 && $collected >= $limit)
						break 2;
				}
			} while ($it > 0);
		}
		if ($getValues && $result)
			$result = $this->mRead($result);
		return ($result);
	}
	/**
	 * Fetch a key-value pair. The raw value is returned (not JSON-decoded).
	 * @param	string	$key			Key.
	 * @param	mixed	$defaultOrCallback	(optional) Default scalar value or function called if the data is not found.
	 *						If scalar: the value is returned.
	 *						If callback: the value returned by the function (a string) is stored as is in the
	 *						data source, and returned.
	 * @param	mixed	$options		(optional) Key expiration timeout (in seconds, or associative array with an
	 *						"expiration" key) used to store the data returned by the callback.
	 * @return	?string	The value associated to the key.
	 * @throws	\Temma\Exceptions\Database	If the default value or the value returned by the callback is not a string.
	 */
	public function read(string $key, mixed $defaultOrCallback=null, mixed $options=null) : ?string {
		// fetch the data (a disabled data source behaves like an empty one)
		if ($this->_enabled) {
			$this->connect();
			$value = $this->_ndbCall(fn(\Redis $ndb) => $ndb->get($key));
			if ($value !== false)
				return ($value);
		}
		// manage default value
		if (!self::_isCallback($defaultOrCallback))
			return (self::_toRawValue($defaultOrCallback));
		$value = self::_toRawValue($defaultOrCallback());
		if ($value !== null)
			$this->write($key, $value, $options);
		return ($value);
	}
	/**
	 * Multiple read.
	 * If the data source is disabled, every requested key is associated to null (like on an empty data source).
	 * @param	array	$keys	List of keys.
	 * @return	array	Associative array with the keys and their associated values (null for missing keys).
	 */
	public function mRead(array $keys) : array {
		if (!$this->_enabled || !$keys)
			return (array_fill_keys($keys, null));
		$this->connect();
		$values = $this->_ndbCall(fn(\Redis $ndb) => $ndb->mget($keys));
		$result = array_combine($keys, $values);
		array_walk($result, function(&$value, $key) {
			if ($value === false)
				$value = null;
		});
		return ($result);
	}
	/**
	 * Add a key-value pair, with a raw value (not JSON-encoded). If the given value is null, the key is removed.
	 * @param	string	$key		Key.
	 * @param	mixed	$value		(optional) Value associated to the key (a string or a number, converted to string).
	 * @param	mixed	$timeout	(optional) Key expiration timeout, in seconds, or associative array with an
	 *					"expiration" key. 0 by default, to set no expiration.
	 * @return	bool	True, or false if the data source is disabled.
	 * @throws	\Temma\Exceptions\Database	If the value is not null, a string or a number.
	 * @throws	\Exception	If something went wrong.
	 */
	public function write(string $key, mixed $value=null, mixed $timeout=0) : bool {
		if (!$this->_enabled)
			return (false);
		$value = self::_toRawValue($value);
		$this->connect();
		// remove key
		if ($value === null) {
			$this->remove($key);
			return (true);
		}
		// manage options
		$timeout = self::_getExpirationOption($timeout);
		if ($timeout > 0)
			$this->_ndbCall(fn(\Redis $ndb) => $ndb->setex($key, $timeout, $value));
		else
			$this->_ndbCall(fn(\Redis $ndb) => $ndb->set($key, $value));
		return (true);
	}
	/**
	 * Multiple write, with raw values (not JSON-encoded).
	 * Keys with a null value are removed (and not counted). Numbers are converted to strings; other
	 * non-string values (arrays, objects, booleans) are skipped and not counted.
	 * @param	array	$data		Associative array with keys and their associated values.
	 * @param	mixed	$timeout	(optional) Key expiration timeout, in seconds, or associative array with an
	 *					"expiration" key. 0 by default, to set no expiration.
	 * @return	int	The number of set data.
	 */
	public function mWrite(array $data, mixed $timeout=0) : int {
		if (!$this->_enabled)
			return (0);
		$this->connect();
		// remove the keys with a null value
		$removed = array_keys(array_filter($data, 'is_null'));
		$this->mRemove($removed);
		$data = array_diff_key($data, array_flip($removed));
		// convert numbers to strings, skip the other non-string values
		foreach ($data as $key => $value) {
			try {
				$data[$key] = self::_toRawValue($value);
			} catch (\Temma\Exceptions\Database $e) {
				unset($data[$key]);
			}
		}
		if (!$data || !$this->_ndbCall(fn(\Redis $ndb) => $ndb->mset($data)))
			return (0);
		// manage timeouts
		$timeout = self::_getExpirationOption($timeout);
		if ($timeout > 0) {
			foreach ($data as $key => $value)
				$this->_ndbCall(fn(\Redis $ndb) => $ndb->expire($key, $timeout));
		}
		return (count($data));
	}

	/* ********** KEY-VALUE REQUESTS ********** */
	/**
	 * Return a list of keys that match a pattern.
	 * @param	string			$pattern	The pattern to match. Use the asterisk as wildcard.
	 * @param	bool			$getValues	(optional) True to fetch the associated values. False by default.
	 * @param	null|bool|string|array	$sort		(optional) Sort criteria. Null and true are silently ignored
	 *							(Redis SCAN does not guarantee any order). False shuffles the result
	 *							(all matching keys are fetched before applying offset/limit). String and
	 *							array forms are not supported and trigger an exception.
	 * @param	int			$offset		(optional) Number of items to skip. 0 by default.
	 * @param	int			$limit		(optional) Maximum number of items to return. 0 means no limit.
	 * @return	array	List of keys, or associative array of key-value pairs. Values are JSON-decoded.
	 * @throws	\Temma\Exceptions\Database	If $sort is a string or an array.
	 */
	public function search(string $pattern, bool $getValues=false, null|bool|string|array $sort=null, int $offset=0, int $limit=0) : array {
		if (!$this->_enabled)
			return ([]);
		if (is_string($sort) || is_array($sort))
			throw new \Temma\Exceptions\Database("Redis datasource does not support field-based sort.", \Temma\Exceptions\Database::FUNDAMENTAL);
		$this->connect();
		$result = [];
		$it = null;
		if ($sort === false) {
			do {
				$keys = $this->_ndbCall(function(\Redis $ndb) use (&$it, $pattern) {
					return ($ndb->scan($it, $pattern));
				});
				if (is_array($keys)) {
					foreach ($keys as $key)
						$result[] = $key;
				}
			} while ($it > 0);
			shuffle($result);
			$result = array_slice($result, $offset, $limit > 0 ? $limit : null);
		} else {
			$skipped = 0;
			$collected = 0;
			do {
				$keys = $this->_ndbCall(function(\Redis $ndb) use (&$it, $pattern) {
					return ($ndb->scan($it, $pattern));
				});
				if (!is_array($keys))
					continue;
				foreach ($keys as $key) {
					if ($skipped < $offset) {
						$skipped++;
						continue;
					}
					$result[] = $key;
					$collected++;
					if ($limit > 0 && $collected >= $limit)
						break 2;
				}
			} while ($it > 0);
		}
		if ($getValues && $result) {
			$result = $this->mRead($result);
			array_walk($result, function(&$value, $key) {
				if ($value === false)
					$value = null;
				else if (is_string($value))
					$value = json_decode($value, true);
			});
		}
		return ($result);
	}
	/**
	 * Fetch a key-value pair.
	 * @param	string	$key			Key.
	 * @param	mixed	$defaultOrCallback	(optional) Default scalar value or function called if the data is not found.
	 *						If scalar: the value is returned.
	 *						If callback: the value returned by the function is stored JSON-encoded in the
	 *						data source, and returned.
	 * @param	mixed	$options		(optional) Key expiration timeout (in seconds, or associative array with an
	 *						"expiration" key) used to store the data returned by the callback.
	 * @return	mixed	The JSON-decoded value associated to the key.
	 */
	public function get(string $key, mixed $defaultOrCallback=null, mixed $options=null) : mixed {
		// fetch the data (a disabled data source behaves like an empty one)
		if ($this->_enabled) {
			$this->connect();
			$value = $this->_ndbCall(fn(\Redis $ndb) => $ndb->get($key));
			if ($value !== false)
				return (json_decode($value, true));
		}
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
	 * @return	array	Associative array with the keys and their JSON-decoded associated values (null for missing keys).
	 */
	public function mGet(array $keys) : array {
		if (!$this->_enabled || !$keys)
			return (array_fill_keys($keys, null));
		$this->connect();
		$values = $this->_ndbCall(fn(\Redis $ndb) => $ndb->mget($keys));
		$result = array_combine($keys, $values);
		array_walk($result, function(&$value, $key) {
			if ($value === false)
				$value = null;
			else if (is_string($value))
				$value = json_decode($value, true);
		});
		return ($result);
	}
	/**
	 * Add a key-value pair. The value is JSON-encoded. If the given value is null, the key is removed.
	 * @param	string	$key		Key.
	 * @param	mixed	$value		(optional) Value associated to the key.
	 * @param	mixed	$timeout	(optional) Key expiration timeout, in seconds, or associative array with an
	 *					"expiration" key. 0 by default, to set no expiration.
	 * @return	bool	True, or false if the data source is disabled.
	 * @throws	\Exception	If something went wrong.
	 */
	public function set(string $key, mixed $value=null, mixed $timeout=0) : bool {
		if (!$this->_enabled)
			return (false);
		$this->connect();
		// remove key
		if (is_null($value)) {
			$this->remove($key);
			return (true);
		}
		// manage options
		$timeout = self::_getExpirationOption($timeout);
		// set value
		$value = self::_jsonEncode($value);
		if ($timeout > 0)
			$this->_ndbCall(fn(\Redis $ndb) => $ndb->setex($key, $timeout, $value));
		else
			$this->_ndbCall(fn(\Redis $ndb) => $ndb->set($key, $value));
		return (true);
	}
	/**
	 * Multiple set. The values are JSON-encoded.
	 * @param	array	$data		Associative array with keys and their associated values. Keys with a null value are removed
	 *					(and not counted).
	 * @param	mixed	$timeout	(optional) Key expiration timeout, in seconds, or associative array with an
	 *					"expiration" key. 0 by default, to set no expiration.
	 * @return	int	The number of set data.
	 */
	public function mSet(array $data, mixed $timeout=0) : int {
		if (!$this->_enabled)
			return (0);
		$this->connect();
		// remove the keys with a null value
		$removed = array_keys(array_filter($data, 'is_null'));
		$this->mRemove($removed);
		$data = array_diff_key($data, array_flip($removed));
		// values which can't be JSON-encoded are skipped
		$data = array_filter(array_map(self::_jsonEncode(...), $data), fn($value) => ($value !== false));
		if (!$data || !$this->_ndbCall(fn(\Redis $ndb) => $ndb->mset($data)))
			return (0);
		// manage timeouts
		$timeout = self::_getExpirationOption($timeout);
		if ($timeout > 0) {
			foreach ($data as $key => $value)
				$this->_ndbCall(fn(\Redis $ndb) => $ndb->expire($key, $timeout));
		}
		return (count($data));
	}

	/* ********** PROTECTED METHODS ********** */
	/**
	 * Execute a command on the Redis server.
	 * If phpredis throws an exception (connection lost, read error...), the connection is closed before the exception
	 * is thrown again: phpredis would open a new connection by itself at the next command, without selecting the base
	 * again (the commands would be executed on the base 0); the next command opens a new connection, which selects the
	 * base.
	 * @param	callable	$call	Function which receives the \Redis object, and executes the command.
	 * @return	mixed	The value returned by the function.
	 * @throws	\RedisException	If the command failed.
	 */
	protected function _ndbCall(callable $call) : mixed {
		try {
			return ($call($this->_ndb));
		} catch (\RedisException $e) {
			$this->disconnect();
			throw $e;
		}
	}

	/* ********** PRIVATE STATIC METHODS ********** */
	/**
	 * JSON-encode a value.
	 * @param	mixed	$data	The value.
	 * @return	string	The JSON string.
	 * @throws	\Temma\Exceptions\Database	If the value can't be JSON-encoded (invalid UTF-8 characters...).
	 */
	static private function _encode(mixed $data) : string {
		$json = self::_jsonEncode($data);
		if ($json === false)
			throw new \Temma\Exceptions\Database('Unable to JSON-encode the data: ' . json_last_error_msg(), \Temma\Exceptions\Database::QUERY);
		return ($json);
	}
}

