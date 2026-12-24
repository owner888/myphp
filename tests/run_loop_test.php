<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use Fiber;
use MyPHP\{App, RunLoop};
use MyPHP\Platform\PhoneHost;

// The Embed adapter exposes the next deadline without arming a real OS timer.
// Exercise the same scheduler the desktop hosts call, without opening windows.
require_once __DIR__ . '/RunLoopHost.php';
withRunLoop(static function (): void {
    $events = [];
    $unused = static fn() => throw new \LogicException('cancelled timer ran');
    $late = RunLoop::timer(60, $unused);
    $first = PhoneHost::$deadline;
    for ($i = 0; $i < 1000; ++$i) {
        RunLoop::cancel(RunLoop::timer(3600, $unused));
    }
    $heap = new \ReflectionProperty(RunLoop::class, 'deadlines')->getValue();
    check($heap->count() <= 2, 'far-future cancellations do not accumulate behind the first deadline');
    same($first, PhoneHost::$deadline, 'compaction preserves the original wake');
    $later = RunLoop::timer(120, $unused);
    same($first, PhoneHost::$deadline, 'a later timer does not replace the earliest wake');
    $early = RunLoop::timer(30, $unused);
    check(PhoneHost::$deadline < $first, 'an earlier timer moves the one native wake forward');
    RunLoop::cancel($early);
    same($first, PhoneHost::$deadline, 'cancel reveals the next deadline');
    PhoneHost::$deadline = null; // the OS timer has fired
    RunLoop::dispatch(true);
    same($first, PhoneHost::$deadline, 'an early wake rearms without firing');
    RunLoop::cancel($later);
    RunLoop::cancel($late);
    same(null, PhoneHost::$deadline, 'last timer removed disarms native wake');

    $second = null;
    App::after(0, static function () use (&$events, &$second): void {
        check(Fiber::getCurrent() !== null, 'timed app callback is a task');
        $events[] = 'first';
        RunLoop::cancel($second);
        App::after(0, static function () use (&$events): void { $events[] = 'next'; });
        PhoneHost::$deadline = null; // the OS timer has fired
        RunLoop::dispatch(true); // simulate a modal delivering a stale wake inside the first timer
        App::sleep(0);
        $events[] = 'resumed';
    });
    $second = RunLoop::timer(0, $unused);
    RunLoop::timer(0, static function () use (&$events): void {
        check(Fiber::getCurrent() === null, 'native callback runs on the root stack');
        $events[] = 'third';
    });
    PhoneHost::$deadline = null; // the OS timer has fired
    // Test snapshot boundaries, not how long the host schedules this process.
    // The zero-budget cases below test slicing independently.
    $wholeSnapshot = PHP_INT_MAX >> 1;
    RunLoop::dispatch(true, $wholeSnapshot);
    same(['first', 'third'], $events, 'a due callback can cancel its peer without nested dispatch');
    PhoneHost::$deadline = null; // the OS timer has fired
    RunLoop::dispatch(true, $wholeSnapshot);
    same(['first', 'third', 'next', 'resumed'], $events, 'new work waits for the next batch and preserves FIFO');
    same(null, PhoneHost::$deadline, 'no idle wake after a suspended task finishes');

    $answer = false;
    App::go(static function () use (&$answer, &$events): void {
        RunLoop::await(static function () use (&$answer): bool { return $answer; });
        $events[] = 'reply';
    });
    same(null, PhoneHost::$deadline, 'a native completion does not need a polling timer');
    $pending = new \ReflectionProperty(RunLoop::class, 'later');
    $pending->setValue(null, [static fn() => null]); // OS wake already queued
    $answer = true;
    RunLoop::completed();
    RunLoop::completed();
    same(2, count($pending->getValue()), 'native notifications coalesce');
    same('resumed', end($events), 'no application code runs inside the native completion');
    RunLoop::dispatch();
    same('reply', end($events), 'the task resumes on the next turn');

    $timedOut = false;
    App::go(static function () use (&$timedOut): void {
        RunLoop::await(static fn() => false, 0);
        $timedOut = true;
    });
    check(!$timedOut && PhoneHost::$deadline !== null, 'a timeout is a scheduled wake, not an inline resume');
    PhoneHost::$deadline = null;
    RunLoop::dispatch(true);
    check($timedOut, 'a native operation can time out with no other activity');
    $answer = false;
    App::go(static function () use (&$answer): void {
        RunLoop::await(static function () use (&$answer): bool { return $answer; }, 60);
    });
    $answer = true;
    RunLoop::notify();
    same(null, PhoneHost::$deadline, 'a reply disarms its timeout');

    $marker = new \stdClass();
    $weak = \WeakReference::create($marker);
    $id = App::after(3600, static fn() => $marker);
    unset($marker);
    check($weak->get() !== null, 'timer keeps its argument alive while pending');
    App::cancelTimer($id);
    App::cancelTimer($id);
    same(null, $weak->get(), 'cancellation releases callback captures immediately');
    same(null, PhoneHost::$deadline, 'public cancellation disarms the last deadline');

    $ran = [];
    $ready = false;
    $before = \MyPHP\Logger::count();
    foreach ([1, 2, 3, 4] as $i) {
        App::go(static function () use ($i, &$ready, &$ran): void {
            RunLoop::await(static function () use ($i, &$ready): bool {
                if ($ready && $i === 3) {
                    throw new \RuntimeException('predicate fault');
                }
                return $ready;
            });
            if ($i === 2) {
                throw new \RuntimeException('resumed task fault');
            }
            $ran[] = $i;
        });
    }
    $ready = true;
    // A slow exception logger can consume the notification slice. Simulate the
    // posted native wake and run any continuations before checking isolation.
    $pending->setValue(null, [static fn() => null]);
    RunLoop::notify();
    RunLoop::dispatch(false, $wholeSnapshot);
    same([1, 4], $ran, 'an uncaught task or predicate exception cannot strand the rest of a notification batch');
    $pending->setValue(null, [
        static fn() => throw new \RuntimeException('deferred fault'),
        static function () use (&$ran): void { $ran[] = 5; },
    ]);
    RunLoop::dispatch(false, $wholeSnapshot);
    App::after(0, static fn() => throw new \RuntimeException('timer fault'));
    App::after(0, static function () use (&$ran): void { $ran[] = 6; });
    PhoneHost::$deadline = null;
    RunLoop::dispatch(true, $wholeSnapshot);
    same([1, 4, 5, 6], $ran, 'a failed callback does not discard deferred or due work');
    same(4, \MyPHP\Logger::count() - $before, 'each uncaught failure is logged once');

    // The Windows message handler must ignore a posted wake already superseded by another.
    $windows = new \MyPHP\Platform\Windows\Backend(new \MyPHP\AppHandler());
    $wake = new \ReflectionProperty($windows, 'wake');
    $message = new \ReflectionMethod($windows, 'message');
    $posted = new \ReflectionClass($windows)->getConstant('WM_APP_RUN');
    $wake->setValue($windows, 2);
    RunLoop::timer(0, static function () use (&$events): void { $events[] = 'windows'; });
    $message->invoke($windows, $posted, 1, 0);
    same('reply', end($events), 'stale Windows posted timer ignored');
    $message->invoke($windows, $posted, 2, 0);
    same('windows', end($events), 'current Windows timer feeds the same queue without entering Win32');
    same(null, $wake->getValue($windows), 'Windows consumes its one-shot');

    // A zero budget forces a deterministic yield after one callback; no timing assumption in CI.
    $fair = [];
    RunLoop::timer(0, static function () use (&$fair): void {
        $fair[] = 'timer 1';
        RunLoop::timer(0, static function () use (&$fair): void { $fair[] = 'timer new'; });
    });
    $cancel = App::after(0, static function () use (&$fair): void { $fair[] = 'cancelled'; });
    RunLoop::timer(0, static function () use (&$fair): void { $fair[] = 'timer 2'; });
    PhoneHost::$deadline = null;
    RunLoop::dispatch(true, 0);
    same(['timer 1'], $fair, 'a due batch makes progress but yields when its slice expires');
    check(PhoneHost::$deadline !== null, 'the rest of the heap is rearmed');
    App::cancelTimer($cancel);
    PhoneHost::$deadline = null;
    RunLoop::dispatch(true, 0);
    same(['timer 1', 'timer 2'], $fair, 'older due work precedes new work; cancellation still applies');
    PhoneHost::$deadline = null;
    RunLoop::dispatch(true, 0);
    same(['timer 1', 'timer 2', 'timer new'], $fair, 'no lost or duplicate work');
    same(null, PhoneHost::$deadline, 'slicing leaves no periodic timer');

    // Use the Win32 coalesced-signal path without posting to a real HWND.
    $backend = new \ReflectionProperty(App::class, 'backend');
    $saved = $backend->getValue();
    $backend->setValue(null, $windows);
    new \ReflectionProperty($windows, 'signaled')->setValue($windows, true);
    try {
        $order = [];
        App::later(static function () use (&$order): void {
            $order[] = 1;
            App::later(static function () use (&$order): void { $order[] = 3; });
        });
        App::later(static function () use (&$order): void { $order[] = 2; });
        RunLoop::dispatch(false, 0);
        same([1], $order, 'a deferred snapshot yields between callbacks');
        RunLoop::dispatch();
        same([1, 2], $order, 'resuming an old snapshot does not merge its nested callbacks');
        RunLoop::dispatch();
        same([1, 2, 3], $order, 'nested deferred work waits behind the entire old snapshot');
        same([], new \ReflectionProperty(RunLoop::class, 'batch')->getValue(), 'finished snapshot releases its captures');
    } finally {
        $backend->setValue(null, $saved);
    }

    $cleanup = [];
    foreach ([null, 60] as $timeout) {
        App::go(static function () use (&$cleanup, $timeout): void {
            try {
                RunLoop::await(static fn() => false, $timeout);
            } finally {
                $cleanup[] = $timeout;
            }
        });
    }
    $pending->setValue(null, [RunLoop::stop(...), $unused]);
    RunLoop::dispatch();
    same([], $pending->getValue(), 'shutdown discards the rest of the batch');
    same([null, 60], $cleanup, 'shutdown releases suspended waiters and their cleanup without waiting for GC');
});
