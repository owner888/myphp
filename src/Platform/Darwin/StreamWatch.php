<?php

declare(strict_types=1);

namespace MyPHP\Platform\Darwin;

use FFI;
use FFI\CData;
use MyPHP\Native\Mem;
use MyPHP\Net\StreamScheduler;

/** @internal Dispatch on the main queue only. Each source owns a duplicate until cancellation completes. */
final class StreamWatch
{
    private static ?FFI $api = null;
    private static ?CData $callbacks = null;
    /** @var array<int, array{CData, int}> source and duplicate keyed by fd and direction */
    private static array $sources = [];
    /** @var array<int, int> duplicate => active source key */
    private static array $owners = [];

    private static function api(): FFI
    {
        if (self::$api !== null) {
            return self::$api;
        }
        $c = self::$api = FFI::cdef('
            extern char _dispatch_main_q, _dispatch_source_type_read, _dispatch_source_type_write;
            typedef void (*handler)(void *);
            typedef struct { handler ready, closed; } callbacks;
            void *dispatch_source_create(const void *, uintptr_t, uintptr_t, void *);
            void dispatch_set_context(void *, void *);
            void dispatch_source_set_event_handler_f(void *, handler);
            void dispatch_source_set_cancel_handler_f(void *, handler);
            void dispatch_activate(void *);
            void dispatch_source_cancel(void *);
            void dispatch_release(void *);
            int fcntl(int, int, ...);
            int close(int);
        ');
        self::$callbacks = $c->new('callbacks');
        self::$callbacks->ready = static function ($context): void {
            $key = self::$owners[Mem::addr($context)] ?? null;
            if ($key !== null) {
                StreamScheduler::ready($key >> 1, 1 << ($key & 1));
            }
        };
        self::$callbacks->closed = static function ($context) use ($c): void {
            $c->close(Mem::addr($context));
        };
        return $c;
    }

    public static function watch(int $fd, int $mask): bool
    {
        $c = self::api();
        for ($i = 0; $i < 2; ++$i) {
            $key = 2 * $fd + $i;
            if (!($mask & (1 << $i))) {
                if (isset(self::$sources[$key])) {
                    [$source, $copy] = self::$sources[$key];
                    unset(self::$sources[$key], self::$owners[$copy]);
                    $c->dispatch_source_cancel($source);
                    $c->dispatch_release($source);
                }
            } elseif (!isset(self::$sources[$key])) {
                $copy = $c->fcntl($fd, 67 /* F_DUPFD_CLOEXEC */, 0);
                if ($copy < 0) {
                    return false;
                }
                $source = $c->dispatch_source_create(
                    $i ? FFI::addr($c->_dispatch_source_type_write) : FFI::addr($c->_dispatch_source_type_read),
                    $copy, 0, FFI::addr($c->_dispatch_main_q),
                );
                if ($source === null) {
                    $c->close($copy);
                    return false;
                }
                self::$sources[$key] = [$source, $copy];
                self::$owners[$copy] = $key;
                $c->dispatch_set_context($source, $c->cast('void *', $copy));
                $c->dispatch_source_set_event_handler_f($source, self::$callbacks->ready);
                $c->dispatch_source_set_cancel_handler_f($source, self::$callbacks->closed);
                $c->dispatch_activate($source);
            }
        }
        return true;
    }
}
