#!/usr/bin/php
<?php

/**
 * DAO validation script:
 * - default table name derived from the controller class name (not from the URL anymore);
 * - support of the 'source' parameter of _loadDao();
 * - cache of the DAO created by _loadDao() (no warning when there is no 'cache' data source);
 * - SQL identifiers escaping (database, table, fields) in Dao and Criteria, and quoted table name;
 * - SQL generation adapted to the database engine (MySQL, PostgreSQL, SQLite);
 * - SQL DSN parsing (including SQLite DSNs, which contain a file path);
 * - Sql::transaction(): commit, rollback on an exception (not propagated), rollback on a PHP error (propagated);
 * - a non-buffered request which can't be executed because the connection failed is not kept for later; the buffered
 *   requests stay in the list if the connection can't be opened; a failed buffered request is not executed again, the
 *   following ones are executed at the next call (but removed if the failure happens during a transaction);
 *   startTransaction() and commit() execute the buffered requests first, rollback() removes them (if a transaction is
 *   in progress), clearBufferedRequests() removes them;
 * - loss of the connection to a MySQL server (if its DSN is given in the TEMMA_TEST_MYSQL environment variable):
 *   new connection and request executed again, except inside a transaction;
 * - safe mode of Dao::create() with null values, with a list of fields which are not in the data, and with renamed
 *   fields (SQLite, and MySQL if its DSN is given);
 * - prepared statements (queryOne() with and without field name, exec(), queryAll() with key and value fields); the
 *   buffered requests waiting for execution are executed before the prepared query (also in a transaction).
 * Uses a fake SQL data source which records the generated queries instead of executing them.
 */

require_once(__DIR__ . '/../lib/Temma/Base/Autoload.php');

use \Temma\Base\Loader as TµLoader;
use \Temma\Utils\Ansi as TµAnsi;

\Temma\Base\Autoload::autoload(__DIR__ . '/../lib');
\Temma\Base\Log::disable();

/* ********** FAKE SQL DATA SOURCE ********** */
class FakeSql extends \Temma\Datasources\Sql {
	/** Received SQL queries. */
	public array $queries = [];
	/** Result to be returned by queryOne(). */
	public mixed $nextResult = null;

	public function __construct(string $type='mysqli') {
		parent::__construct($type, null, null, 'localhost', null, 'testbase');
	}
	public function quote(mixed $str) : string {
		if (is_null($str))
			return ('NULL');
		return ("'" . addslashes((string)$str) . "'");
	}
	public function exec(string $sql, bool $buffered=false, ?array $parameters=null) : int {
		$this->queries[] = $sql;
		return (1);
	}
	public function queryOne(string $sql, ?string $valueField=null, ?array $parameters=null) : mixed {
		$this->queries[] = $sql;
		$res = $this->nextResult ?? ['nb' => 0];
		return ($valueField ? ($res[$valueField] ?? null) : $res);
	}
	public function queryAll(string $sql, ?string $keyField=null, ?string $valueField=null, ?array $parameters=null) : array {
		$this->queries[] = $sql;
		return ([]);
	}
	public function lastInsertId() : int {
		return (42);
	}
	public function lastQuery() : string {
		return (end($this->queries) ?: '');
	}
}

/* ********** TEST CONTROLLERS ********** */
class TestUser extends \Temma\Web\Controller {
	protected $_temmaAutoDao = true;
	public function getDao() : \Temma\Dao\Dao {
		return ($this->_dao);
	}
}
class ArticleController extends \Temma\Web\Controller {
	protected $_temmaAutoDao = true;
	public function getDao() : \Temma\Dao\Dao {
		return ($this->_dao);
	}
}
class TestExplicit extends \Temma\Web\Controller {
	protected $_temmaAutoDao = ['table' => 'explicit'];
	public function getDao() : \Temma\Dao\Dao {
		return ($this->_dao);
	}
}
class TestSource extends \Temma\Web\Controller {
	protected $_temmaAutoDao = ['source' => 'other'];
	public function getDao() : \Temma\Dao\Dao {
		return ($this->_dao);
	}
}
// namespaced controller
eval('namespace Blog;
      class Post extends \Temma\Web\Controller {
	protected $_temmaAutoDao = true;
	public function getDao() : \Temma\Dao\Dao {
		return ($this->_dao);
	}
}');

/* ********** TEST HARNESS ********** */
$count = 0;
$failed = 0;
function check(string $label, bool $ok) : void {
	global $count, $failed;
	$count++;
	if (!$ok)
		$failed++;
	print(TµAnsi::faint(sprintf('%02d', $count)) . ' ' .
	      TµAnsi::color(($ok ? 'green' : 'red'), ($ok ? 'OK' : 'KO')) . ' ' .
	      "$label\n");
}

/**
 * Check the safe mode of Dao::create() with null values and with a list of fields which are not in the data, on a table
 * with the fields id, name and email.
 * @param	\Temma\Dao\Dao	$dao	The DAO.
 * @return	array	List of booleans (one per case).
 */
function safeCreateNullChecks(\Temma\Dao\Dao $dao) : array {
	$id = $dao->create(['name' => 'Carol', 'email' => 'carol@x.com']);
	$results = [];
	// list of fields: a null value sets the field to NULL
	$dao->create(['id' => $id, 'name' => 'Caroline', 'email' => null], ['name', 'email']);
	$line = $dao->get($id);
	$results[] = ($line['name'] === 'Caroline') && ($line['email'] === null);
	// name of a field: a null value sets the field to NULL
	$dao->update($id, ['email' => 'carol@x.com']);
	$dao->create(['id' => $id, 'name' => 'Ignored', 'email' => null], 'email');
	$line = $dao->get($id);
	$results[] = ($line['name'] === 'Caroline') && ($line['email'] === null);
	// list of fields which are not in the data, and empty list: no error, the record is left unchanged (the returned
	// value is not checked: MySQL gives 0 when the record is not modified)
	try {
		$dao->create(['id' => $id, 'name' => 'Ignored'], ['email']);
		$dao->create(['id' => $id, 'name' => 'Ignored'], []);
		$results[] = ($dao->get($id)['name'] === 'Caroline');
	} catch (\Throwable $e) {
		$results[] = false;
	}
	// new record created with a list of fields which are not in the data
	$newId = null;
	try {
		$newId = $dao->create(['name' => 'Dave'], ['email']);
		$results[] = ($newId > $id) && ($dao->get($newId)['name'] === 'Dave');
	} catch (\Throwable $e) {
		$results[] = false;
	}
	// the created records are removed
	$dao->remove($id);
	if ($newId)
		$dao->remove($newId);
	return ($results);
}
/**
 * Check the safe mode of Dao::create() with renamed fields (name and list of fields given with their aliases, name of
 * a field without alias), on a table with the fields id, name and email.
 * @param	\Temma\Datasources\Sql	$db	The database connection.
 * @param	string			$table	The table name.
 * @return	array	List of booleans (one per case).
 */
function safeCreateAliasChecks(\Temma\Datasources\Sql $db, string $table) : array {
	$dao = new \Temma\Dao\Dao($db, null, $table, 'id', null, ['id', 'name' => 'userName', 'email' => 'userEmail']);
	$id = $dao->create(['userName' => 'Erin', 'userEmail' => 'erin@x.com']);
	$results = [];
	// name of a field given with its alias, the field is in the data
	try {
		$dao->create(['id' => $id, 'userName' => 'Ignored', 'userEmail' => 'erin@y.com'], 'userEmail');
		$line = $dao->get($id);
		$results[] = ($line['userName'] === 'Erin') && ($line['userEmail'] === 'erin@y.com');
	} catch (\Throwable $e) {
		$results[] = false;
	}
	// name of a field given with its alias, the field is not in the data: the record is left unchanged
	try {
		$dao->create(['id' => $id, 'userName' => 'Ignored'], 'userEmail');
		$line = $dao->get($id);
		$results[] = ($line['userName'] === 'Erin') && ($line['userEmail'] === 'erin@y.com');
	} catch (\Throwable $e) {
		$results[] = false;
	}
	// list of fields given with their aliases
	try {
		$dao->create(['id' => $id, 'userName' => 'Erina', 'userEmail' => null], ['userName', 'userEmail']);
		$line = $dao->get($id);
		$results[] = ($line['userName'] === 'Erina') && ($line['userEmail'] === null);
	} catch (\Throwable $e) {
		$results[] = false;
	}
	// name of a field without alias (declared in the list of fields with an integer key): the record is left unchanged
	try {
		$dao->create(['id' => $id, 'userName' => 'Ignored'], 'id');
		$results[] = ($dao->get($id)['userName'] === 'Erina');
	} catch (\Throwable $e) {
		$results[] = false;
	}
	// the created record is removed
	$dao->remove($id);
	return ($results);
}

/* ********** DEFAULT TABLE NAME ********** */
print(TµAnsi::bold("Default table name\n"));
$db = new FakeSql();
$loader = new TµLoader([
	'dataSources' => ['db' => $db],
	'response'    => new \Temma\Web\Response(),
]);
// simple class name
$ctrl = new TestUser($loader);
check("class TestUser => table 'testUser'", $ctrl->getDao()->getTableName() === 'testUser');
// the table name doesn't depend on the CONTROLLER template variable (URL)
$executor = new \Temma\Web\Controller($loader);
$executor['CONTROLLER'] = 'weird-url-name';
$ctrl = new TestUser($loader);
check("independent from the URL (CONTROLLER variable ignored)", $ctrl->getDao()->getTableName() === 'testUser');
// namespace removed
$ctrl = new \Blog\Post($loader);
check("class \\Blog\\Post => table 'post'", $ctrl->getDao()->getTableName() === 'post');
// controllers' suffix removed ('controllersSuffix' configuration)
$appPath = sys_get_temp_dir() . '/temma-dao-test-' . getmypid();
mkdir("$appPath/etc", 0755, true);
register_shutdown_function(function() use ($appPath) {
	exec('rm -rf ' . escapeshellarg($appPath));
});
file_put_contents("$appPath/etc/temma.php", "<?php return ['application' => ['controllersSuffix' => 'Controller']];");
$config = new \Temma\Web\Config($appPath);
$config->readConfigurationFile();
$loaderSuffix = new TµLoader([
	'dataSources' => ['db' => $db],
	'response'    => new \Temma\Web\Response(),
	'config'      => $config,
]);
$ctrl = new ArticleController($loaderSuffix);
check("class ArticleController + suffix => table 'article'", $ctrl->getDao()->getTableName() === 'article');
// explicit table name takes precedence
$ctrl = new TestExplicit($loader);
check("explicit 'table' parameter takes precedence", $ctrl->getDao()->getTableName() === 'explicit');
// 'source' parameter honored
$db2 = new FakeSql();
$loaderSources = new TµLoader([
	'dataSources' => ['db' => $db, 'other' => $db2],
	'response'    => new \Temma\Web\Response(),
]);
$ctrl = new TestSource($loaderSources);
check("'source' parameter honored", $ctrl->getDao()->getDataBase() === $db2);

/* ********** DAO CACHE ********** */
print(TµAnsi::bold("DAO cache\n"));
// record the warnings
$warnings = [];
\Temma\Base\Log::addCallback(function($traceId, $text, $priority, $class) use (&$warnings) {
	if ($priority == 'WARN')
		$warnings[] = $text;
});
// no 'cache' data source
$ctrl = new TestUser($loader);
check("no 'cache' data source: DAO without cache", $ctrl->getDao()->getCache() === null);
check("no 'cache' data source: no warning", !array_filter($warnings, fn($w) => str_contains($w, "'cache'")));
\Temma\Base\Log::disable();
// 'cache' data source (added to the loader by the framework)
$cache = new class extends \Temma\Base\Datasource {};
$loaderCache = new TµLoader([
	'dataSources' => ['db' => $db, 'cache' => $cache],
	'cache'       => $cache,
	'response'    => new \Temma\Web\Response(),
]);
$ctrl = new TestUser($loaderCache);
check("'cache' data source used by the DAO", $ctrl->getDao()->getCache() === $cache);

/* ********** SQL IDENTIFIERS ESCAPING ********** */
print(TµAnsi::bold("SQL identifiers escaping\n"));
$dao = new \Temma\Dao\Dao($db, null, 'user');
$evil = new \Temma\Dao\Dao($db, null, 'us`er', 'i`d', 'ba`se');
// count
$dao->count();
check('count: backquoted table', str_contains($db->lastQuery(), 'FROM `user`'));
$evil->count();
check('count: escaped database and table', str_contains($db->lastQuery(), 'FROM `ba``se`.`us``er`'));
// quoted table name
check('getQuotedTableName(): quoted table name, prefixed with the quoted database name',
      ($dao->getQuotedTableName() === '`user`') && ($evil->getQuotedTableName() === '`ba``se`.`us``er`') &&
      ((new \Temma\Dao\Dao($db, null, 'myTable', 'id', 'myBase'))->getQuotedTableName() === '`myBase`.`myTable`'));
// injection through the table name neutralized
$inject = new \Temma\Dao\Dao($db, null, 'user` WHERE 1 -- ');
$inject->count();
check('count: injection through the table name neutralized', str_contains($db->lastQuery(), 'FROM `user`` WHERE 1 -- `'));
// get
$db->nextResult = ['id' => 3];
$evil->get(3);
check('get: escaped primary key', str_contains($db->lastQuery(), "WHERE `i``d` = '3'"));
$db->nextResult = null;
// create
$id = $dao->create(['na`me' => 'bob']);
check('create: backquoted INSERT INTO', str_starts_with($db->lastQuery(), 'INSERT INTO `user` ('));
check('create: escaped field', str_contains($db->lastQuery(), "(`na``me`) VALUES ('bob')"));
check('create: lastInsertId returned', $id === 42);
$evil->create(['a' => 1]);
check('create: escaped database and table', str_starts_with($db->lastQuery(), 'INSERT INTO `ba``se`.`us``er` ('));
// safe-mode create
$dao->create(['name' => 'bob'], 'counter');
check('safe create: escaped LAST_INSERT_ID', str_contains($db->lastQuery(), "`id` = LAST_INSERT_ID(`id`)"));
check('safe create: absent field kept (`counter` = `counter`)', str_contains($db->lastQuery(), '`counter` = `counter`'));
$dao->create(['name' => 'bob', 'n`b' => 3], ['n`b']);
check('safe create: escaped fields list', str_contains($db->lastQuery(), "ON DUPLICATE KEY UPDATE") && str_contains($db->lastQuery(), "`n``b` = '3'"));
$dao->create(['name' => 'bob'], 12);
check('safe create: primary key kept (`id` = `id`)', str_contains($db->lastQuery(), '`id` = `id`'));
// update
$dao->update(5, ['fi`eld' => 'v']);
check('update: escaped field', str_contains($db->lastQuery(), "`fi``eld` = 'v'"));
check('update: escaped primary key', str_contains($db->lastQuery(), "WHERE `id` = '5'"));
$dao->update(5, ['flag' => true, 'x' => null]);
check('update: backquoted boolean and NULL', str_contains($db->lastQuery(), '`flag` = TRUE') && str_contains($db->lastQuery(), '`x` = NULL'));
// remove
$evil->remove(7);
check('remove: escaped identifiers', str_contains($db->lastQuery(), "DELETE FROM `ba``se`.`us``er` WHERE `i``d` = '7'"));
// sort
$dao->search(null, 'na`me');
check('search: escaped sort field', str_contains($db->lastQuery(), 'ORDER BY `na``me`'));
$dao->search(null, '-age');
check('search: escaped descending sort', str_contains($db->lastQuery(), 'ORDER BY `age` DESC'));
$dao->search(null, ['age' => 'desc', 'name']);
check('search: escaped multiple sort', str_contains($db->lastQuery(), 'ORDER BY `age` DESC, `name` ASC'));
$dao->search(null, true);
check('search: escaped primary key sort', str_contains($db->lastQuery(), 'ORDER BY `id` DESC'));
// criteria
$dao->search(['na`me' => 'x']);
check('search: escaped criteria field', str_contains($db->lastQuery(), "WHERE `na``me` = 'x'"));
$crit = $dao->criteria()->equal('em`ail', 'a@b.c');
$dao->search($crit);
check('criteria: escaped field', str_contains($db->lastQuery(), "WHERE `em``ail` = 'a@b.c'"));
// fields list
$daoFields = new \Temma\Dao\Dao($db, null, 'user', 'id', null, ['first_name' => 'firstName', 'age']);
$daoFields->search();
check('fields: escaped aliases', str_contains($db->lastQuery(), 'SELECT `first_name` AS `firstName`, `age` FROM `user`'));
$daoFields->update(null, ['age' => 3], sort: '-firstName', limit: 1);
check('fields: real field name in the sort string of an update', str_contains($db->lastQuery(), 'ORDER BY `first_name` DESC  LIMIT 1'));
$daoFields->search(null, 'firstName');
check('fields: real field name in the sort string of a search', str_contains($db->lastQuery(), 'ORDER BY `first_name`'));

/* ********** SQL DSN PARSING ********** */
print(TµAnsi::bold("SQL DSN parsing\n"));
$reflection = new ReflectionClass(\Temma\Datasources\Sql::class);
$typeProperty = $reflection->getProperty('_type');
$baseProperty = $reflection->getProperty('_base');
$sql = \Temma\Datasources\Sql::factory('sqlite:/tmp/test.sq3');
check("factory('sqlite:/absolute/path')", $typeProperty->getValue($sql) === 'sqlite' && $baseProperty->getValue($sql) === '/tmp/test.sq3');
$sql = \Temma\Datasources\Sql::factory('sqlite:data/test.sq3');
check("factory('sqlite:relative/path')", $baseProperty->getValue($sql) === 'data/test.sq3');
$sql = \Temma\Datasources\Sql::factory('sqlite::memory:');
check("factory('sqlite::memory:')", $baseProperty->getValue($sql) === ':memory:');
$sql = \Temma\Datasources\Sql::factory('sqlite2:/tmp/test.sq3');
check("factory('sqlite2:...')", $typeProperty->getValue($sql) === 'sqlite2');
$sql = \Temma\Base\Datasource::factory('sqlite:/tmp/test.sq3');
check('Datasource::factory() routes SQLite DSNs', $sql instanceof \Temma\Datasources\Sql);
$sql = \Temma\Datasources\Sql::factory('mysql://user:pwd@localhost/mybase');
check('classic DSN still parsed', $typeProperty->getValue($sql) === 'mysql' && $baseProperty->getValue($sql) === 'mybase');

/* ********** POSTGRESQL AND SQLITE DIALECTS ********** */
print(TµAnsi::bold("PostgreSQL and SQLite dialects\n"));
check("Sql::getType()", $db->getType() === 'mysql' && (new FakeSql('pgsql'))->getType() === 'pgsql');
// PostgreSQL
$pgDb = new FakeSql('pgsql');
$pgEvil = new \Temma\Dao\Dao($pgDb, null, 'us"er', 'id', 'ba"se');
$pgEvil->count();
check('pgsql: escaped double-quoted identifiers', str_contains($pgDb->lastQuery(), 'FROM "ba""se"."us""er"'));
$pg = new \Temma\Dao\Dao($pgDb, null, 'user');
$pgDb->nextResult = ['id' => 7];
$newId = $pg->create(['name' => 'bob']);
check('pgsql: INSERT ... RETURNING', str_contains($pgDb->lastQuery(), 'INSERT INTO "user" ("name") VALUES (\'bob\') RETURNING "id"'));
check('pgsql: id fetched from RETURNING', $newId === 7);
$pg->create(['name' => 'bob'], 'counter');
check('pgsql: ON CONFLICT upsert, absent field kept', str_contains($pgDb->lastQuery(), 'ON CONFLICT ("id") DO UPDATE SET "counter" = "user"."counter" RETURNING "id"'));
$pg->create(['name' => 'bob'], 12);
check('pgsql: no-op upsert', str_contains($pgDb->lastQuery(), 'DO UPDATE SET "id" = "user"."id"'));
$pgDb->nextResult = null;
$pg->search(null, false);
check('pgsql: RANDOM()', str_contains($pgDb->lastQuery(), 'ORDER BY RANDOM()'));
$pg->search(null, null, 5, 10);
check('pgsql: LIMIT ... OFFSET', str_contains($pgDb->lastQuery(), 'LIMIT 10 OFFSET 5'));
$pg->search(null, null, 5);
check('pgsql: bare OFFSET', str_ends_with($pgDb->lastQuery(), 'OFFSET 5') && !str_contains($pgDb->lastQuery(), 'LIMIT'));
try {
	$pg->update(3, ['a' => 'b'], null, 10);
	check('pgsql: update with limit => exception', false);
} catch (\Temma\Exceptions\Dao $e) {
	check('pgsql: update with limit => exception', true);
}
$pgDb->nextResult = ['cnt' => 1];
check('pgsql: tableExists using information_schema', $pg->tableExists() && str_contains($pgDb->lastQuery(), 'current_schema()'));
$pgDb->nextResult = ['dbname' => 'testbase'];
check('pgsql: getDatabaseName using current_database()', $pg->getDatabaseName() === 'testbase' && str_contains($pgDb->lastQuery(), 'current_database()'));
$pgDb->nextResult = null;
// SQLite
$slDb = new FakeSql('sqlite');
$sl = new \Temma\Dao\Dao($slDb, null, 'user');
$sl->count();
check('sqlite: backquotes kept', str_contains($slDb->lastQuery(), 'FROM `user`'));
$slId = $sl->create(['name' => 'bob']);
check('sqlite: simple INSERT without RETURNING', str_ends_with($slDb->lastQuery(), "VALUES ('bob')") && $slId === 42);
$slDb->nextResult = ['id' => 9];
$slId = $sl->create(['name' => 'bob'], true);
check('sqlite: ON CONFLICT upsert + RETURNING', str_contains($slDb->lastQuery(), "ON CONFLICT (`id`) DO UPDATE SET `name` = 'bob' RETURNING `id`") && $slId === 9);
$slDb->nextResult = null;
$sl->search(null, false);
check('sqlite: RANDOM()', str_contains($slDb->lastQuery(), 'ORDER BY RANDOM()'));
$sl->search(null, null, 5);
check('sqlite: LIMIT -1 OFFSET', str_contains($slDb->lastQuery(), 'LIMIT -1 OFFSET 5'));
$slDb->nextResult = ['cnt' => 1];
check('sqlite: tableExists using sqlite_master', $sl->tableExists() && str_contains($slDb->lastQuery(), 'sqlite_master'));
$slDb->nextResult = null;
check("sqlite: getDatabaseName => 'main'", $sl->getDatabaseName() === 'main');
$sl2 = new \Temma\Dao\Dao(new FakeSql('sqlite2'), null, 'user');
check("sqlite2: treated as sqlite", str_contains((function($d) { $d->search(null, false); return ($d->getDataBase()->lastQuery()); })($sl2), 'RANDOM()'));
// back to MySQL: offset without limit
$dao->search(null, null, 5);
check('mysql: bare offset => huge LIMIT', str_contains($db->lastQuery(), 'LIMIT 18446744073709551615 OFFSET 5'));
// Sql::lastInsertId() on PostgreSQL (LASTVAL), without overriding lastInsertId()
class FakePgRaw extends \Temma\Datasources\Sql {
	public array $queries = [];
	public function __construct() {
		parent::__construct('pgsql', null, null, 'localhost', null, 'testbase');
	}
	public function queryOne(string $sql, ?string $valueField=null, ?array $parameters=null) : mixed {
		$this->queries[] = $sql;
		return (33);
	}
}
$raw = new FakePgRaw();
check('Sql::lastInsertId on pgsql using LASTVAL()', $raw->lastInsertId() === 33 && str_contains((string)end($raw->queries), 'LASTVAL()'));

/* ********** SQLITE INTEGRATION ********** */
// these tests execute the generated SQL against a real SQLite database
if (!extension_loaded('pdo_sqlite'))
	print(TµAnsi::bold("SQLite integration (skipped: no pdo_sqlite extension)\n"));
else {
	print(TµAnsi::bold("SQLite integration\n"));
	$dbFile = "$appPath/test.sq3";
	$sqlite = \Temma\Datasources\Sql::factory("sqlite:$dbFile");
	$sqlite->exec('CREATE TABLE `user` (
			`id`    INTEGER PRIMARY KEY AUTOINCREMENT,
			`name`  TEXT,
			`email` TEXT,
			`age`   INTEGER
		)');
	check('connection through a SQLite DSN', is_file($dbFile));
	$dao = new \Temma\Dao\Dao($sqlite, null, 'user');
	check('tableExists() on an existing table', $dao->tableExists());
	check('tableExists() on a missing table', !$dao->tableExists('nosuchtable'));
	check("getDatabaseName() => 'main'", $dao->getDatabaseName() === 'main');
	// create
	$id1 = $dao->create(['name' => 'Alice', 'email' => 'alice@x.com', 'age' => 30]);
	$id2 = $dao->create(['name' => 'Bob', 'email' => 'bob@x.com', 'age' => 20]);
	check('create() returns the new primary key', $id1 === 1 && $id2 === 2);
	// get
	$user = $dao->get($id1);
	check('get() by primary key', ($user['name'] ?? null) === 'Alice' && (int)($user['age'] ?? 0) === 30);
	// count
	check('count() without criteria', $dao->count() === 2);
	check('count() with criteria', $dao->count(['name' => 'Bob']) === 1);
	// search with criteria and sort
	$users = $dao->search(null, 'age');
	check('search() with ascending sort', array_keys($users) === [2, 1]);
	$users = $dao->search(null, '-age');
	check('search() with descending sort', array_keys($users) === [1, 2]);
	$users = $dao->search($dao->criteria()->greaterThan('age', 25));
	check('search() with a criteria', count($users) === 1 && isset($users[1]));
	// limit and offset
	$users = $dao->search(null, 'age', 1, 1);
	check('search() with limit and offset', array_keys($users) === [1]);
	$users = $dao->search(null, 'age', 1);
	check('search() with a bare offset', array_keys($users) === [1]);
	// random sort
	$users = $dao->search(null, false);
	check('search() with random sort (RANDOM())', count($users) === 2);
	// fields aliasing
	$daoAlias = new \Temma\Dao\Dao($sqlite, null, 'user', 'id', null, ['id' => 'id', 'name' => 'userName']);
	$user = $daoAlias->get(1);
	check('search() with aliased fields', ($user['userName'] ?? null) === 'Alice');
	// update
	$nbr = $dao->update($id2, ['age' => 21, 'name' => 'Bobby']);
	check('update() returns the number of modified records', $nbr === 1);
	check('update() really updated the record', (int)$dao->get($id2)['age'] === 21);
	// update with sort/limit is not supported outside MySQL
	try {
		$dao->update($id2, ['age' => 22], null, 1);
		check('update() with a limit throws an exception', false);
	} catch (\Temma\Exceptions\Dao $e) {
		check('update() with a limit throws an exception', true);
	}
	// safe-mode create (upsert): the conflicting record is updated, not duplicated
	$id3 = $dao->create(['id' => $id1, 'name' => 'Alicia', 'age' => 31], true);
	check('safe create() returns the primary key (RETURNING)', $id3 === $id1);
	check('safe create() updated the record', $dao->get($id1)['name'] === 'Alicia');
	check('safe create() did not duplicate the record', $dao->count() === 2);
	// safe-mode create keeping the former value of a field
	$dao->create(['id' => $id1, 'name' => 'Ignored'], 'email');
	check('safe create() keeps the former value of an absent field', $dao->get($id1)['email'] === 'alice@x.com');
	check('safe create(): a null value sets the field to NULL (list or name of a field), a list without given field leaves the record unchanged',
	      safeCreateNullChecks($dao) === [true, true, true, true]);
	check('safe create() with renamed fields (name or list of fields)', safeCreateAliasChecks($sqlite, 'user') === [true, true, true, true]);
	// remove
	check('remove() returns the number of deleted records', $dao->remove($id2) === 1);
	check('remove() really deleted the record', $dao->count() === 1);
	$dao->remove();
	check('remove() without criteria empties the table', $dao->count() === 0);
	// a failed query must not stay in the buffered requests list and poison the connection
	$dao->create(['id' => 10, 'name' => 'Ten']);
	try {
		$dao->create(['id' => 10, 'name' => 'Duplicate']);
		check('a duplicate primary key is rejected', false);
	} catch (\Throwable $e) {
		check('a duplicate primary key is rejected', true);
	}
	try {
		$dao->create(['id' => 11, 'name' => 'Eleven']);
		check('a failed write doesn\'t poison the next write', true);
	} catch (\Throwable $e) {
		check('a failed write doesn\'t poison the next write', false);
	}
	try {
		check('a failed write doesn\'t poison the next read', $dao->count() === 2);
	} catch (\Throwable $e) {
		check('a failed write doesn\'t poison the next read', false);
	}
	// transaction(): committed, rolled back without propagation on an exception, rolled back and propagated on a PHP error
	$db = $sqlite;
	$db->transaction(function($db) {
		$db->exec("INSERT INTO user (id, name) VALUES (20, 'Twenty')");
	});
	check('transaction() commits when the function ends normally', ($dao->count() === 3) && !$db->inTransaction());
	$db->transaction(function($db) {
		$db->exec("INSERT INTO user (id, name) VALUES (21, 'TwentyOne')");
		throw new \Exception('Failure');
	});
	check('transaction() rolls back on an exception, without propagating it', ($dao->count() === 3) && !$db->inTransaction());
	try {
		$db->transaction(function($db) {
			$db->exec("INSERT INTO user (id, name) VALUES (22, 'TwentyTwo')");
			strlen([]);
		});
		$propagated = false;
	} catch (\TypeError $e) {
		$propagated = true;
	}
	check('transaction() rolls back on a PHP error, and propagates it', $propagated && ($dao->count() === 3) && !$db->inTransaction());
	// connection lost inside the function (the transaction is lost): no exception from the rollback
	try {
		$db->transaction(function($db) {
			$db->disconnect();
			throw new \Exception('Connection lost');
		});
		$lostOk = !$db->inTransaction() && ($dao->count() === 3);
	} catch (\Throwable $e) {
		$lostOk = false;
	}
	check('transaction() whose connection was lost in the function: no exception, the next request works', $lostOk);
}

/* ********** MYSQL SAFE-MODE CREATE AND CONNECTION LOSS ********** */
// MySQL database given in the TEMMA_TEST_MYSQL environment variable (e.g. "mysql://user:password@localhost/test_db")
if (!getenv('TEMMA_TEST_MYSQL')) {
	print(TµAnsi::bold("MySQL safe-mode create and connection loss (skipped: no TEMMA_TEST_MYSQL environment variable)\n"));
} else {
	print(TµAnsi::bold("MySQL safe-mode create and connection loss\n"));
	$mysql = \Temma\Datasources\Sql::factory(getenv('TEMMA_TEST_MYSQL'));
	// safe mode of create() (ON DUPLICATE KEY UPDATE)
	$mysql->exec('DROP TABLE IF EXISTS temma_test_upsert');
	$mysql->exec('CREATE TABLE temma_test_upsert (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50), email VARCHAR(50))');
	try {
		check('MySQL safe create(): a null value sets the field to NULL (list or name of a field), a list without given field leaves the record unchanged',
		      safeCreateNullChecks(new \Temma\Dao\Dao($mysql, null, 'temma_test_upsert')) === [true, true, true, true]);
		check('MySQL safe create() with renamed fields (name or list of fields)', safeCreateAliasChecks($mysql, 'temma_test_upsert') === [true, true, true, true]);
	} finally {
		$mysql->exec('DROP TABLE temma_test_upsert');
	}
	$killer = \Temma\Datasources\Sql::factory(getenv('TEMMA_TEST_MYSQL'));
	// closes the connection of the data source (as the server does after its "wait_timeout")
	$killConnection = function() use ($mysql, $killer) : int {
		$id = (int)$mysql->queryOne('SELECT CONNECTION_ID() AS id', 'id');
		$killer->exec("KILL $id");
		usleep(100000);
		return ($id);
	};
	$oldId = $killConnection();
	try {
		$newId = (int)$mysql->queryOne('SELECT CONNECTION_ID() AS id', 'id');
		check('queryOne() after a connection loss: new connection, the request is executed', ($newId > 0) && ($newId !== $oldId));
	} catch (\Throwable $e) {
		check('queryOne() after a connection loss: new connection, the request is executed', false);
	}
	$killConnection();
	try {
		check('queryAll() and exec() with parameters after a connection loss', ($mysql->queryAll('SELECT 1 AS a', null, 'a') === [1]) &&
		      ($killConnection() > 0) && ($mysql->exec('DO ?', false, [1]) === 0));
	} catch (\Throwable $e) {
		check('queryAll() and exec() with parameters after a connection loss', false);
	}
	$killConnection();
	try {
		$mysql->exec('DO 1');
		$mysql->startTransaction();
		$mysql->rollback();
		check('exec() and startTransaction() after a connection loss', true);
	} catch (\Throwable $e) {
		check('exec() and startTransaction() after a connection loss', false);
	}
	// inside a transaction: the request is not executed again, the next requests fail until rollback()
	$mysql->startTransaction();
	$killConnection();
	try {
		$mysql->exec('DO 1');
		$lost = false;
	} catch (\PDOException $e) {
		$lost = true;
	}
	try {
		$mysql->queryOne('SELECT 1 AS a', 'a');
		$nextFailed = false;
	} catch (\PDOException $e) {
		$nextFailed = true;
	}
	try {
		$mysql->rollback();
		$next = (int)$mysql->queryOne('SELECT 1 AS a', 'a');
	} catch (\Throwable $e) {
		$next = 0;
	}
	check('connection loss inside a transaction: exception, the next requests fail until rollback(), then a new connection',
	      $lost && $nextFailed && !$mysql->inTransaction() && ($next === 1));
	// transaction() whose connection is lost inside the function: no exception
	$mysql->exec('CREATE TEMPORARY TABLE IF NOT EXISTS lost_tx (id INT)');
	try {
		$mysql->transaction(function($db) use ($killConnection) {
			$killConnection();
			try {
				$db->exec('INSERT INTO lost_tx VALUES (1)');
			} catch (\PDOException $e) {
			}
			$db->exec('DO 2');
		});
		$txOk = true;
	} catch (\Throwable $e) {
		$txOk = false;
	}
	check('transaction() with a connection loss inside the function: no exception', $txOk && !$mysql->inTransaction());
	// connection lost after the last request of the function: the commit fails, the transaction is rolled back, the
	// exception is thrown, and the next requests work
	try {
		$mysql->transaction(function($db) use ($killConnection) {
			$killConnection();
		});
		$commitThrown = false;
	} catch (\PDOException $e) {
		$commitThrown = true;
	}
	try {
		$afterCommit = (int)$mysql->queryOne('SELECT 1 AS a', 'a');
		$mysql->transaction(fn($db) => $db->exec('DO 3'));
		$afterOk = ($afterCommit === 1) && !$mysql->inTransaction();
	} catch (\Throwable $e) {
		$afterOk = false;
	}
	check('transaction() whose commit fails (connection lost): exception, then the connection is usable again', $commitThrown && $afterOk);
	// buffered request of a transaction lost with the connection: rollback() removes it (the connection identifier is
	// read before, as any non-buffered request executes the buffered ones)
	$mysql->startTransaction();
	$id = (int)$mysql->queryOne('SELECT CONNECTION_ID() AS id', 'id');
	$mysql->exec('DO 4', true);
	$killer->exec("KILL $id");
	usleep(100000);
	$mysql->rollback();
	$lostBuffer = (new \ReflectionProperty($mysql, '_bufferedRequests'))->getValue($mysql);
	check('rollback() after a connection loss in a transaction: the buffered requests are removed',
	      ($lostBuffer === []) && !$mysql->inTransaction());
}

/* ********** BUFFERED REQUESTS AND CONNECTION FAILURE ********** */
print("\n" . TµAnsi::bold("Buffered requests and connection failure\n"));
// (MySQL server unreachable: Unix socket which doesn't exist)
$unreachable = \Temma\Datasources\Sql::factory('mysql://user:password@localhost/mydb#' . sys_get_temp_dir() . '/temma-no-mysql-' . getmypid() . '.sock');
$bufferedRequests = new \ReflectionProperty($unreachable, '_bufferedRequests');
try {
	$unreachable->exec("INSERT INTO t (v) VALUES ('x')");
	$connectionFailed = false;
} catch (\Temma\Exceptions\Database $e) {
	$connectionFailed = true;
}
check("non-buffered request with an unreachable server: an exception is thrown, the request is not kept for later",
      $connectionFailed && ($bufferedRequests->getValue($unreachable) === []));
$unreachable->exec("INSERT INTO t (v) VALUES ('y')", true);
check("buffered request: kept without connection", $bufferedRequests->getValue($unreachable) === ["INSERT INTO t (v) VALUES ('y')"]);
try {
	$unreachable->execBufferedRequests();
	$connectionFailed = false;
} catch (\Temma\Exceptions\Database $e) {
	$connectionFailed = true;
}
check("buffered requests with an unreachable server: an exception is thrown, the requests stay in the list",
      $connectionFailed && ($bufferedRequests->getValue($unreachable) === ["INSERT INTO t (v) VALUES ('y')"]));
// SQL error on a buffered request: it is not executed again, the following ones stay in the list
$sqliteBuffer = \Temma\Datasources\Sql::factory('sqlite::memory:');
$sqliteBuffer->exec('CREATE TABLE t (v INTEGER)');
$sqliteBuffer->exec('INSERT INTO t (v) VALUES (1)', true);
$sqliteBuffer->exec('INSERT INTO unknown_table (v) VALUES (2)', true);
$sqliteBuffer->exec('INSERT INTO t (v) VALUES (3)', true);
try {
	$sqliteBuffer->exec('INSERT INTO t (v) VALUES (4)');
	$sqlError = false;
} catch (\Exception $e) {
	$sqlError = true;
}
$remaining = $bufferedRequests->getValue($sqliteBuffer);
$sqliteBuffer->exec('INSERT INTO t (v) VALUES (5)');
$values = array_column($sqliteBuffer->queryAll('SELECT v FROM t ORDER BY v'), 'v');
check("SQL error on a buffered request: the failed request and the current request are not kept, the following ones are executed later",
      $sqlError && ($remaining === ['INSERT INTO t (v) VALUES (3)']) && (array_map('intval', $values) === [1, 3, 5]));
// buffered requests and transactions
$sqliteTx = \Temma\Datasources\Sql::factory('sqlite::memory:');
$sqliteTx->exec('CREATE TABLE t (v INTEGER UNIQUE)');
$sqliteTx->exec('INSERT INTO t (v) VALUES (1)');
$sqliteTx->transaction(function($db) {
	$db->exec('INSERT INTO t (v) VALUES (1)', true);
	$db->exec('INSERT INTO t (v) VALUES (2)', true);
	$db->exec('INSERT INTO t (v) VALUES (10)', true);
	$db->exec('INSERT INTO t (v) VALUES (3)');
});
$sqliteTx->exec('INSERT INTO t (v) VALUES (4)');
$values = array_map('intval', array_column($sqliteTx->queryAll('SELECT v FROM t ORDER BY v'), 'v'));
check("buffered request failing during a transaction: the following ones are not executed outside of the transaction",
      ($values === [1, 4]) && ($bufferedRequests->getValue($sqliteTx) === []));
$sqliteTx->startTransaction();
$sqliteTx->exec('INSERT INTO t (v) VALUES (5)', true);
$sqliteTx->rollback();
$sqliteTx->exec('INSERT INTO t (v) VALUES (6)');
check("rollback(): the buffered requests of the transaction are removed",
      !$sqliteTx->queryOne('SELECT v FROM t WHERE v = 5') && ($bufferedRequests->getValue($sqliteTx) === []));
$sqliteTx->startTransaction();
$sqliteTx->exec('INSERT INTO t (v) VALUES (7)', true);
$sqliteTx->commit();
check("commit(): the buffered requests are executed in the transaction",
      ($bufferedRequests->getValue($sqliteTx) === []) && $sqliteTx->queryOne('SELECT v FROM t WHERE v = 7'));
$sqliteTx->startTransaction();
$sqliteTx->exec('INSERT INTO t (v) VALUES (1)', true);
$sqliteTx->exec('INSERT INTO t (v) VALUES (9)', true);
$sqliteTx->exec('INSERT INTO t (v) VALUES (10)', true);
try {
	$sqliteTx->commit();
	$commitError = false;
} catch (\Exception $e) {
	$commitError = true;
}
check("buffered request failing during a transaction: the following buffered requests are removed",
      $commitError && ($bufferedRequests->getValue($sqliteTx) === []));
$sqliteTx->rollback();
$sqliteTx->exec('INSERT INTO t (v) VALUES (8)', true);
$sqliteTx->startTransaction();
$sqliteTx->rollback();
check("startTransaction(): the buffered requests added before are executed before the transaction",
      (bool)$sqliteTx->queryOne('SELECT v FROM t WHERE v = 8'));
$sqliteTx->exec('INSERT INTO t (v) VALUES (1)', true);
$sqliteTx->exec('INSERT INTO t (v) VALUES (11)', true);
try {
	$sqliteTx->startTransaction();
	$startError = false;
} catch (\Exception $e) {
	$startError = true;
}
try {
	$sqliteTx->rollback();
} catch (\Exception $e) {
}
check("startTransaction() failing on a buffered request: no transaction, rollback() keeps the following buffered requests",
      $startError && !$sqliteTx->inTransaction() && ($bufferedRequests->getValue($sqliteTx) === ['INSERT INTO t (v) VALUES (11)']));
// clearBufferedRequests(): the requests are removed without execution (the request kept by the previous test is
// executed first)
$sqliteTx->execBufferedRequests();
$sqliteTx->exec('INSERT INTO t (v) VALUES (12)', true);
$sqliteTx->exec('INSERT INTO t (v) VALUES (13)', true);
$cleared = $sqliteTx->clearBufferedRequests();
check("clearBufferedRequests(): the buffered requests are removed without execution",
      ($cleared === 2) && ($bufferedRequests->getValue($sqliteTx) === []) && !$sqliteTx->queryOne('SELECT v FROM t WHERE v IN (12, 13)'));
// request with parameters given as buffered request: it is executed at once (not kept in the list)
$sqlite = \Temma\Datasources\Sql::factory('sqlite::memory:');
$sqlite->exec('CREATE TABLE t (v INTEGER)');
$sqlite->exec('INSERT INTO t (v) VALUES (?)', true, [1]);
check("request with parameters given as buffered request: executed at once, with its parameters",
      ($bufferedRequests->getValue($sqlite) === []) && (($sqlite->queryOne('SELECT v FROM t')['v'] ?? null) == 1));
// prepared statements (the PHP warnings are counted)
$warnings = 0;
set_error_handler(function() use (&$warnings) {
	$warnings++;
	return (true);
});
$statement = $sqlite->prepare('SELECT v, v * 2 AS twice FROM t WHERE v = :v');
check("prepared statement: queryOne() returns the line, or the value of a field (null if the line or the field doesn't exist)",
      ($statement->queryOne([':v' => 1]) == ['v' => 1, 'twice' => 2]) && ($statement->queryOne([':v' => 1], 'twice') == 2) &&
      ($statement->queryOne([':v' => 9]) === []) && ($statement->queryOne([':v' => 9], 'twice') === null) &&
      ($statement->queryOne([':v' => 1], 'unknown') === null) && ($warnings === 0));
restore_error_handler();
$inserted = $sqlite->prepare('INSERT INTO t (v) VALUES (?)')->exec([2]);
check("prepared statement: exec() returns the number of modified lines, queryAll() uses the key and value fields",
      ($inserted === 1) && ($sqlite->prepare('SELECT v FROM t WHERE v > ? ORDER BY v')->queryAll([0], null, 'v') == [1, 2]) &&
      ($sqlite->prepare('SELECT v, v * 2 AS twice FROM t WHERE v > ?')->queryAll([0], 'v', 'twice') == [1 => 2, 2 => 4]));
// (buffered requests waiting for execution: executed before the prepared query, in the order of the calls)
$sqlite->exec('INSERT INTO t (v) VALUES (3)', true);
$countBefore = $sqlite->prepare('SELECT COUNT(*) AS nb FROM t WHERE v = ?')->queryOne([3], 'nb');
$sqlite->exec('DELETE FROM t WHERE v = 3', true);
$updated = $sqlite->prepare('UPDATE t SET v = 30 WHERE v = ?')->exec([3]);
$sqlite->exec('INSERT INTO t (v) VALUES (4)', true);
$all = $sqlite->prepare('SELECT v FROM t ORDER BY v')->queryAll(null, null, 'v');
check("prepared statement: the buffered requests waiting for execution are executed first",
      ($countBefore == 1) && ($updated === 0) && ($all == [1, 2, 4]) && ($bufferedRequests->getValue($sqlite) === []));
// (in a transaction: the buffered request is executed in the transaction, and rolled back with it)
$sqlite->startTransaction();
$sqlite->exec('INSERT INTO t (v) VALUES (5)', true);
$inTransaction = $sqlite->prepare('SELECT COUNT(*) AS nb FROM t WHERE v = ?')->queryOne([5], 'nb');
$sqlite->rollback();
$afterRollback = $sqlite->prepare('SELECT COUNT(*) AS nb FROM t WHERE v = ?')->queryOne([5], 'nb');
check("prepared statement in a transaction: the buffered requests are executed in the transaction", ($inTransaction == 1) && ($afterRollback == 0));

/* ********** RESULT ********** */
print(TµAnsi::bold($failed ? "$failed test(s) failed out of $count\n" : "All tests passed ($count)\n"));
exit($failed ? 1 : 0);

