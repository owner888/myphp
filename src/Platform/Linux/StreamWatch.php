<?php

declare(strict_types=1);

namespace MyPHP\Platform\Linux;

use FFI\CData;
use MyPHP\Net\StreamScheduler;

/** @internal One GLib source per stream. G_IO_HUP, G_IO_ERR and G_IO_NVAL are always reported. */
final class StreamWatch
{
    private static ?CData $holder = null;
    private static array $sources = [];

    public static function watch(int $fd, int $mask): bool
    {
        $g = Gtk::ffi();
        if (isset(self::$sources[$fd])) {
            $g->g_source_remove(self::$sources[$fd]);
            unset(self::$sources[$fd]);
        }
        if (!$mask) {
            return true;
        }
        if (self::$holder === null) {
            self::$holder = $g->new('HFd');
            self::$holder->fn = static function (int $fd, int $condition, $data): int {
                $id = self::$sources[$fd] ?? null;
                if ($id === null) {
                    return 0;
                }
                // Errors and hangups wake both directions. GLib already checked readiness, even above FD_SETSIZE.
                $events = ($condition & (8 | 16 | 32)) ? 3 : (($condition & 1) | ($condition & 4 ? 2 : 0));
                StreamScheduler::ready($fd, $events);
                return (int) ((self::$sources[$fd] ?? null) === $id);
            };
        }
        $events = ($mask & 1) | ($mask & 2 ? 4 : 0); // G_IO_IN | G_IO_OUT
        $id = $g->g_unix_fd_add_full(0, $fd, $events, self::$holder->fn, null, null);
        if (!$id) {
            return false;
        }
        self::$sources[$fd] = $id;
        return true;
    }
}
