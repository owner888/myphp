<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\{RunLoop, Window};
use MyPHP\UI\Declarative\{AsyncImage, AsyncImagePhase};
use MyPHP\UI\Router;

require_once __DIR__ . '/RunLoopHost.php';

withRunLoop(static function (): void {
    // Reject the scheme synchronously, without network I/O. An exception
    // raised before the first suspension can include the entire view build.
    $win = new \ReflectionClass(Window::class)->newInstanceWithoutConstructor();
    $path = new Router();
    $state = (object) ['url' => 'unsupported://first', 'open' => false, 'show' => true];
    $tick = State(0);
    $phase = null;
    $rows = 0;
    $row = static function () use ($state, $tick, &$phase, &$rows) {
        $rows++;
        return HStack()(
            Text((string) $tick->value),
            AsyncImage($state->url, phase: static function ($p) use (&$phase) {
                $phase = $p;
                return Text($p->state);
            })->popover($state->open, static fn() => Text('Details')),
        );
    };
    $h = new Headless(static fn() => NavigationStack($path)(VStack()($state->show ? $row : null)), 390, 700);
    $h->rt->window = \WeakReference::create($win);
    $roots = new \WeakMap();
    for ($i = 0; $i < 24; $i++) {
        $tick->value = intdiv($i, 2);
        $roots[$h->frame(1)] = true;
        $first ??= $phase;
    }
    gc_collect_cycles();
    same(AsyncImagePhase::failure, $phase->state, 'failure sent to phase callback');
    check($rows >= 12 && $rows < 24, 'row alternates between rebuilds and reuse');
    check($first->error === $phase->error, 'a popover does not replace the mounted image request');
    same(1, count($roots), 'neither the retry nor a retained failure keeps earlier trees alive');
    check($phase->error->getTrace() === [] && $phase->error->getPrevious() === null, 'stored error has no view stack or cause chain');
    check($phase->error->getMessage() !== '', 'failure keeps the message');
    $timers = new \ReflectionProperty(RunLoop::class, 'timers');
    same(1, count($timers->getValue()), 'a single automatic retry is pending');

    // Another row can still be loading this URL while the first one backs off.
    $loading = new \ReflectionProperty(AsyncImage::class, 'loading');
    $saved = $loading->getValue();
    $key = new \ReflectionProperty(AsyncImage::class, 'generation')->getValue() . ':1024:' . $state->url;
    $pending = new \WeakMap();
    $loading->setValue(null, [$key => $pending] + $saved);
    try {
        $tick->value++;
        $h->frame(1);
        check($phase->error === $first->error && count($pending) === 1, 'listen for a shared success without losing failure');
        same(1, count($timers->getValue()), 'a pending peer does not cancel backoff');
    } finally {
        $loading->setValue(null, $saved);
    }

    $first->retry();
    $h->frame(1);
    $next = $phase->error;
    check($next !== $first->error, 'explicit retry starts a fresh request');
    $first->retry();
    $tick->value++;
    $h->frame(1);
    check($phase->error === $next, 'stale retry cannot reset a newer failure');
    // Fire the two scheduled callbacks without sleeping or running a nested event loop.
    for ($retry = 0; $retry < 2; $retry++) {
        $jobs = $timers->getValue();
        $id = array_key_first($jobs);
        check($id !== null, 'automatic retry was scheduled');
        if ($id === null) {
            break;
        }
        RunLoop::cancel($id);
        $jobs[$id]();
        $h->frame(1);
        check($phase->error !== null && $phase->error !== $next, 'automatic retry invalidates its retained row');
        $next = $phase->error;
    }
    $tick->value++;
    $h->frame(1);
    same(0, count($timers->getValue()), 'two automatic retries at most');
    check($phase->error === $next, 'ordinary rebuild cannot restart exhausted retries');

    $state->url = 'unsupported://other';
    $tick->value++;
    $h->frame(1);
    check($phase->error !== $next, 'URL change resets the request');
    $state->show = false;
    $h->frame(1);
    $state->show = true;
    $last = $phase->error;
    $h->frame(1);
    check($phase->error !== $last, 'a fresh mount can try again');
});