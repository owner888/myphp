<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;
use MyPHP\MemoryPressure as Level;

/**
 * The system's memory pressure as macOS tells it (a dispatch source of DISPATCH_SOURCE_TYPE_MEMORYPRESSURE on the
 * main queue, which the run loop drains): its handler is PHP on the main thread. Made once, as App::onMemoryPressure's
 * first listener comes.
 *
 * @internal
 */
final class MemoryPressure
{
    /** DISPATCH_MEMORYPRESSURE_NORMAL, _WARN and _CRITICAL. */
    private const NORMAL = 0x1, WARN = 0x2, CRITICAL = 0x4;

    private static mixed $source = null;

    /** The level of dispatch_source_get_data()'s $flags. */
    public static function level(int $flags): Level
    {
        return match (true) {
            ($flags & self::CRITICAL) !== 0 => Level::Critical,
            ($flags & self::WARN) !== 0 => Level::Warning,
            default => Level::Normal,
        };
    }

    /** @param \Closure(Level): void $changed */
    public static function watch(\Closure $changed): void
    {
        if (self::$source !== null) {
            return;
        }
        $c = FFI::cdef('
            void* dispatch_source_create(const void* type, uintptr_t handle, uintptr_t mask, void* queue);
            void dispatch_source_set_event_handler(void* source, void* handler);
            uintptr_t dispatch_source_get_data(void* source);
            void dispatch_resume(void* object);
            extern const char _dispatch_source_type_memorypressure;
            extern char _dispatch_main_q;
        ', '/usr/lib/libSystem.B.dylib');
        $source =
            self::$source = $c->dispatch_source_create(
                FFI::addr($c->_dispatch_source_type_memorypressure),
                0,
                self::NORMAL | self::WARN | self::CRITICAL,
                FFI::addr($c->_dispatch_main_q),
            );
        $c->dispatch_source_set_event_handler($source, ObjC::block(
            '',
            static function () use ($c, $source, $changed): void {
                $changed(self::level((int) $c->dispatch_source_get_data($source)));
            },
            once: false,
        ));
        $c->dispatch_resume($source);
    }
}
