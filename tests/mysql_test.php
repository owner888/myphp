<?php

// The pure-PHP MySQL wire protocol (Plugins\Mysql) against a real server: the
// handshake and auth, a query's columns and values with SQL NULL, what a write
// did (affected rows, the first insert id), a transaction that commits and one
// that rolls back, and a server error's code and SQL state. It needs a server —
// there is no bundled one — so it runs only when MYPHP_MYSQL_TEST_PORT names one:
//
//   MYPHP_MYSQL_TEST_PORT=3306 MYPHP_MYSQL_TEST_USER=root MYPHP_MYSQL_TEST_PASS=… \
//     MYPHP_MYSQL_TEST_TLS=1 php tests/run.php mysql
//
// MYPHP_MYSQL_TEST_DB, when set, is used as-is; otherwise a scratch database is
// created and dropped. The suite uses standard MySQL DDL and transactions, so
// point it at MySQL, MariaDB or TiDB; ClickHouse's MySQL interface answers the
// connect and SELECT checks but not the rest.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Plugins\Mysql\{ConnectOptions, Error, Mysql};

if ((string) getenv('MYPHP_MYSQL_TEST_PORT') === '') {
    echo "  skipped: mysql: set MYPHP_MYSQL_TEST_PORT to run it against a server\n";

    return;
}

$host = (string) (getenv('MYPHP_MYSQL_TEST_HOST') ?: '127.0.0.1');
$port = (int) getenv('MYPHP_MYSQL_TEST_PORT');
$user = (string) (getenv('MYPHP_MYSQL_TEST_USER') ?: 'root');
$pass = (string) (getenv('MYPHP_MYSQL_TEST_PASS') ?: '');
$tls = getenv('MYPHP_MYSQL_TEST_TLS') === '1';
$fixedDb = (string) getenv('MYPHP_MYSQL_TEST_DB');

(function () use ($host, $port, $user, $pass, $tls, $fixedDb): void {
    $db = Mysql::connect($host, $port, $user, $pass, new ConnectOptions(tls: $tls, database: $fixedDb));
    check($db->serverVersion() !== '', 'the handshake names a server: ' . $db->serverVersion());
    check(!$db->isClosed(), 'the connection is open');

    $one = $db->query('SELECT 1 AS one');
    same(['one'], $one->columns, 'a query reports its column names');
    same([['1']], $one->values, 'and its rows, values as the protocol carries them');

    $scratch = '';
    if ($fixedDb === '') {
        $scratch = 'myphp_mysql_test_' . getmypid();
        $db->execute("DROP DATABASE IF EXISTS `$scratch`");
        $db->execute("CREATE DATABASE `$scratch`");
        $db->execute("USE `$scratch`");
    }

    $db->execute('DROP TABLE IF EXISTS t');
    $db->execute('CREATE TABLE t (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50), val INT, note VARCHAR(50) NULL)');

    $ins = $db->execute("INSERT INTO t (name, val, note) VALUES ('alice', 10, 'hello')");
    same(1, $ins->affectedRows, 'a single INSERT reports one affected row');
    check($ins->insertId >= 1, 'and the id it was given: ' . $ins->insertId);

    $multi = $db->execute("INSERT INTO t (name, val) VALUES ('bob', 20), ('carol', NULL)");
    same(2, $multi->affectedRows, 'a multi-row INSERT counts its rows');

    $rows = $db->query('SELECT id, name, val, note FROM t ORDER BY id');
    same(['id', 'name', 'val', 'note'], $rows->columns, 'every column comes back');
    same(3, count($rows->values), 'three rows');
    same(['1', 'alice', '10', 'hello'], $rows->values[0], 'the first row, in order');
    check($rows->values[1][3] === null, 'a stored SQL NULL reads back as null');
    check($rows->values[2][2] === null, 'a column left out of the INSERT is null');

    $upd = $db->execute("UPDATE t SET val = 99 WHERE name = 'alice'");
    same(1, $upd->affectedRows, 'an UPDATE reports the row it changed');

    $threw = null;
    try {
        $db->transaction(function ($tx) {
            $tx->execute("INSERT INTO t (name, val) VALUES ('dave', 40)");
            throw new \RuntimeException('force a rollback');
        });
    } catch (\RuntimeException $e) {
        $threw = $e;
    }
    check($threw !== null, 'a transaction rethrows what its work threw');
    same('3', $db->query('SELECT COUNT(*) FROM t')->values[0][0], 'the rolled-back row is gone');

    $db->transaction(function ($tx) {
        $tx->execute("INSERT INTO t (name, val) VALUES ('eve', 50)");
    });
    same('4', $db->query('SELECT COUNT(*) FROM t')->values[0][0], 'the committed row stays');

    $err = null;
    try {
        $db->query('SELECT * FROM no_such_table_xyz');
    } catch (Error $e) {
        $err = $e;
    }
    check($err instanceof Error, 'a bad table is an Error');
    check($err !== null && $err->getCode() !== 0, 'it carries the server\'s code: ' . $err?->getCode());
    check($err !== null && $err->sqlState !== '', 'and its SQL state: ' . $err?->sqlState);

    $db->execute('DROP TABLE t');
    if ($scratch !== '') {
        $db->execute("DROP DATABASE `$scratch`");
    }
    $db->close();
    check($db->isClosed(), 'close() closes it');
    $refused = null;
    try {
        $db->query('SELECT 1');
    } catch (\Throwable) {
        $refused = true;
    }
    check($refused !== null, 'a closed connection refuses further statements');
})();