<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Mysql;

use InvalidArgumentException;

/**
 * MySQL, MariaDB, TiDB and ClickHouse's MySQL interface, spoken by MyPHP's own
 * pure-PHP wire protocol — no PDO, no mysqlnd, no libmysqlclient, and nothing to
 * compile or ship per platform. One client covers the whole MySQL family, which
 * the bundled static PHP cannot: it carries no PDO at all (SQLite comes from
 * {@see \MyPHP\Plugins\Sqlite} over FFI).
 *
 *     $db = Mysql::connect('127.0.0.1', 3306, 'root', 'secret');
 *     $rows = $db->query('SELECT version()');
 *     $db->close();
 *
 * Authentication covers `mysql_native_password` and MySQL 8's `caching_sha2_password`
 * — its fast path, plaintext over TLS, and the RSA public-key full-auth path used
 * when TLS is off. Turn {@see ConnectOptions::$tls} on to encrypt; MySQL's
 * self-signed certificate is then encrypted against but not verified, as the
 * official clients do by default.
 *
 * A statement waits on the network loop, so inside a running app call this from a
 * fiber — an event handler or `App::go` — never from the UI thread directly; a
 * standalone script may call it from the top level and drives its own loop.
 */
final class Mysql
{
    /**
     * Connects to a MySQL-protocol server and authenticates, returning the open
     * connection. Throws {@see Error} for a refused login or an unreachable server.
     *
     * @param int $port the server's port, 3306 for MySQL and MariaDB, 9004 for
     *        ClickHouse's MySQL interface
     */
    public static function connect(
        string $host,
        int $port = 3306,
        string $user = '',
        string $password = '',
        ConnectOptions $opts = new ConnectOptions(),
    ): DB {
        if ($host === '' || str_contains($host, "\0")) {
            throw new InvalidArgumentException('mysql: host must be nonempty and without NUL');
        }
        if ($port <= 0 || $port > 65535) {
            throw new InvalidArgumentException('mysql: port must be between 1 and 65535');
        }
        $conn = new Connection($host, $port, $user, $password, $opts);
        $conn->connect();
        return new DB($conn);
    }
}