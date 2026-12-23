<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;
use MyPHP\Net\Async\AsyncError;

/** @internal Desktop equivalent of phone_stream_fd(). Opaque Zend handles, no struct layouts. */
final class StreamDescriptor
{
    // main/php_streams.h: PHP_STREAM_AS_FD_FOR_SELECT | PHP_STREAM_CAST_INTERNAL, as in stream_select.
    private const FOR_SELECT = 3 | 0x20000000;
    private const CAST = PHP_VERSION_ID >= 80600 ? 'php_stream_cast' : '_php_stream_cast';

    private static ?FFI $api = null;

    public static function api(): FFI
    {
        $dll = PHP_OS_FAMILY === 'Windows' ? (PHP_ZTS ? 'php8ts.dll' : 'php8.dll') : null;
        return self::$api ??= FFI::cdef('
            void *zend_rebuild_symbol_table(void);
            void *zend_hash_str_find(const void *table, const char *key, size_t length);
            void *zend_fetch_resource2_ex(void *value, const char *name, int type, int persistent_type);
            int php_file_le_stream(void);
            int php_file_le_pstream(void);
            int ' . self::CAST . '(void *stream, int as, void **out, int show_error);
        ', $dll);
    }

    /** @param resource $stream A live stream remains owned by its watcher, including during the cast. */
    public static function get($stream): int
    {
        $api = self::api();
        // FFI cannot pass resources. A dynamic local is a direct zval in this call's symbol table,
        // unlike compiled variables (indirect entries). Never publish it globally or retain its address.
        $key = 'borrowedStream';
        $$key = $stream;
        $value = $api->zend_hash_str_find($api->zend_rebuild_symbol_table(), $key, strlen($key));
        $ptr = $value === null ? null : $api->zend_fetch_resource2_ex(
            $value, null, $api->php_file_le_stream(), $api->php_file_le_pstream(),
        );
        $fd = $api->new(PHP_OS_FAMILY === 'Windows' ? 'intptr_t' : 'int');
        if ($ptr === null || $api->{self::CAST}($ptr, self::FOR_SELECT, $api->cast('void **', FFI::addr($fd)), 0) !== 0) {
            throw new AsyncError('Cannot borrow a selectable PHP stream descriptor');
        }
        return $fd->cdata;
    }
}
