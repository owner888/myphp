<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Mysql;

/** How to reach a MySQL-protocol server: {@see Mysql::connect()}'s options. */
final class ConnectOptions
{
    public function __construct(
        /**
         * Encrypt the connection with TLS. MySQL and ClickHouse ship a self-signed
         * certificate with no subject alternative names, so it is encrypted against but
         * not verified — the PREFERRED stance the official clients take by default. Off
         * by default; `caching_sha2_password` then falls back to its RSA public-key path.
         */
        public bool $tls = false,
        /** The schema to connect into, sent as CLIENT_CONNECT_WITH_DB. Empty connects to none. */
        public string $database = '',
        /** Seconds each connect, read and write step may take; 0 waits forever. */
        public float $timeout = 10.0,
        /** The connection's collation id (33 = utf8_general_ci (utf8mb3_general_ci), understood by MySQL, MariaDB, TiDB and ClickHouse alike). */
        public int $charset = 33,
    ) {}
}