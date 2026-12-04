---
name: temma-dao
description: Access databases in a Temma PHP framework project using DAOs (data access objects) and search criteria. Use when reading or writing SQL data, creating a model layer, writing CRUD code, custom DAO classes, search/sort criteria, joins or raw SQL queries in a Temma application.
license: MIT
---

# Temma DAOs (model layer)

Temma provides a generic DAO (`\Temma\Dao\Dao`) for single-table CRUD, extensible into
custom DAO classes for business methods and joins. DAOs use the SQL data source named `db`
declared in `etc/temma.php`, and transparently use the `cache` data source when defined
(see the `temma-datasource` skill for data source declaration).

DAOs generate SQL adapted to the engine of their data source: MySQL, PostgreSQL or SQLite
(other engines are treated as MySQL). Two restrictions outside MySQL: `update()` does not
accept sort/limit parameters (they throw an exception), and the safe mode of `create()`
targets the primary key only (MySQL reacts to any unique key conflict); on SQLite, the
safe mode requires SQLite 3.35+.

## Automatic DAO in a controller

The fastest path: a controller sets `$_temmaAutoDao` and gets a ready-to-use DAO in
`$this->_dao`, bound to the table named after the controller:

```php
class Article extends \Temma\Web\Controller {
	// ask Temma to create the DAO automatically (table "article", primary key "id")
	protected $_temmaAutoDao = true;

	public function show(int $id) {
		$this['article'] = $this->_dao->get($id);
	}
}
```

`$_temmaAutoDao` also accepts the name of a custom DAO class (`'ArticleDao'`) or a
configuration array (`cache` false to disable caching, `base`, `table`, `id` for the
primary key field, `fields` to list/rename fetched fields, `criteria` for a custom
criteria class).

To use several DAOs in one controller, call `$this->_loadDao('\MyApp\UserDao')` (or pass
a configuration array) from `__wakeup()`.

## CRUD methods

```php
$cnt      = $this->_dao->count($criteria);                    // count (criteria optional)
$item     = $this->_dao->get(12);                             // one record by primary key (or first match of a criteria)
$list     = $this->_dao->search($criteria, $sort, $offset, $limit);
$newId    = $this->_dao->create(['title' => 'Hi', 'status' => 'draft']);
$nbrMod   = $this->_dao->update($idOrCriteria, ['status' => 'published']);
$nbrDel   = $this->_dao->remove($idOrCriteria);
```

- `get()` and `search()` return associative arrays (field name → value, renamed if a
  `fields` mapping was configured).
- `create()` returns the new primary key. Its optional second parameter handles
  duplicate keys ("upsert"): `true` updates all given fields, a field name updates that
  field, a list of field names updates those fields (with the values given in the first
  parameter; a null value sets the field to NULL; the record is left unchanged if none
  of them is given).
- `update()` and `remove()` accept a primary key, a criteria, or null (all records; be careful).

## Search criteria

The simplest criteria is an associative array (`['login' => 'Bob']`, combined with AND).
For anything richer, build a `\Temma\Dao\Criteria` with `$this->_dao->criteria()`:

```php
$criteria = $this->_dao->criteria()               // criteria('or') to combine with OR
            ->equal('email', 'tom@tom.com')       // also accepts a list of values
            ->like('title', '%PHP%')
            ->greaterThan('age', 12)
            ->is('free');                         // boolean field is true
$users = $this->_dao->search($criteria);
```

Available methods: `equal()`/`eq()`, `different()`/`ne()`, `like()`, `notLike()`,
`is()`/`has()`, `isNot()`/`hasNot()`, `lessThan()`/`lt()`, `greaterThan()`/`gt()`,
`lessOrEqualTo()`/`le()`, `greaterOrEqualTo()`/`ge()`.

Nested boolean logic uses the `and()` / `or()` methods with a sub-criteria:

```php
// email in list AND (age <= 12 OR age > 24)
$criteria = $this->_dao->criteria()
            ->equal('email', ['john@john.com', 'bob@bob.com'])
            ->and($this->_dao->criteria('or')
                  ->lessOrEqualTo('age', 12)
                  ->greaterThan('age', 24));
```

## Sort criteria

Second parameter of `search()` (and third of `update()`):

```php
$sort = 'birthday';                            // ascending
$sort = '-birthday';                           // descending (leading dash)
$sort = ['birthday', '-points'];               // multiple fields
$sort = ['birthday' => 'asc', 'points' => 'desc'];
$sort = false;                                 // random order
```

## Custom DAO classes

For business methods and configuration, extend `\Temma\Dao\Dao` in a file under the
project's `lib/` directory (file name = class name):

```php
class ArticleDao extends \Temma\Dao\Dao {
	protected $_tableName = 'content';        // optional configuration
	protected $_idField = 'cid';
	protected $_disableCache = true;

	/** Articles written in the last 24 hours. */
	public function getLastArticles() : array {
		$criteria = $this->criteria()->greaterThan('date', date('c', time() - 86400));
		return ($this->search($criteria, '-date'));
	}
}
```

Optional protected attributes: `_tableName`, `_dbName`, `_idField`, `_fields`
(list/renaming of fetched fields), `_disableCache`, `_criteriaObject`.

Custom criteria classes (business-named filters) extend `\Temma\Dao\Criteria`; register
them with the `_criteriaObject` DAO attribute, then chain them like built-in criteria:

```php
class ArticleDaoCriteria extends \Temma\Dao\Criteria {
	public function mostRecent() {
		$this->greaterThan('date', date('c', time() - 86400));
		return ($this);
	}
}
// in the controller: $this->_dao->search($this->_dao->criteria()->mostRecent());
```

## Joins and raw SQL

For joins, skip the DAO abstraction and write SQL in a custom DAO method, using the
underlying connection `$this->_db` (disable the cache in that case):

```php
class ArticleDao extends \Temma\Dao\Dao {
	protected $_disableCache = true;

	public function getArticlesFromEmail(string $email) : array {
		$sql = "SELECT * FROM article
		        INNER JOIN user ON (article.user_id = user.id)
		        WHERE user.email = " . $this->_db->quote($email) . "
		        ORDER BY article.date DESC";
		return ($this->_db->queryAll($sql));
	}
}
```

Key SQL data source methods: `queryAll($sql)` (list of rows), `queryOne($sql)` (single
row or value), `exec($sql)` (write query), `quote($str)` / `quoteNull($str)` (escaping;
ALWAYS quote interpolated values), `prepare($sql)` (prepared statements, `?` or `:name`
placeholders; the statement's `exec($params)`, `queryOne($params, $valueField)` and
`queryAll($params, $keyField, $valueField)` take the parameters first),
`transaction(callable)` (commit at the end of the function; rollback if it throws an
exception, which is not propagated, or raises a PHP error, which is propagated; if the
commit fails, it is rolled back and the exception is thrown, also when a buffered
request of the function still pending at its end fails, as it is executed by the commit)
or `startTransaction()`/`commit()`/`rollback()`, `inTransaction()` (true while a
transaction is in progress), `lastInsertId()`. Buffered requests (`exec($sql, true)`)
are executed before the next non-buffered request (`exec()`, `queryOne()`, `queryAll()`,
execution of a prepared query); the ones pending when `startTransaction()` is called are
executed before the transaction (if one fails, the exception is thrown and no
transaction is started: call `startTransaction()` before the `try` block which calls
`rollback()`); `commit()` executes the pending ones in the transaction; `rollback()`
removes them if a transaction is in progress; if one fails during a transaction, the
following ones are removed. `execBufferedRequests()` executes the pending ones,
`clearBufferedRequests()` removes them without execution (returns their number).

MySQL/MariaDB connection loss (errors 2006 and 2013: server restarted, connection closed
after `wait_timeout`, network failure...): outside of a transaction, a new connection is
opened and the request is executed a second time, once (WARN log); a request interrupted
by the loss of the connection may thus be executed twice. Inside a transaction, the
request is not executed again: the transaction is lost, the `\PDOException` is thrown
(WARN log), and the next requests fail too until `rollback()` is called (they are never
executed outside of the lost transaction); `rollback()` doesn't throw an exception on a
lost connection (it closes the connection, WARN log), so the connection is usable again
after `transaction()`. If the commit fails (e.g. connection lost after the last request
of the function), `transaction()` rolls the transaction back and throws the exception.
The session state (variables, temporary tables, locks) is lost. This applies to `exec()`,
`queryOne()`, `queryAll()`, buffered requests, `startTransaction()`, `commit()`,
`rollback()` (so to DAOs), not to statements returned by `prepare()` (bound to the
connection on which they were prepared).

`$dao->getQuotedTableName()` returns the table name (with the database name if set),
quoted for the database type, to write raw queries on the DAO's table.

## Cache

When a `cache` data source exists, DAO reads are cached and writes invalidate. To bypass
it temporarily (random sorts, read-after-write consistency):

```php
$result = $this->_dao->disableCache()->search();
$this->_dao->enableCache();
```

## Further reading

- https://www.temma.net/en/documentation/model
- https://www.temma.net/en/documentation/model-dao_auto
- https://www.temma.net/en/documentation/model-dao_custom
- https://www.temma.net/en/documentation/datasource-sql
