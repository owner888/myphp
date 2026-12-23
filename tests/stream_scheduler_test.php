<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Net\Async\{AsyncError, Loop};
use MyPHP\Net\StreamScheduler;
use MyPHP\Platform\PhoneHost;
use MyPHP\RunLoop;

require_once __DIR__ . '/RunLoopHost.php';

withRunLoop(static function (): void {
    $old = new \ReflectionProperty(Loop::class, 'scheduler');
    $saved = $old->getValue();
    $masks = $answers = [];
    $s = new StreamScheduler(
        static fn($stream) => 37,
        static function (int $fd, int $mask) use (&$masks): int {
            $masks[] = [$fd, $mask];
            return 1;
        },
    );
    $old->setValue(null, $s);
    try {
        [$a, $b] = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_blocking($a, false);
        // Exercise the actual ABI in a plain call and from a Fiber. A resource id is not an OS socket.
        $fd = \MyPHP\Native\StreamDescriptor::get($b);
        $task = new \Fiber(static fn() => \MyPHP\Native\StreamDescriptor::get($b));
        $task->start();
        same($fd, $task->getReturn(), 'stream descriptor in a Fiber matches the original stack');
        $writer = PHP_OS_FAMILY === 'Windows'
            ? \FFI::cdef('int send(uintptr_t, const char *, int, int);', 'ws2_32.dll')
            : \FFI::cdef('int send(int, const char *, size_t, int);');
        same(1, $writer->send($fd, 'a', 1, 0), 'native send through a borrowed socket');
        same('a', fread($a, 1), 'the borrowed descriptor names the correct peer');
        $first = $s->onReadable($a, static function ($stream) use (&$answers, $s, &$first, &$other): void {
            $answers[] = fread($stream, 1);
            $s->cancel($first);
            $s->cancel($other);
        });
        $other = $s->onReadable($a, static fn() => throw new \LogicException('cancelled sibling'));
        same(null, PhoneHost::$deadline, 'an idle reader has no polling timer');
        check(StreamScheduler::ready(37) && !StreamScheduler::ready(38), 'route a known fd only, stale notification ignored');
        $write = $s->onWritable($a, static function () use (&$answers, $s, &$write): void {
            $answers[] = 'write';
            $s->cancel($write);
        });
        StreamScheduler::ready(37);
        same(['write'], $answers, 'dispatch only the ready direction');
        fwrite($b, 'x');
        StreamScheduler::ready(37);
        same(['write', 'x'], $answers, 'a reader can cancel a peer in the same batch');
        same([[37, 1], [37, 3], [37, 1], [37, 0]], $masks, 'one combined watcher, removed on last cancellation');
        check(!StreamScheduler::ready(37), 'late notification after cancellation');
        fclose($a);
        fclose($b);
        try {
            \MyPHP\Native\StreamDescriptor::get($b);
            check(false, 'a closed resource has no selectable socket');
        } catch (AsyncError) {
            check(true, 'closed resource rejected');
        }

        $ticks = 0;
        $repeat = $s->repeat(0, static function () use (&$ticks, &$repeat, $s): void {
            $ticks++;
            $s->cancel($repeat);
        });
        $s->cancel($s->delay(0, static fn() => throw new AsyncError('cancelled delay')));
        PhoneHost::$deadline = null; // the host consumed its one-shot
        RunLoop::dispatch(true);
        same(1, $ticks, 'a repeating timer can cancel itself');
        same(null, PhoneHost::$deadline, 'no wake after cancellation');
    } finally {
        $old->setValue(null, $saved);
    }
});