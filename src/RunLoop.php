<?php

declare(strict_types=1);

namespace MyPHP;

use Closure;
use Fiber;
use MyPHP\Native\Fibers;
use MyPHP\UI\Reactive\Observer;
use SplMinHeap;

/** @internal One scheduler on the UI thread. Only the OS waits for work. */
final class RunLoop
{
    // A turn can deliver both due timers and a deferred batch. Reserve half of a 120 Hz
    // frame for input/layout/paint; each lane can spend one quarter, between callbacks.
    private const SLICE_NS = (1_000_000_000 / 120) / 4;

    /** @var list<Closure> */
    private static array $later = [];
    /** @var array<int, Closure> unconsumed tail of the current snapshot, ahead of new work */
    private static array $batch = [];
    /** @var ?SplMinHeap<array{int,int}> earliest deadline first, FIFO for ties */
    private static ?SplMinHeap $deadlines = null;
    /** @var array<int, Closure> by timer id; cancelling releases the captured state immediately */
    private static array $timers = [];
    private static int $sequence = 0;
    private static ?int $armed = null;
    private static bool $dispatching = false;
    private static bool $deferred = false;
    private static bool $stopped = false;
    /** @var list<array{Closure, Fiber}> native answers checked on notification, not a periodic tick */
    private static array $waiting = [];
    private static bool $notificationPending = false;

    public static function later(Closure $fn): void
    {
        if (self::$stopped) {
            return;
        }
        self::$later[] = App::isIOS() ? Platform\iOS\Backend::deferred($fn) : $fn;
        if (count(self::$later) === 1) {
            if (self::$dispatching) {
                self::$deferred = true;
            } else {
                App::backend()->signal();
            }
        }
    }

    /** A one-shot timer. The native backend only needs to know about the heap's first deadline. */
    public static function timer(float $seconds, Closure $fn): int
    {
        if (self::$stopped) {
            return 0;
        }
        $at = hrtime(true) + (int) round(max(0.0, $seconds) * 1e9);
        $id = ++self::$sequence;
        self::$timers[$id] = App::isIOS() ? Platform\iOS\Backend::deferred($fn) : $fn;
        self::$deadlines ??= new SplMinHeap();
        self::$deadlines->insert([$at, $id]);
        self::arm();
        return $id;
    }

    public static function cancel(int $id): void
    {
        if (!isset(self::$timers[$id])) {
            return;
        }
        unset(self::$timers[$id]);
        self::arm();
        // Cancelled deadlines behind an earlier live timer cannot be popped yet.
        // Bound these small records as well: rebuild when they outnumber live ones.
        $live = count(self::$timers);
        if (self::$deadlines !== null && (self::$deadlines->count() - $live) > $live) {
            $heap = new SplMinHeap();
            foreach (self::$deadlines as $entry) {
                if (isset(self::$timers[$entry[1]])) {
                    $heap->insert($entry);
                }
            }
            self::$deadlines = $heap;
        }
    }

    private static function first(): ?int
    {
        while (self::$deadlines !== null && !self::$deadlines->isEmpty()) {
            [$at, $id] = self::$deadlines->top();
            if (isset(self::$timers[$id])) {
                return $at;
            }
            self::$deadlines->extract();
        }
        return null;
    }

    private static function arm(): void
    {
        if (self::$dispatching || ($at = self::first()) === self::$armed) {
            return;
        }
        App::backend()->armTimer($at);
        self::$armed = $at;
    }

    /** There is no caller left to catch a queued job's exception. Never abandon its siblings. */
    private static function invoke(Closure $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            Logger::error((string) $e, 'runloop');
        }
    }

    /** Dispatch one snapshot. Even if a native modal runs its own loop it cannot enter this batch twice. */
    public static function dispatch(bool $timer = false, ?int $budgetNs = null): void
    {
        if ($timer) {
            self::$armed = null; // the native one-shot was consumed, even if it fired early
        }
        if (self::$dispatching) {
            if (!$timer) {
                self::$deferred = true;
            }
            return;
        }
        self::$dispatching = true;
        $now = hrtime(true);
        $until = $now + ($budgetNs ?? (int) self::SLICE_NS);
        try {
            if ($timer) {
                $last = self::$sequence;
                // No temporary callback list. New timers cannot precede older due work:
                // their deadline is >= now and sequence breaks ties on coarse clocks.
                while (($at = self::first()) !== null && $at <= $now) {
                    $id = self::$deadlines->top()[1];
                    if ($id > $last) {
                        break;
                    }
                    self::$deadlines->extract();
                    $fn = self::$timers[$id];
                    unset(self::$timers[$id]);
                    self::invoke($fn);
                    if (hrtime(true) >= $until) {
                        break; // arm() will schedule the remaining heap head, still cancellable
                    }
                }
            } else {
                if (self::$batch === []) {
                    self::$batch = self::$later;
                    self::$later = [];
                }
                // Move the snapshot once, release captures as we go. No slicing or recopying its tail.
                $i = array_key_first(self::$batch);
                while ($i !== null && isset(self::$batch[$i])) {
                    $fn = self::$batch[$i];
                    unset(self::$batch[$i++]);
                    self::invoke($fn);
                    if (hrtime(true) >= $until) {
                        break;
                    }
                }
                if (self::$batch === []) {
                    self::$batch = []; // free the storage of a large drained snapshot before going idle
                } else {
                    self::$deferred = true;
                }
                if (self::$later !== []) {
                    self::$deferred = true;
                }
                Observer::sync();
            }
        } finally {
            self::$dispatching = false;
            self::arm();
            if (self::$deferred) {
                self::$deferred = false;
                App::backend()->signal();
            }
        }
    }

    public static function inTask(): bool
    {
        return App::running() && Fiber::getCurrent() !== null;
    }

    public static function task(): Fiber
    {
        return Fiber::getCurrent() ?? throw new \LogicException('A UI callback cannot block. Use App::go() to wait.');
    }

    /** A user predicate may depend on time alone, unlike a native notification. */
    public static function wait(Closure $until): void
    {
        if (!App::running() && !self::$dispatching) {
            // No surrounding application loop: command-line callers can drive a desktop completion themselves.
            while (!$until()) {
                App::backend()->step();
            }
        } elseif (self::inTask()) {
            Fibers::until($until);
        } elseif (!$until()) {
            throw new \LogicException('App::wait cannot reenter the UI loop. Use App::go() to wait.');
        }
    }

    /** A native answer will wake the UI. Do not pump another frame while waiting. */
    public static function await(Closure $ready, ?float $timeout = null): void
    {
        if ($ready()) {
            return;
        }
        $fiber = self::task();
        if ($timeout === null) {
            self::$waiting[] = [$ready, $fiber];
            unset($fiber); // shutdown must be able to release a suspended stack without GC
            Fiber::suspend();
            return;
        }
        $expired = false;
        $id = self::timer($timeout, static function () use (&$expired): void {
            $expired = true;
            self::notify();
        });
        self::$waiting[] = [
            static function () use ($ready, &$expired): bool {
                return $expired || $ready();
            },
            $fiber,
        ];
        unset($fiber);
        try {
            Fiber::suspend();
        } finally {
            self::cancel($id);
        }
    }

    /** A native completion must return to its caller before the waiting task runs user code. */
    public static function completed(): void
    {
        if (self::$waiting !== [] && !self::$notificationPending) {
            self::$notificationPending = true;
            self::later(self::notify(...));
        }
    }

    public static function notify(): void
    {
        self::$notificationPending = false;
        if (self::$waiting === []) {
            return;
        }
        $until = hrtime(true) + (int) self::SLICE_NS;
        $waiting = self::$waiting;
        self::$waiting = [];
        foreach ($waiting as [$ready, $fiber]) {
            if (self::$stopped) {
                break;
            }
            try {
                try {
                    $done = $ready();
                } catch (\Throwable $e) {
                    // Give the waiting task the first chance to handle a failed predicate.
                    $fiber->throw($e);
                    Observer::sync();
                    continue;
                }
                if (!$done) {
                    self::$waiting[] = [$ready, $fiber];
                    continue;
                }
                if (hrtime(true) >= $until) {
                    // Already consumed the reply. Resume this task through the bounded FIFO instead.
                    self::later($fiber->resume(...));
                } else {
                    $fiber->resume();
                    Observer::sync();
                }
            } catch (\Throwable $e) {
                Logger::error((string) $e, 'runloop');
            }
        }
    }

    /** Execute native work on the original stack and deliver its result or exception to the calling task. */
    public static function main(Closure $call): mixed
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            return $call();
        }
        if (!App::running() || self::$stopped) {
            throw new \LogicException('The native stack requires a running UI loop');
        }
        self::later(static function () use ($call, $fiber): void {
            try {
                $result = $call();
            } catch (\Throwable $e) {
                $fiber->throw($e);
                return;
            }
            $fiber->resume($result);
        });
        unset($fiber);
        return Fiber::suspend();
    }

    public static function stop(): void
    {
        self::$stopped = true;
        self::$batch = self::$later = self::$waiting = self::$timers = [];
        self::$deadlines = null;
        self::$notificationPending = false;
        self::$deferred = false;
        self::arm();
    }
}
