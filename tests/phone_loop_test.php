<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use Fiber;
use MyPHP\App;
use MyPHP\Platform\PhoneHost;
use MyPHP\RunLoop;

// Act as the native host. No main loop, sleeps, window or mobile FFI in this test.
require_once __DIR__ . '/RunLoopHost.php';
withRunLoop(static function (): void {
    $pending = new \ReflectionProperty(RunLoop::class, 'later');
    $order = [];
    $answer = false;
    $done = false;
    $pending->setValue(null, [static fn() => null]); // host is already signaled
    PhoneHost::start(
        static function () use (&$order): void {
            $order[] = 'input';
            App::dispatch();
        },
        static function (int $ms) use (&$order): void {
            check(Fiber::getCurrent() === null, 'frames run on the original stack');
            $order[] = "frame $ms";
        },
        static function () use (&$order): void {
            $order[] = 'quit';
            RunLoop::stop();
        },
    );
    RunLoop::timer(0, static function () use (&$order): void {
        $order[] = 'timer';
        RunLoop::timer(0, static function () use (&$order): void {
            $order[] = 'next';
        });
    });
    $button = \Button('Pick', action: static function () use (&$order, &$answer, &$done): void {
        check(RunLoop::inTask(), 'a phone Button may suspend');
        $value = RunLoop::main(static function () use (&$order): int {
            check(!RunLoop::inTask(), 'native calls escape the Fiber stack');
            $order[] = 'native';
            return 42;
        });
        same(42, $value, 'result returned to the task');
        RunLoop::await(static function () use (&$answer): bool { return $answer; });
        $order[] = 'answer';
        $done = true;
    });
    $button->run();
    same([], $order, 'no recursive step or native call within the action');
    same(0, PhoneHost::turn(0, -1), 'a timer scheduled in a timer goes to the next turn');
    same(['timer', 'input', 'native'], $order, 'an event alone is not a frame');
    same(-1, PhoneHost::turn(123, -1), 'no periodic timer for a pending dialog');
    check(!$done, 'VSync did not finish the picker');
    $answer = true;
    same(-1, PhoneHost::turn(0, -1), 'idle disarms the timer');
    check($done, 'the native answer resumes its Fiber');
    same(['timer', 'input', 'native', 'next', 'input', 'frame 123', 'input', 'answer'], $order, 'ordered events and one render');
    $pending->setValue(null, [static fn() => null]);
    $failure = null;
    App::go(static function () use (&$failure): void {
        try {
            RunLoop::main(static fn() => throw new \RuntimeException('native exception'));
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }
    });
    same(-1, PhoneHost::turn(0, -1), 'an exception caught by the waiting task leaves the host alive');
    same('native exception', $failure, 'the main-stack exception is thrown back into the task');
    $blocked = false;
    try {
        App::wait(static fn() => false);
    } catch (\LogicException) {
        $blocked = true;
    }
    check($blocked, 'a root wait cannot dispatch a nested frame');
    RunLoop::timer(60, static fn() => throw new \LogicException('not due'));
    check(PhoneHost::turn(0, -1) > 0, 'a future timer arms a one-shot wake');
    same(-3, PhoneHost::turn(0, -1), 'an unrelated input leaves an armed deadline alone');
    check(PhoneHost::turn(0, -2) > 0, 'early native timer delivery rearms the same deadline');
    $pending->setValue(null, [static fn() => null]);
    $jni = null;
    App::go(static function () use (&$jni): void {
        try {
            \MyPHP\Native\Jni::ffi();
            check(false, 'raw JNI must not be reachable in tasks');
        } catch (\LogicException $e) {
            check(str_contains($e->getMessage(), 'onMain'), 'reject raw FFI on a Fiber before loading a library');
        }
        $jni = \MyPHP\Native\Jni::onMain(static fn() => Fiber::getCurrent() === null);
    });
    PhoneHost::turn(0, -1);
    same(true, $jni, 'a JNI batch enters on the root stack');
    PhoneHost::stop();
    same(-2, PhoneHost::turn(124, -1), 'quit shuts down without another frame');
    same(-2, PhoneHost::turn(125, -1), 'a stale callback cannot restart Embed');
    same(['input', 'quit'], array_slice($order, -2), 'quit runs exactly once');
});
