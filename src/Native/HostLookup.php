<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;
use FFI\CData;
use MyPHP\{App, RunLoop};
use MyPHP\Net\Async\SocketError;

/**
 * Has a phone's system look a host up beside the UI thread (phone_lookup.h). It remembers the addresses, so that the
 * connect right after it, which looks the host up on the UI thread, has them at once. On the desktop Net\Async\Dns asks a
 * process of its own.
 *
 * @internal
 */
final class HostLookup
{
    /** @var array<string, array{0: CData, 1: int}> host => its lookup under way, and how many tasks wait for it */
    private static array $running = [];

    /**
     * Waits in this task until the system knows where $host is. Throws when it does not, or not within $timeout seconds (0:
     * when the system gives up): the connect would wait for the same answer, with the UI. Nothing to do off the phones, for
     * an address, and for this device itself.
     */
    public static function await(string $host, float $timeout = 30.0): void
    {
        $phone = App::isAndroid() || App::isIOS();
        $host = strtolower(trim($host, '[]'));
        if (!$phone || !RunLoop::inTask() || $host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return;
        }
        self::shared(App::isAndroid() ? Android::ffi() : iOS::ffi(), $host, $timeout);
    }

    /** Tasks that ask for one host at the same time wait for one lookup, each for its own time. */
    private static function shared(FFI $f, string $host, float $timeout): void
    {
        $job = self::$running[$host][0] ?? $f->myphp_lookup_start($host);
        if ($job === null) { // no thread to be had, or no name: the connect tells
            return;
        }
        self::$running[$host] = [$job, (self::$running[$host][1] ?? 0) + 1];
        try {
            RunLoop::await(static fn(): bool => $f->myphp_lookup_done($job) !== 0, $timeout > 0 ? $timeout : null);
            if ($f->myphp_lookup_done($job) === 0) {
                throw new SocketError(sprintf('Cannot connect to %s: looking up the address took longer than %.1fs', $host, $timeout));
            }
            $error = $f->myphp_lookup_error($job);
            if ($error !== null) {
                throw new SocketError("Cannot connect to $host: $error");
            }
        } finally {
            if (--self::$running[$host][1] === 0) {
                unset(self::$running[$host]);
                $f->myphp_lookup_free($job);
            }
        }
    }
}
