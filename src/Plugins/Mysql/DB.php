<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Mysql;

use Closure;
use Throwable;

/**
 * A connection to a MySQL-protocol server, from {@see Mysql::connect()}. Each
 * statement runs to its end before the next begins; one connection serves one
 * statement at a time. Values come back as strings (the text protocol carries no
 * types until column metadata is decoded), so {@see query()} fills {@see Rows}.
 *
 *     $db = Mysql::connect('127.0.0.1', 3306, 'root', 'secret');
 *     $rows = $db->query('SELECT id, name FROM users LIMIT 10');
 *     foreach ($rows->values as $row) { echo $row[0], "\n"; }
 *     $db->close();
 *
 * Inside a running app, call this from a fiber — an event handler or `App::go` —
 * since a statement waits on the network loop; a standalone script may call it from
 * the top level. Parameterised statements are not yet supported: build the SQL, or
 * use a prepared statement once the plugin grows them.
 */
final class DB
{
    private bool $inTransaction = false;

    /** @internal Mysql::connect() makes it */
    public function __construct(private readonly Connection $conn) {}

    /** Runs a statement and copies its result set. */
    public function query(string $sql): Rows
    {
        [$columns, $values] = $this->conn->query($sql);
        return new Rows($columns, $values);
    }

    /** Runs a statement that returns no result set (INSERT, UPDATE, DELETE, DDL, …). */
    public function execute(string $sql): Result
    {
        return $this->conn->execute($sql);
    }

    /**
     * Runs $work between BEGIN and COMMIT. Any error rolls the batch back and
     * rethrows; $work's return value is returned once COMMIT succeeded. Transactions
     * do not nest on one connection.
     *
     * @template T
     * @param Closure(self): T $work
     * @return T
     */
    public function transaction(Closure $work): mixed
    {
        if ($this->inTransaction) {
            throw new \LogicException('mysql: a transaction is already running on this connection: they do not nest');
        }
        $this->execute('BEGIN');
        $this->inTransaction = true;
        try {
            $out = $work($this);
            $this->execute('COMMIT');
            return $out;
        } catch (Throwable $e) {
            try {
                $this->execute('ROLLBACK');
            } catch (Throwable) {
                // The connection may be gone with the transaction; the original error is the one that matters.
            }
            throw $e;
        } finally {
            $this->inTransaction = false;
        }
    }

    /** Closes the connection. Repeated calls are harmless. */
    public function close(): void
    {
        $this->conn->close();
    }

    /** Whether the connection has been closed. */
    public function isClosed(): bool
    {
        return $this->conn->isClosed();
    }

    /** The server's version string, as its handshake reported it (e.g. "8.4.13", "26.12.9.19-ClickHouse"). */
    public function serverVersion(): string
    {
        return $this->conn->serverVersion();
    }
}