<?php

/**
 * Sql
 * @author	Amaury Bouchard <amaury@amaury.net>
 * @copyright	© 2007-2026, Amaury Bouchard
 * @link	https://www.temma.net/documentation/datasource-sql
 */

namespace Temma\Datasources;

use \Temma\Base\Log as TµLog;
use \Temma\Exceptions\Database as TµDatabaseException;

/**
 * Database connexion object.
 *
 * Connection setting is done using a DSN string:
 * <pre>type://login:password@host/base</pre>
 * Examples:
 * <ul>
 *   <li><tt>mysql://user:pwd@localhost/database</tt></li>
 *   <li><tt>pgsql://user:pwd@localhost/database</tt></li>
 *   <li><tt>sqlite:/path/to/file.sq3</tt></li>
 * </ul>
 *
 * For a MySQL connection using Unix socket:
 * <pre>mysql://login:password@localhost/database#path.sock</pre>
 * Example: <tt>mysql://user:pwd@localhost/database#/var/run/mysqld/mysqld.sock</tt>
 *
 * Simple example:
 * <code>
 * try {
 *     // object creation (the connection is opened at the first request)
 *     $db = \Temma\Datasources\Sql::factory('mysql://user:pwd@localhost/database');
 *     $db = \Temma\Base\Datasource::factory('mysql://user:pwd@localhost/database');
 *     // simple request
 *     $db->exec("DELETE FROM Bar");
 *     // request which fetch one line of data
 *     $result = $db->queryOne("SELECT COUNT(*) AS cnt FROM Foo");
 *     print($result['cnt']);
 *     // request which fetch many lines of data
 *     $result = $db->queryAll("SELECT id, name FROM Foo");
 *     // display results
 *     foreach ($result as $line)
 *         print($line['id'] . " -> " . $line['name'] . "\n");
 *     // request with parameters (prepared query)
 *     $result = $db->queryAll("SELECT id, name FROM Foo WHERE color = ?", null, null, ['blue']);
 *     // request which fetch many lines of data, indexed by the 'id' field, with the 'name' field as value
 *     $names = $db->queryAll("SELECT id, name FROM Foo", 'id', 'name');
 * } catch (\Exception $e) {
 *     print("Database error: " . $e->getMessage());
 * }
 * </code>
 *
 * Prepared queries:
 * <code>
 * // values given in a list
 * $stmt = $db->prepare("UPDATE toto SET color = ? WHERE id = ?");
 * $stmt->exec(['blue', 12]);
 * // values given in an associative array
 * $stmt = $db->prepare("UPDATE toto SET color = :color WHERE id = :id");
 * $stmt->exec([':color' => 'blue', ':id' => 12]);
 * // fetch values
 * $stmt = $db->prepare("SELECT * from toto WHERE color = :color");
 * $result = $stmt->queryAll([':color' => 'blue']);
 * $result = $stmt->queryAll([':color' => 'red']);
 * // fetch one line
 * $stmt = $db->prepare("SELECT * from toto WHERE id = ?");
 * $line = $stmt->queryOne([12]);
 * </code>
 *
 * Transactional example:
 * <code>
 * // object creation
 * $db = \Temma\Base\Datasource::factory('mysql://user:pwd@localhost/database');
 * // transactional requests, automatically committed or rolled-back
 * // (if the function throws an exception, the transaction is rolled back and the exception is not propagated)
 * $db->transaction(function($db) {
 *     // insertion request
 *     $db->exec("INSERT INTO Foo SET name = 'pouet'");
 *     // bad request, will raise an exception => roll-back
 *     $db->exec("INSERT foobar");
 * });
 * // other kind of transactional requests
 * // start the transaction (outside of the try block: if it fails, there is no transaction to roll back)
 * $db->startTransaction();
 * try {
 *     // insertion request
 *     $db->exec("INSERT INTO Foo SET name = 'pouet'");
 *     // bad request, will raise an exception
 *     $db->exec("INSERT foobar");
 *     // commit of the transaction if everything is fine
 *     $db->commit();
 * } catch (\Exception $e) {
 *     // rollback of the transaction
 *     $db->rollback();
 * }
 * </code>
 *
 * Connection loss (MySQL/MariaDB): when a request fails because the connection to the server was lost (server
 * restarted, connection closed by the server after its "wait_timeout"...), a new connection is opened and the request
 * is executed again (once). A request interrupted by the loss of the connection may thus be executed twice.
 * Inside a transaction, the request is not executed again: the transaction is lost, the \PDOException is thrown, and
 * the next requests fail too until rollback() is called (they are not executed outside of the transaction).
 * Statements created by prepare() are not concerned. The state of the session (variables, temporary tables, locks)
 * is lost with the connection.
 *
 * Foreign keys (SQLite): SQLite doesn't enforce foreign key constraints by default. They are enabled each time a
 * connection is opened ("PRAGMA foreign_keys = ON"), so SQLite behaves like the other engines: a row can't reference
 * a missing row, and the "ON DELETE" / "ON UPDATE" actions are executed.
 *
 * For use as a regular datasource (key-value mode, available with MySQL/MariaDB, PostgreSQL and SQLite),
 * you must create a table named 'TemmaData'. Keys are case-sensitive. With MySQL/MariaDB, keys must
 * be ASCII strings (the 'key' column uses the ASCII character set).
 * <code>
 * -- MySQL/MariaDB
 * CREATE TABLE TemmaData (
 *     `key`       VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 *     data        LONGTEXT,
 *     expiration  BIGINT,
 *     PRIMARY KEY (`key`),
 *     INDEX expiration (expiration)
 * ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
 * -- PostgreSQL and SQLite
 * CREATE TABLE TemmaData (
 *     "key"       VARCHAR(255) NOT NULL PRIMARY KEY,
 *     data        TEXT,
 *     expiration  BIGINT
 * );
 * CREATE INDEX TemmaData_expiration ON TemmaData (expiration);
 * </code>
 *
 * Data lifetime (key-value mode): a data may be written with a lifetime, given in seconds in the options
 * (number, or associative array with an "expiration" key). Its expiration date is stored as a Unix timestamp
 * in the 'expiration' column (null for a data without lifetime). An expired data is not returned anymore by
 * the reading methods (read(), get(), mRead(), mGet(), isSet(), find(), count()), even if its row still exists.
 * The expired rows are removed by the purge() method, which is also called automatically from time to time
 * when data are written (on average once every PURGE_FREQUENCY writings).
 * <code>
 * // data which expires in one hour
 * $db->set('key', $data, 3600);
 * $db->set('key', $data, ['expiration' => 3600]);
 * // remove the expired data
 * $db->purge();
 * </code>
 */
class Sql extends \Temma\Base\Datasource {
	/** Constant: In key-value mode, the expired data are purged on average once every PURGE_FREQUENCY writings. */
	const PURGE_FREQUENCY = 100;
	/** Constant: Database prefixes. */
	const DATABASE_TYPES = [
		'mysqli',
		'mysql',
		'pgsql',
		'cubrid',
		'sybase',
		'mssql',
		'dblib',
		'firebird',
		'ibm',
		'informix',
		'sqlsrv',
		'oci',
		'odbc',
		'sqlite',
		'sqlite2',
		'4D',
	];
	/** Constant: MySQL error "server has gone away" (connection lost). */
	const MYSQL_SERVER_GONE = 2006;
	/** Constant: MySQL error "lost connection to server during query". */
	const MYSQL_SERVER_LOST = 2013;
	/** Database connection objet. */
	protected ?\PDO $_db = null;
	/** Database type. */
	protected ?string $_type = null;
	/** Connection user. */
	protected ?string $_login = null;
	/** Connection password. */
	protected ?string $_password = null;
	/** Database host. */
	protected ?string $_host = null;
	/** Database port. */
	protected ?string $_port = null;
	/** Database name. */
	protected ?string $_base = null;
	/** Database Unix socket. */
	protected ?string $_socket = null;
	/** Array of buffered requests. */
	protected array $_bufferedRequests = [];
	/** Key-value data source (used in key-value mode). */
	protected bool $_keyValue = true;

	/* ********** CONSTRUCTION ********** */
	/**
	 * Factory. Creates an instance of the object, using the given parameters.
	 * @param	string	$dsn		Database connection string.
	 * @return	\Temma\Datasources\Sql	The created object.
	 * @throws	\Temma\Exceptions\Database	If something went wrong.
	 */
	static public function factory(string $dsn) : \Temma\Datasources\Sql {
		// SQLite: the DSN contains only the path to the database file (e.g. 'sqlite:/path/to/file.sq3' or 'sqlite::memory:')
		if (preg_match('/^(sqlite2?):(.+)$/', $dsn, $matches))
			return (new self($matches[1], null, null, null, null, $matches[2]));
		// parameters extraction
		$params = null;
		if (!preg_match("/^([^:]+):\/\/([^:@]+):?([^@]+)?@([^\/:]+):?(\d+)?\/([^#]*)#?(.*)$/", $dsn, $matches)) {
			throw new \Temma\Exceptions\Database("Invalid SQL DSN '" . self::_maskDsn($dsn) . "'.", \Temma\Exceptions\Database::FUNDAMENTAL);
		}
		$type = $matches[1];
		$login = $matches[2];
		$password = $matches[3];
		$host = $matches[4];
		$port = $matches[5];
		$base = $matches[6];
		$socket = $matches[7];
		// instance creation
		$instance = new self($type, $login, $password, $host, $port, $base, $socket);
		return ($instance);
	}
	/**
	 * Constructor. Opens a connection to the database server.
	 * @param	string	$type		Database type.
	 * @param	?string	$login		User login.
	 * @param	?string	$password	User password.
	 * @param	?string	$host		Database host.
	 * @param	?string	$port		Database port number.
	 * @param	?string	$base		Database name.
	 * @param	?string	$socket		Path to Unix socket.
	 */
	public function __construct(string $type, ?string $login=null, ?string $password=null, ?string $host=null, ?string $port=null, ?string $base=null, ?string $socket=null) {
		TµLog::log('Temma/Base', 'DEBUG', "SQL database object creation.");
		// check type
		if (!in_array($type, self::DATABASE_TYPES)) {
			throw new \Temma\Exceptions\Database("Invalid SQL type '$type'.", \Temma\Exceptions\Database::FUNDAMENTAL);
		}
		// set parameters
		$this->_type = ($type == 'mysqli') ? 'mysql' : $type;
		$this->_login = $login;
		$this->_password = $password;
		$this->_host = $host;
		$this->_port = $port;
		$this->_base = $base;
		$this->_socket = $socket;
	}

	/* ********** CONNECTION / DISCONNECTION ********** */
	/**
	 * Connection.
	 * @throws	\Temma\Exceptions\Database	If the connection failed.
	 */
	public function connect() : void {
		if ($this->_db)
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
		$this->disconnect();
		try {
			$pdoDsn = $this->_type . ':';
			// special process for Oracle
			if ($this->_type == 'oci')
				$pdoDsn .= 'dbname=//' . $this->_host . ':' . $this->_port . '/' . $this->_base;
			else if ($this->_type == 'sqlite' || $this->_type == 'sqlite2') {
				// SQLite: the PDO DSN contains only the file path (or ':memory:')
				$pdoDsn .= $this->_base;
			} else {
				// other databases
				$pdoDsn .= 'dbname=' . $this->_base;
				// host
				if ($this->_socket)
					$pdoDsn .= ';unix_socket=' . $this->_socket;
				else {
					$pdoDsn .= ';host=' . $this->_host;
					if ($this->_port)
						$pdoDsn .= ';port=' . $this->_port;
				}
			}
			$this->_db = new \PDO($pdoDsn, $this->_login, $this->_password);
			// SQLite: foreign keys are not enforced by default, and the setting is not stored in the database file
			if ($this->_isSqlite())
				$this->_db->exec('PRAGMA foreign_keys = ON');
		} catch (\Exception $e) {
			throw new \Temma\Exceptions\Database("SQL Database connection error: " . $e->getMessage(), \Temma\Exceptions\Database::CONNECTION);
		}
	}
	/** Disconnection. */
	public function disconnect() : void {
		unset($this->_db);
		$this->_db = null;
	}

	/* ********** TRANSACTIONS ********** */
	/**
	 * Manage a transaction automatically. The transaction is started, then the given function is called.
	 * If the function throws an exception, the transaction is rolled back (the exception is not propagated);
	 * if it raises a PHP error (\Error), the transaction is rolled back and the error is propagated;
	 * otherwise, the transaction is committed.
	 * If the commit fails (e.g. connection lost, or failure of a buffered request of the function still pending at the
	 * end of the function, executed by the commit), the transaction is rolled back and the exception is thrown.
	 * @param	callable	$callback	Anonymous function, which receives the current object as parameter.
	 * @throws	\Error	If the function raised a PHP error (the transaction is rolled back).
	 * @throws	\PDOException	If the server returns an error when the transaction is started or committed
	 *				(connection lost, see the class documentation; SQL error of a buffered request
	 *				executed by startTransaction() or commit()), or if PDO refuses it (a transaction is
	 *				already active; no active transaction at the commit, after an implicit commit by
	 *				MySQL); if the commit failed, the transaction is rolled back.
	 * @throws	\Exception	If the transaction can't be started, or if the commit failed without error from the
	 *				server (the transaction is rolled back).
	 * @throws	\Temma\Exceptions\Database	If the connection to the server can't be opened (or opened again after its loss).
	 */
	public function transaction(callable $callback) : void {
		TµLog::log('Temma/Base', 'DEBUG', "Starting a transaction.");
		$this->startTransaction();
		try {
			$callback($this);
		} catch (\Exception $e) {
			// (the transaction may have been lost with the connection to the server)
			if ($this->inTransaction())
				$this->rollback();
			return;
		} catch (\Error $error) {
			// PHP error (bug): the transaction is rolled back, and the error is propagated
			if ($this->inTransaction())
				$this->rollback();
			throw $error;
		}
		// commit (if it fails, the transaction is rolled back, so the connection is usable again)
		try {
			$this->commit();
		} catch (\Throwable $t) {
			if ($this->inTransaction())
				$this->rollback();
			throw $t;
		}
	}
	/**
	 * Start a transaction.
	 * The buffered requests waiting for execution are executed first (outside of the transaction). If one of them
	 * fails, the exception is thrown and no transaction is started.
	 * @throws	\Exception	If it's not possible to start the transaction.
	 * @throws	\Temma\Exceptions\Database	If the connection to the server can't be opened (or opened again after its loss).
	 * @throws	\PDOException	If the server returns an error (SQL error, connection lost during a transaction: see the
	 *				class documentation), or if a transaction is already active.
	 */
	public function startTransaction() : void {
		TµLog::log('Temma/Base', 'DEBUG', "Beginning transaction.");
		if (!$this->_enabled)
			return;
		// the buffered requests added before the transaction are executed before it
		$this->execBufferedRequests();
		if ($this->_pdoCall(fn(\PDO $db) => $db->beginTransaction()) === false) {
			TµLog::log('Temma/Base', 'ERROR', "Unable to start a new transaction.");
			throw new \Exception("Unable to start a new transaction.");
		}
	}
	/**
	 * Commit a transaction.
	 * The buffered requests waiting for execution are executed first (in the transaction).
	 * @throws	\Exception	If the commit failed.
	 * @throws	\Temma\Exceptions\Database	If the connection to the server can't be opened (or opened again after its loss).
	 * @throws	\PDOException	If the server returns an error (SQL error, connection lost during a transaction: see the
	 *				class documentation), or if there is no active transaction (e.g. after an implicit
	 *				commit by MySQL, caused by a DDL request).
	 */
	public function commit() : void {
		TµLog::log('Temma/Base', 'DEBUG', "Committing transaction.");
		if (!$this->_enabled)
			return;
		// the buffered requests added during the transaction are executed in the transaction
		$this->execBufferedRequests();
		if ($this->_pdoCall(fn(\PDO $db) => $db->commit()) === false) {
			TµLog::log('Temma/Base', 'ERROR', "Error during transaction commit.");
			throw new \Exception("Error during transaction commit.");
		}
	}
	/**
	 * Rollback a transaction.
	 * If a transaction is in progress, the buffered requests waiting for execution are removed (they are never
	 * executed).
	 * If the connection to the server was lost, the transaction is lost too: the connection is closed (WARN log, the
	 * next request opens a new one) and no exception is thrown.
	 * @throws	\Exception	If the rollback failed.
	 * @throws	\PDOException	If there is no active transaction (e.g. after an implicit commit by MySQL, caused by a DDL
	 *				request), or if the server returns another error.
	 */
	public function rollback() : void {
		TµLog::log('Temma/Base', 'DEBUG', "Rollbacking transaction.");
		if (!$this->_enabled)
			return;
		// the buffered requests added during the transaction are rolled back too (they are never executed); without
		// transaction (e.g. startTransaction() failed on a buffered request), the buffered requests are kept
		if ($this->inTransaction())
			$this->_bufferedRequests = [];
		// (direct call to PDO: a lost connection is not opened again, the transaction is lost anyway)
		$this->connect();
		try {
			$result = $this->_db->rollback();
		} catch (\PDOException $pe) {
			if (!self::_isConnectionLost($pe))
				throw $pe;
			// the transaction was lost with the connection: nothing to roll back, the connection is closed (the next
			// request opens a new one)
			TµLog::log('Temma/Base', 'WARN', 'Connection to the database lost, the transaction is lost: ' . $pe->getMessage());
			$this->disconnect();
			return;
		}
		if ($result === false) {
			TµLog::log('Temma/Base', 'ERROR', "Error during transaction rollback.");
			throw new \Exception("Error during transaction rollback.");
		}
	}
	/**
	 * Tell if a transaction is in progress (started with startTransaction() or transaction()).
	 * @return	bool	True if a transaction is in progress.
	 */
	public function inTransaction() : bool {
		return ($this->_db?->inTransaction() ?? false);
	}

	/* ********** SPECIAL REQUESTS ********** */
	/**
	 * Return the database engine type.
	 * @return	?string	The type ('mysql', 'pgsql', 'sqlite', ...), as defined in the DSN.
	 */
	public function getType() : ?string {
		return ($this->_type);
	}
	/**
	 * Return the last SQL error.
	 * @return	string	The last error.
	 */
	public function getError() : string {
		if (!$this->_enabled)
			return ('');
		$this->connect();
		$errInfo = $this->_db->errorInfo();
		return ($errInfo[2] ?? '');
	}
	/**
	 * Check if the connection to the database is still working.
	 * @return	bool	True if the connection is working.
	 */
	public function ping() : bool {
		if (!$this->_enabled)
			return (true);
		$this->connect();
		try {
			$this->_db->query('DO 1');
		} catch (\PDOException $e) {
			return (false);
		}
		return (true);
	}
	/**
	 * Escape a character string.
	 * @param	mixed	$str	The string to escape (false gives '0', null gives an empty string).
	 * @return	string	The escaped string.
	 */
	public function quote(mixed $str) : string {
		if ($str === false)
			return ('\'0\'');
		if ($str === null)
			return ('\'\'');
		if (!$this->_enabled)
			return ("'" . str_replace("'", "\\'", (string)$str) . "'");
		$this->connect();
		$str = $this->_db->quote((string)$str);
		return ($str ?: '');
	}
	/**
	 * Escape a character string. If the input is empty, return a 'NULL' string.
	 * @param	mixed	$str	The string to escape.
	 * @return	string	The escaped string, or 'NULL' if the string is empty.
	 */
	public function quoteNull(mixed $str) : string {
		if (!$str)
			return ('NULL');
		if (!$this->_enabled)
			return ($this->quote($str));
		$this->connect();
		$str = $this->_db->quote((string)$str);
		return ($str ?: '');
	}
	/**
	 * Creates a prepared query.
	 * The buffered requests waiting for execution are executed before each execution of the prepared query.
	 * @param	string	$sql	The SQL request.
	 * @return	\Temma\Datasources\SqlStatement	The statement object.
	 * @throws	\Temma\Exceptions\Database	If an error occurs.
	 */
	public function prepare(string $sql) : \Temma\Datasources\SqlStatement {
		TµLog::log('Temma/Base', 'DEBUG', "SQL prepare: $sql");
		if (!$this->_enabled)
			throw new TµDatabaseException("Unable to prepare a query while the connection is disabled.", TµDatabaseException::QUERY);
		$this->connect();
		try {
			$dbStatement = $this->_db->prepare($sql);
		} catch (\PDOException $pe) {
			TµLog::log('Temma/Base', 'ERROR', 'Database prepare error: ' . $pe->getMessage());
			throw new TµDatabaseException($pe->getMessage(), TµDatabaseException::QUERY);
		}
		if ($dbStatement === false) {
			$errStr = 'Database prepare error: ' . $this->getError();
			TµLog::log('Temma/Base', 'ERROR', $errStr);
			throw new TµDatabaseException($errStr, TµDatabaseException::QUERY);
		}
		return (new \Temma\Datasources\SqlStatement($this, $dbStatement));
	}
	/**
	 * Executes a SQL request without fetching data.
	 * @param	string	$sql		The SQL request.
	 * @param	bool	$buffered	(optional) Set to true for buffered request.
	 *					Buffered requests are not executed until a non-buffered request (or a
	 *					prepared query, see prepare()) is executed, or until startTransaction() or
	 *					commit() is called (rollback() removes them); the buffered requests are then
	 *					executed first (FIFO ordering, see execBufferedRequests()).
	 *					A request with parameters is never buffered. (default value: false)
	 * @param	array	$parameters	(optional) Array of parameters.
	 * @return	int	The number of modified lines, or 0 if the request is buffered.
	 * @throws	\Temma\Exceptions\Database	If something went wrong.
	 * @throws	\PDOException	If the server returns an error (SQL error, connection lost during a transaction: see the
	 *				class documentation).
	 */
	public function exec(string $sql, bool $buffered=false, ?array $parameters=null) : int {
		TµLog::log('Temma/Base', 'DEBUG', "SQL query: $sql");
		if (!$this->_enabled)
			return (0);
		// a buffered request (without parameters) is added to the list, it is not processed for now
		if ($buffered && !$parameters) {
			$this->_bufferedRequests[] = $sql;
			return (0);
		}
		// process the buffered requests, then the request (on error, the request is not put in the list of buffered
		// requests: the caller receives an exception, so the request must not be executed later)
		$this->execBufferedRequests();
		return ($this->_pdoCall(function(\PDO $db) use ($sql, $parameters) {
			if (!$parameters) {
				$lineCount = $db->exec($sql);
				if ($lineCount === false) {
					$errStr = 'Database request error: ' . $this->getError();
					TµLog::log('Temma/Base', 'ERROR', $errStr);
					throw new TµDatabaseException($errStr, TµDatabaseException::QUERY);
				}
				return ($lineCount);
			}
			$statement = $this->_prepareStatement($db, $sql);
			if (!$statement->execute($parameters)) {
				$err = $statement->errorCode();
				throw new TµDatabaseException($err, TµDatabaseException::QUERY);
			}
			return ($statement->rowCount());
		}));
	}
	/**
	 * Execute an SQL request and fetch one line of data.
	 * @param	string	$sql		The SQL request.
	 * @param	?string	$valueField	(optional) Name of the field whose value will be returned.
	 * @param	?array	$parameters	(optional) Array of parameters.
	 * @return	mixed	An associative array which contains the line of data (empty array if no line was found).
	 *			If a field name was given, the value of this field (null if no line was found or if the field doesn't exist).
	 * @throws	\Temma\Exceptions\Database	If something went wrong.
	 * @throws	\PDOException	If the server returns an error (SQL error, connection lost during a transaction: see the
	 *				class documentation).
	 */
	public function queryOne(string $sql, ?string $valueField=null, ?array $parameters=null) : mixed {
		TµLog::log('Temma/Base', 'DEBUG', "SQL query: $sql");
		if (!$this->_enabled)
			return ($valueField ? null : []);
		$this->connect();
		// execute waiting buffered requests
		$this->execBufferedRequests();
		// execute the query and fetch the line
		$line = $this->_pdoCall(function(\PDO $db) use ($sql, $parameters) {
			$result = $this->_executeQuery($db, $sql, $parameters);
			return ($result->fetch(\PDO::FETCH_ASSOC));
		});
		$line = is_array($line) ? $line : [];
		if ($valueField)
			return ($line[$valueField] ?? null);
		return ($line);
	}
	/**
	 * Execute an SQL request and fetch all lines of returned data.
	 * @param	string	$sql		The SQL request.
	 * @param	?string	$keyField	(optional) Name of the field that must be used as the key for each record.
	 * @param	?string	$valueField	(optional) Name of the field that will be used as value for each record.
	 * @param	?array	$parameters	(optional) Array of parameters.
	 * @return	array	An array of associative arrays, or an array of values.
	 * @throws	\Temma\Exceptions\Database	If something went wrong.
	 * @throws	\PDOException	If the server returns an error (SQL error, connection lost during a transaction: see the
	 *				class documentation).
	 */
	public function queryAll(string $sql, ?string $keyField=null, ?string $valueField=null, ?array $parameters=null) : array {
		TµLog::log('Temma/Base', 'DEBUG', "SQL query: $sql");
		if (!$this->_enabled)
			return ([]);
		$this->connect();
		// execute waiting buffered requests
		$this->execBufferedRequests();
		// execute the query and fetch the lines
		$lines = $this->_pdoCall(function(\PDO $db) use ($sql, $parameters) {
			$result = $this->_executeQuery($db, $sql, $parameters);
			return ($result->fetchAll(\PDO::FETCH_ASSOC));
		});
		if ($keyField || $valueField)
			$lines = array_column($lines, $valueField, $keyField);
		return ($lines);
	}
	/**
	 * Returns the primary key of the last inserted element.
	 * @return	int	The primary key.
	 * @throws	\Temma\Exceptions\Database	If something went wrong.
	 */
	public function lastInsertId() : int {
		if (!$this->_enabled)
			return (0);
		// PostgreSQL: PDO::lastInsertId() needs a sequence name, use LASTVAL() instead
		if ($this->_type == 'pgsql') {
			try {
				return ((int)$this->queryOne('SELECT LASTVAL() AS id', 'id'));
			} catch (\Exception $e) {
				return (0);
			}
		}
		$this->connect();
		return ((int)$this->_db->lastInsertId());
	}
	/**
	 * Execute all waiting buffered requests, in the order they were added.
	 * Each request is removed from the list just before its execution: if a request fails, it is not executed again
	 * later (it may have been executed by the server, if the connection was lost during its execution), but the
	 * following requests stay in the list and are executed at the next call. If no connection is open yet and the
	 * connection can't be opened, all the requests stay in the list (if a connection was already opened and the server
	 * can't be reached, the first request is removed from the list). If a request fails during a transaction,
	 * all the requests of the list are removed (they belong to the failed transaction).
	 * @return	int	The number of modified lines of the last buffered request.
	 * @throws	\Temma\Exceptions\Database	If something went wrong.
	 * @throws	\PDOException	If the server returns an error (SQL error, connection lost during a transaction: see the
	 *				class documentation).
	 */
	public function execBufferedRequests() : int {
		$lineCount = 0;
		while ($this->_bufferedRequests) {
			// the connection is opened before the request is taken out of the list
			$this->connect();
			$inTransaction = $this->inTransaction();
			$request = array_shift($this->_bufferedRequests);
			try {
				$lineCount = $this->_pdoCall(fn(\PDO $db) => $db->exec($request));
				if ($lineCount === false) {
					$errStr = 'Database request error: ' . $this->getError();
					TµLog::log('Temma/Base', 'ERROR', $errStr);
					throw new TµDatabaseException($errStr, TµDatabaseException::QUERY);
				}
			} catch (\Throwable $t) {
				// during a transaction, the following requests belong to the failed transaction: they are removed
				if ($inTransaction)
					$this->_bufferedRequests = [];
				throw $t;
			}
		}
		return ($lineCount);
	}
	/**
	 * Remove all waiting buffered requests, without executing them.
	 * @return	int	The number of removed requests.
	 */
	public function clearBufferedRequests() : int {
		$count = count($this->_bufferedRequests);
		$this->_bufferedRequests = [];
		return ($count);
	}

	/* ********** ARRAY-LIKE REQUESTS ********** */
	/**
	 * Return the number of elements. Expired data are not counted.
	 * @param	?string	$pattern	(optional) Prefix to match. Null to count all elements.
	 * @return	int	The number of elements.
	 */
	public function count(?string $pattern=null) : int {
		if (!$this->_enabled)
			return (0);
		$sql = "SELECT COUNT(*) AS cnt
		        FROM TemmaData
		        WHERE " . $this->_getNotExpiredCondition();
		if ($pattern !== null)
			$sql .= " AND " . $this->_getPrefixCondition($pattern);
		$res = $this->queryOne($sql);
		return ((int)$res['cnt']);
	}

	/* ********** STANDARD REQUESTS ********** */
	/**
	 * Tell if a key exists in database.
	 * @param	string $key	Key to check.
	 * @return	bool	True if the key exists (and is not expired).
	 */
	public function isSet(string $key) : bool {
		if (!$this->_enabled)
			return (false);
		$sql = "SELECT COUNT(*) AS cnt
		        FROM TemmaData
		        WHERE " . $this->_getKeyField() . " = " . $this->quote($key) . "
		          AND " . $this->_getNotExpiredCondition();
		$res = $this->queryOne($sql);
		return ($res['cnt'] != 0);
	}
	/**
	 * Remove a key.
	 * @param	string	$key	The key to remove.
	 */
	public function remove(string $key) : void {
		if (!$this->_enabled)
			return;
		$sql = "DELETE FROM TemmaData
		        WHERE " . $this->_getKeyField() . " = " . $this->quote($key);
		$this->exec($sql);
	}
	/**
	 * Multiple remove.
	 * @param	array	$keys	List of keys to remove.
	 */
	public function mRemove(array $keys) : void {
		if (!$this->_enabled || !$keys)
			return;
		array_walk($keys, function(&$value, $key) {
			$value = $this->quote($value);
		});
		$sql = "DELETE FROM TemmaData
		        WHERE " . $this->_getKeyField() . " IN (" . implode(', ', $keys) . ")";
		$this->exec($sql);
	}
	/**
	 * Remove all keys starting with a given prefix.
	 * @param	string	$prefix	The key prefix.
	 */
	public function clear(string $prefix) : void {
		if (!$this->_enabled)
			return;
		$sql = "DELETE FROM TemmaData
		        WHERE " . $this->_getPrefixCondition($prefix);
		$this->exec($sql);
	}
	/**
	 * Remove all data.
	 */
	public function flush() : void {
		if (!$this->_enabled)
			return;
		// SQLite doesn't support TRUNCATE
		$sql = $this->_isSqlite() ? 'DELETE FROM TemmaData' : 'TRUNCATE TABLE TemmaData';
		$this->exec($sql);
	}
	/**
	 * Remove the expired data.
	 * Expired data are never returned by the reading methods, and this method is called automatically from time to
	 * time when data are written. It may be called explicitly (in a scheduled task, for example) to keep the table
	 * small without depending on the writings.
	 * @return	int	The number of removed data. 0 if the data source is disabled.
	 */
	public function purge() : int {
		if (!$this->_enabled)
			return (0);
		$sql = "DELETE FROM TemmaData
		        WHERE expiration IS NOT NULL
		          AND expiration <= " . time();
		return ($this->exec($sql));
	}

	/* ********** RAW REQUESTS ********** */
	/**
	 * Return a list of keys that start with a prefix. Expired data are not returned.
	 * @param	string			$prefix		The prefix to match.
	 * @param	bool			$getValues	(optional) True to fetch the associated values. False by default.
	 * @param	null|bool|string|array	$sort		(optional) Sort criteria:
	 *							- null: natural order (default).
	 *							- true: keys in descending order.
	 *							- false: random order.
	 *							- string/array: sort by column. Allowed fields: 'key' and 'data'.
	 * @param	int			$offset		(optional) Number of items to skip. 0 by default.
	 * @param	int			$limit		(optional) Maximum number of items to return. 0 means no limit.
	 * @return	array	List of keys, or associative array of key-value pairs.
	 * @throws	\Temma\Exceptions\Database	If $sort references an unsupported field.
	 */
	public function find(string $prefix, bool $getValues=false, null|bool|string|array $sort=null, int $offset=0, int $limit=0) : array {
		if (!$this->_enabled)
			return ([]);
		$keyField = $this->_getKeyField();
		$sql = "SELECT $keyField";
		if ($getValues)
			$sql .= ", data";
		$sql .= " FROM TemmaData
		         WHERE " . $this->_getPrefixCondition($prefix) . "
		           AND " . $this->_getNotExpiredCondition();
		if ($sort === true)
			$sql .= " ORDER BY $keyField DESC";
		else if ($sort === false)
			$sql .= ($this->_type == 'mysql') ? ' ORDER BY RAND()' : ' ORDER BY RANDOM()';
		else if (is_string($sort) || is_array($sort)) {
			$criteria = $this->_normalizeSort($sort);
			$parts = [];
			foreach ($criteria as [$field, $direction]) {
				if ($field !== 'key' && $field !== 'data')
					throw new \Temma\Exceptions\Database("Unsupported sort field '$field' for Sql datasource (allowed: key, data).", \Temma\Exceptions\Database::FUNDAMENTAL);
				$parts[] = (($field == 'key') ? $keyField : 'data') . ' ' . mb_strtoupper($direction);
			}
			if ($parts)
				$sql .= ' ORDER BY ' . implode(', ', $parts);
		}
		if ($limit > 0)
			$sql .= " LIMIT $limit OFFSET $offset";
		else if ($offset > 0)
			$sql .= " LIMIT " . PHP_INT_MAX . " OFFSET $offset";
		$data = $this->queryAll($sql);
		$result = [];
		foreach ($data as $line) {
			if ($getValues)
				$result[$line['key']] = $line['data'];
			else
				$result[] = $line['key'];
		}
		return ($result);
	}
	/**
	 * Get the value associated to a key in database. The raw value is returned (not JSON-decoded).
	 * @param	string	$key			Key to fetch.
	 * @param	mixed	$defaultOrCallback	(optional) Default scalar value or function called if the data is not found.
	 *						If scalar: the value is returned.
	 *						If callback: the value returned by the function (a string) is stored as is in the
	 *						database, and returned.
	 * @param	mixed	$options		(optional) Lifetime (in seconds, or associative array with an "expiration" key)
	 *						used to store the data returned by the callback.
	 * @return	?string	The data fetched from the database, or null.
	 * @throws	\Temma\Exceptions\Database	If the default value or the value returned by the callback is not a string.
	 * @throws	\Exception	If an error occured.
	 */
	public function read(string $key, mixed $defaultOrCallback=null, mixed $options=null) : ?string {
		// fetch the data
		if ($this->_enabled) {
			$sql = "SELECT data
			        FROM TemmaData
			        WHERE " . $this->_getKeyField() . " = " . $this->quote($key) . "
			          AND " . $this->_getNotExpiredCondition();
			$res = $this->queryOne($sql);
			if (isset($res['data']))
				return ($res['data']);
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
		$quotedKeys = [];
		foreach ($keys as $key)
			$quotedKeys[] = $this->quote($key);
		$keyField = $this->_getKeyField();
		$sql = "SELECT $keyField, data
		        FROM TemmaData
		        WHERE $keyField IN (" . implode(', ', $quotedKeys) . ")
		          AND " . $this->_getNotExpiredCondition();
		$data = $this->queryAll($sql);
		$result = array_fill_keys($keys, null);
		foreach ($data as $line)
			$result[$line['key']] = $line['data'];
		return ($result);
	}
	/**
	 * Add or update a key in database, with a raw value (not JSON-encoded).
	 * @param	string	$key		Key to add or update.
	 * @param	mixed	$data		(optional) Data value (a string or a number, converted to string).
	 *					The data is deleted if the value is not given or if it is null.
	 * @param	mixed	$options	(optional) Lifetime of the data, in seconds, or associative array with an
	 *					"expiration" key. No lifetime by default.
	 * @return	bool	True, or false if the data source is disabled.
	 * @throws	\Temma\Exceptions\Database	If the database type doesn't support the key-value mode, or if the value
	 *						is not null, a string or a number.
	 * @throws	\Exception	If an error occured.
	 */
	public function write(string $key, mixed $data=null, mixed $options=null) : bool {
		if (!$this->_enabled)
			return (false);
		$data = self::_toRawValue($data);
		// remove key
		if ($data === null) {
			$this->remove($key);
			return (true);
		}
		// create or update key
		$this->exec($this->_getUpsertRequest([$key => $data], $options));
		$this->_purgeSometimes();
		return (true);
	}
	/**
	 * Multiple write, with raw values (not JSON-encoded).
	 * Keys with a null value are removed (and not counted). Numbers are converted to strings; other
	 * non-string values (arrays, objects, booleans) are skipped and not counted.
	 * @param	array	$data		Associative array with keys and their associated values.
	 * @param	mixed	$options	(optional) Lifetime of the data, in seconds, or associative array with an
	 *					"expiration" key. No lifetime by default.
	 * @return	int	The number of set data.
	 * @throws	\Temma\Exceptions\Database	If the database type doesn't support the key-value mode.
	 */
	public function mWrite(array $data, mixed $options=null) : int {
		if (!$this->_enabled)
			return (0);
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
		if (!$data)
			return (0);
		// create or update the keys (the number of lines given by exec() counts updated lines twice)
		$this->exec($this->_getUpsertRequest($data, $options));
		$this->_purgeSometimes();
		return (count($data));
	}

	/* ********** PRIVATE METHODS ********** */
	/**
	 * Execute a function which uses the PDO connection (opened if needed), and manage the loss of the connection to the
	 * server: outside of a transaction, a new connection is opened and the function is executed again (once); inside a
	 * transaction, the exception is thrown and the connection is kept, so the next requests fail too (instead of being
	 * executed outside of the lost transaction) until rollback() is called.
	 * @param	callable	$function	Function which receives the PDO object as parameter.
	 * @return	mixed	The value returned by the function.
	 * @throws	\PDOException	If an error occurred.
	 * @throws	\Temma\Exceptions\Database	If the function threw it, or if the reconnection failed.
	 */
	private function _pdoCall(callable $function) : mixed {
		$this->connect();
		$inTransaction = $this->_db->inTransaction();
		try {
			return ($function($this->_db));
		} catch (\PDOException $pe) {
			if (!self::_isConnectionLost($pe))
				throw $pe;
			if ($inTransaction) {
				TµLog::log('Temma/Base', 'WARN', 'Connection to the database lost during a transaction: ' . $pe->getMessage());
				throw $pe;
			}
			TµLog::log('Temma/Base', 'WARN', 'Connection to the database lost, reconnection: ' . $pe->getMessage());
			$this->reconnect();
			return ($function($this->_db));
		}
	}
	/**
	 * Prepare a request.
	 * @param	\PDO	$db	The PDO connection.
	 * @param	string	$sql	The SQL request.
	 * @return	\PDOStatement	The prepared statement.
	 * @throws	\Temma\Exceptions\Database	If the request can't be prepared.
	 * @throws	\PDOException	If the connection to the server was lost.
	 */
	private function _prepareStatement(\PDO $db, string $sql) : \PDOStatement {
		try {
			$statement = $db->prepare($sql);
		} catch (\PDOException $pe) {
			if (self::_isConnectionLost($pe))
				throw $pe;
			TµLog::log('Temma/Base', 'ERROR', 'Database prepare error: ' . $pe->getMessage());
			throw new TµDatabaseException($pe->getMessage(), TµDatabaseException::QUERY);
		}
		if ($statement === false) {
			$errStr = 'Database prepare error: ' . $this->getError();
			TµLog::log('Temma/Base', 'ERROR', $errStr);
			throw new TµDatabaseException($errStr, TµDatabaseException::QUERY);
		}
		return ($statement);
	}
	/**
	 * Execute a query (directly, or prepared if it has parameters).
	 * @param	\PDO	$db		The PDO connection.
	 * @param	string	$sql		The SQL request.
	 * @param	?array	$parameters	Parameters of the request.
	 * @return	\PDOStatement	The statement, whose results can be fetched.
	 * @throws	\Temma\Exceptions\Database	If something went wrong.
	 * @throws	\PDOException	If an error occurred during the execution.
	 */
	private function _executeQuery(\PDO $db, string $sql, ?array $parameters) : \PDOStatement {
		if (!$parameters) {
			$result = $db->query($sql);
			if ($result === false) {
				$errStr = 'Database request error: ' . $this->getError();
				TµLog::log('Temma/Base', 'ERROR', $errStr);
				throw new TµDatabaseException($errStr, TµDatabaseException::QUERY);
			}
			return ($result);
		}
		$result = $this->_prepareStatement($db, $sql);
		if (!$result->execute($parameters)) {
			$err = $result->errorCode();
			throw new TµDatabaseException($err, TµDatabaseException::QUERY);
		}
		return ($result);
	}
	/**
	 * Tell if the database is SQLite.
	 * @return	bool	True for SQLite.
	 */
	private function _isSqlite() : bool {
		return ($this->_type == 'sqlite' || $this->_type == 'sqlite2');
	}
	/**
	 * Returns the quoted name of the 'key' column of the TemmaData table ('key' is a reserved word in MySQL).
	 * @return	string	The quoted column name.
	 */
	private function _getKeyField() : string {
		return (($this->_type == 'mysql') ? '`key`' : '"key"');
	}
	/**
	 * Returns the SQL condition matching the keys starting with a prefix.
	 * The '%' and '_' characters of the prefix are not used as wildcards.
	 * @param	string	$prefix	The prefix.
	 * @return	string	The SQL condition.
	 */
	private function _getPrefixCondition(string $prefix) : string {
		$keyField = $this->_getKeyField();
		// SQLite: LIKE is case-insensitive, so the beginning of the key is compared
		if ($this->_isSqlite())
			return ("SUBSTR($keyField, 1, " . mb_strlen($prefix) . ") = " . $this->quote($prefix));
		$pattern = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix) . '%';
		return ("$keyField LIKE " . $this->quote($pattern) . " ESCAPE '!'");
	}
	/**
	 * Returns the SQL condition matching the data of the TemmaData table which are not expired.
	 * @return	string	The SQL condition.
	 */
	private function _getNotExpiredCondition() : string {
		return ('(expiration IS NULL OR expiration > ' . time() . ')');
	}
	/**
	 * Remove the expired data of the TemmaData table, on average once every PURGE_FREQUENCY calls.
	 * Called when data are written, so the table doesn't keep the expired data forever.
	 */
	private function _purgeSometimes() : void {
		if (random_int(1, self::PURGE_FREQUENCY) == 1)
			$this->purge();
	}
	/**
	 * Returns the request which creates or updates keys in the TemmaData table.
	 * @param	array	$data		Associative array with keys and their associated values (not null).
	 * @param	mixed	$options	(optional) Lifetime of the data, in seconds, or associative array with an
	 *					"expiration" key. The data have no lifetime if it is not given.
	 * @return	string	The SQL request.
	 * @throws	\Temma\Exceptions\Database	If the database type doesn't support the key-value mode.
	 */
	private function _getUpsertRequest(array $data, mixed $options=null) : string {
		$keyField = $this->_getKeyField();
		// expiration date (Unix timestamp), or NULL for data without lifetime
		$lifetime = self::_getExpirationOption($options);
		$expiration = ($lifetime > 0) ? (string)(time() + $lifetime) : 'NULL';
		$values = [];
		foreach ($data as $key => $value)
			$values[] = '(' . $this->quote($key) . ', ' . $this->quote($value) . ", $expiration)";
		$sql = "INSERT INTO TemmaData ($keyField, data, expiration)
		        VALUES " . implode(', ', $values);
		// MySQL/MariaDB (the "AS alias" syntax replacing VALUES() is not supported by MariaDB)
		if ($this->_type == 'mysql') {
			if (count($data) == 1)
				return ("$sql ON DUPLICATE KEY UPDATE data = " . $this->quote(reset($data)) . ", expiration = $expiration");
			return ("$sql ON DUPLICATE KEY UPDATE data = VALUES(data), expiration = VALUES(expiration)");
		}
		// PostgreSQL and SQLite (3.24+)
		if ($this->_type == 'pgsql' || $this->_isSqlite())
			return ("$sql ON CONFLICT ($keyField) DO UPDATE SET data = EXCLUDED.data, expiration = EXCLUDED.expiration");
		throw new \Temma\Exceptions\Database("The key-value mode is not supported with the '{$this->_type}' database type.", \Temma\Exceptions\Database::FUNDAMENTAL);
	}

	/* ********** PRIVATE STATIC METHODS ********** */
	/**
	 * Tell if an exception was raised because the connection to the server was lost (MySQL).
	 * @param	\PDOException	$exception	The exception.
	 * @return	bool	True if the connection was lost.
	 */
	static private function _isConnectionLost(\PDOException $exception) : bool {
		return (in_array($exception->errorInfo[1] ?? null, [self::MYSQL_SERVER_GONE, self::MYSQL_SERVER_LOST], true));
	}
}

