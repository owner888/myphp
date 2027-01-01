<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Mysql;

/**
 * What a statement that returns no result set did: $affectedRows counts the rows
 * INSERT/UPDATE/DELETE touched, and $insertId is the first AUTO_INCREMENT value a
 * multi-row or single-row INSERT was given (0 when the statement set none).
 */
final class Result
{
    public function __construct(
        public readonly int $affectedRows = 0,
        public readonly int $insertId = 0,
    ) {}
}