<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Mysql;

/**
 * A MySQL-protocol error: getCode() is the server's error number (1045 for access
 * denied, 1146 for no such table, …), $sqlState is its five-character SQL state
 * ('28000', '42S02', …), and $message is the server's own text. Errors the protocol
 * raises itself (a malformed packet, an unsupported auth plugin) carry code 0.
 */
final class Error extends \RuntimeException
{
    public function __construct(
        int $code,
        public readonly string $sqlState,
        string $message,
    ) {
        parent::__construct('mysql: ' . $message . ' (code ' . $code . ($sqlState !== '' ? ', SQLSTATE ' . $sqlState : '') . ')', $code);
    }
}