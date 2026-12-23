<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\{App, RunLoop};
use MyPHP\Platform\PhoneHost;
use MyPHP\UI\{Content, Context};

require_once __DIR__ . '/RunLoopHost.php';

withRunLoop(static function (): void {
    $s = (object) ['show' => true, 'id' => 1, 'starts' => [], 'finished' => [], 'ready' => false, 'late' => []];
    $body = static function () use ($s) {
        $id = $s->id;
        return \VStack()(
            $s->show ? \Text('Loading')->id('row')->task(static function () use ($s, $id): void {
                $s->starts[] = $id;
                try {
                    App::sleep(60);
                    $s->finished[] = 'unexpected';
                } finally {
                    $s->finished[] = $id;
                }
            }, id: $id)->task(static function () use ($s): void {
                RunLoop::await(static fn() => $s->ready);
                $s->late[] = App::isTaskCancelled();
            }) : null,
        );
    };
    $h = new Headless(static fn(Context $c) => Content::render($body, $c), 200, 100);
    $h->frame();
    same([1], $s->starts, 'a stable task is started once');
    check(PhoneHost::$deadline !== null, 'a view sleep schedules a wake');
    $s->id++;
    $h->frame();
    same([1, 2], $s->starts, 'a changed id starts just the affected task');
    same([1], $s->finished, 'replacing a sleeping task runs its cleanup without continuing the action');
    $s->show = false;
    $h->frame();
    same([1, 2], $s->finished, 'removing a view releases its remaining sleep');
    same(null, PhoneHost::$deadline, 'no wake left after disappearance');
    $s->ready = true;
    RunLoop::notify();
    same([true], $s->late, 'in-flight work can discard a late reply');
    check(!App::isTaskCancelled(), 'cancellation is local to the task');
});