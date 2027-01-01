<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Mysql;

/** An operation used a closed connection. */
final class ErrClosed extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('mysql: connection is closed');
    }
}