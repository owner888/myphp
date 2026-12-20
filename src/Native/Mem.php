<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;
use FFI\CData;

/**
 * Raw memory through libc, for buffers whose rows are copied around.
 * PHP's FFI has no pointer arithmetic, so offsets are done on integer
 * addresses and turned back into pointers with a cast.
 */
final class Mem
{
    private static FFI $c;
    private static CData $slot;
    private static CData $slotInt;

    private static function c(): FFI
    {
        if (!isset(self::$c)) {
            // The C library's: the process's own elsewhere, the UCRT on Windows, whose FFI finds no function in the process at large.
            self::$c = FFI::cdef(
                'void* calloc(size_t, size_t); void free(void*);',
                PHP_OS_FAMILY === 'Windows' ? 'ucrtbase.dll' : null,
            );
            self::$slot = self::$c->new('void*[1]');
            self::$slotInt = self::$c->cast('int64_t[1]', self::$slot); // a pointer's bytes (long is 32 bits on Windows)
        }
        return self::$c;
    }

    /** Zeroed bytes; free with free(). */
    public static function alloc(int $bytes): CData
    {
        return self::c()->calloc($bytes, 1);
    }

    public static function free(CData $p): void
    {
        self::c()->free($p);
    }

    /** The integer address a pointer CData holds (of any FFI's); 0 for none (a null pointer, or null as an FFI function returns one). */
    public static function addr(?CData $p): int
    {
        if ($p === null) {
            return 0;
        }
        self::c();
        self::$slot[0] = $p;
        return self::$slotInt[0];
    }

    /** The pointer at integer address $addr, as alloc() gives one: memory another library allocated with malloc, which free() frees. */
    public static function pointer(int $addr): CData
    {
        return self::c()->cast('void*', $addr);
    }

    /** Writes $s at integer address $addr. */
    public static function write(int $addr, string $s): void
    {
        if ($s !== '') {
            FFI::memcpy(self::c()->cast('unsigned char*', $addr), $s, strlen($s));
        }
    }

    /** The $n bytes at integer address $addr. */
    public static function read(int $addr, int $n): string
    {
        return $n > 0 ? FFI::string(self::c()->cast('char*', $addr), $n) : '';
    }

    /** Copies $n bytes between integer addresses. */
    public static function copy(int $dst, int $src, int $n): void
    {
        $c = self::c();
        FFI::memcpy($c->cast('unsigned char*', $dst), $c->cast('unsigned char*', $src), $n);
    }
}
