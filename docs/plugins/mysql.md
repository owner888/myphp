# MySQL

`MyPHP\Plugins\Mysql` talks to MySQL, MariaDB, TiDB and ClickHouse's MySQL
interface with MyPHP's own pure-PHP wire protocol — no PDO, no mysqlnd, no
libmysqlclient, and nothing to compile or bundle per platform. The bundled
static PHP carries no PDO at all (SQLite comes from [`Plugins\Sqlite`](sqlite.md)
over FFI), so this is how an app reaches a MySQL-family server: one client and
one code path across all five platforms.

## Connecting and querying

`Mysql::connect()` opens the TCP connection, handshakes, authenticates and
returns a `DB`. A statement waits on the network loop, so inside a running app
call it from a fiber — an event handler or `App::go()` — while a standalone
script may call it from the top level and drives its own loop.

<!-- no-test -->
```php
use MyPHP\Plugins\Mysql\Mysql;

$db = Mysql::connect('127.0.0.1', 3306, 'root', 'secret');
try {
    $rows = $db->query('SELECT id, name FROM users LIMIT 10');
    // $rows->columns = ['id', 'name']; $rows->values = [['1', 'alice'], …]
    foreach ($rows->values as [$id, $name]) {
        echo $id, ': ', $name, "\n";
    }
} finally {
    $db->close();
}
```

### Options (`ConnectOptions`)

`Mysql::connect()` takes a `ConnectOptions`: `tls` (encrypt with TLS, off by
default), `database` (the schema to connect into), `timeout` (seconds each
connect, read and write step may take, 10 by default) and `charset` (the
connection's collation id, 33 = utf8_general_ci (utf8mb3_general_ci), which MySQL, MariaDB, TiDB
and ClickHouse all understand).

<!-- no-test -->
```php
use MyPHP\Plugins\Mysql\{ConnectOptions, Mysql};

$db = Mysql::connect('db.example.com', 3306, 'app', 'secret', new ConnectOptions(
    tls: true,
    database: 'app',
));
```

## Queries, writes and types

- **`$db->query(string $sql): Rows`**: runs a statement and returns
  `$rows->columns` (`list<string>`) and `$rows->values`
  (`list<list<string|null>>`).
- **`$db->execute(string $sql): Result`**: runs a statement that returns no
  result set and returns `$result->affectedRows` and `$result->insertId`, the
  first AUTO_INCREMENT value an INSERT was given.
- **`$db->transaction(fn(DB $tx) => …): mixed`**: runs a function of the
  connection between `BEGIN` and `COMMIT`; anything it throws rolls the batch
  back and is rethrown. Transactions do not nest.

The MySQL text protocol carries every value as bytes, so until column types are
decoded a cell arrives as a `string` or `null` (SQL NULL) — numbers and dates
come as their text. Parameterised statements are not yet supported: build the
SQL, or wait for prepared statements.

## Authentication and TLS

`mysql_native_password` and MySQL 8's `caching_sha2_password` are supported —
its fast path, plaintext over TLS, and the RSA public-key full-authentication
path MySQL uses when TLS is off. With `tls: true` the connection is encrypted;
MySQL ships a self-signed certificate with no subject alternative names, so it
is encrypted against but not verified — the PREFERRED stance the official
clients take by default.

## Errors

A server error throws `MyPHP\Plugins\Mysql\Error`: `getCode()` is the server's
error number (1045 access denied, 1146 no such table, …), `$sqlState` is its
five-character SQL state, and the message is the server's own text. An operation
on a closed connection throws `ErrClosed`.