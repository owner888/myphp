<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Mysql;

/**
 * A result set's columns and rows, in order, duplicate column names kept. The
 * MySQL text protocol carries every value as bytes, so until column types are
 * decoded each cell is a string or null (SQL NULL); numbers and dates arrive as
 * their text. {@see DB::query()} fills it.
 */
final class Rows
{
    /** @param list<string> $columns @param list<list<string|null>> $values */
    public function __construct(
        public readonly array $columns = [],
        public readonly array $values = [],
    ) {}
}