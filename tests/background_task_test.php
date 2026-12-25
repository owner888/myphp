<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\{App, Logger, Power, RunLoop};
use MyPHP\Native\BackgroundTasks;
use MyPHP\Platform\PhoneHost;
use UIApplication;
use UIBackgroundTaskIdentifier as Token;

require_once __DIR__ . '/RunLoopHost.php';

withRunLoop(static function (): void {
    $saved = [];
    foreach ([BackgroundTasks::class, App::class, Logger::class, Power::class] as $class) {
        foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
            if ($class === App::class && !in_array($property->name, ['ready', 'onQuit', 'nextQuit'], true)) {
                continue;
            }
            $saved[] = [$property, $property->getValue()];
            $property->setValue(null, $property->getDefaultValue());
        }
    }
    try {
        // The passive host has a no-op Power watcher. Dispatch its events explicitly.
        Logger::setLevel(Logger::ERROR);
        Logger::console(false);
        $app = UIApplication::shared();
        same($app, UIApplication::shared(), 'application singleton');
        same(Token::invalid(), $app->beginBackgroundTask(), 'no execution time before readiness');
        same(0.0, $app->backgroundTimeRemaining, 'no budget before readiness');
        (new \ReflectionProperty(App::class, 'ready'))->setValue(null, true);
        same(PHP_FLOAT_MAX, $app->backgroundTimeRemaining, 'no artificial timeout in the foreground');
        try {
            $app->beginBackgroundTask(withName: "x\0y");
            check(false, 'a C string must not be silently truncated');
        } catch (\InvalidArgumentException) {
            check(true, 'reject malformed names');
        }

        $events = [];
        $handler = static function () use (&$events): void { $events[] = 'cancelled'; };
        $weak = \WeakReference::create($handler);
        $cancel = $app->beginBackgroundTask(expirationHandler: $handler);
        unset($handler);
        check($weak->get() !== null, 'hold the handler for the duration of the task');
        $app->endBackgroundTask(new Token(rawValue: $cancel->rawValue));
        $app->endBackgroundTask($cancel);
        $app->endBackgroundTask(Token::invalid());
        same(null, $weak->get(), 'end releases the handler without invoking it');

        $one = $app->beginBackgroundTask(withName: 'save', expirationHandler: static function () use (&$events, &$one, $app): void {
            $events[] = 'expired';
            $app->endBackgroundTask($one);
        });
        $two = $app->beginBackgroundTask(withName: 'save', expirationHandler: static function () use (&$events): void {
            $events[] = 'second';
        });
        check($one != $two && $one != Token::invalid(), 'independent requests even with the same name');
        PhoneHost::start(
            static function () use (&$events): void { $events[] = 'input'; },
            static function () use (&$events): void { $events[] = 'frame'; },
            static fn() => null,
        );
        RunLoop::timer(0, static function () use (&$events): void { $events[] = 'timer'; });
        PhoneHost::turn($cancel->rawValue, -3);
        PhoneHost::turn($one->rawValue, -3);
        PhoneHost::turn($one->rawValue, -3);
        same(['expired'], $events, 'expiry only: ignore late signals, never render the token or dispatch timers');
        PhoneHost::turn(0, -2);
        same(['expired', 'timer', 'input'], $events, 'due work preserved for its own turn');

        $finished = false;
        $timer = App::after(0, static function () use (&$finished): void { $finished = true; });
        $job = $app->beginBackgroundTask(expirationHandler: static fn() => App::cancelTimer($timer));
        PhoneHost::turn($job->rawValue, -3);
        PhoneHost::turn(0, -2);
        check(!$finished, 'expiry can cancel a pending operation before a late timer is dispatched');
        $app->beginBackgroundTask(expirationHandler: static function (): void {
            throw new \RuntimeException('save failed');
        });
        $denied = null;
        $app->beginBackgroundTask(expirationHandler: static function () use ($app, &$events, &$denied): void {
            $events[] = 'last';
            $denied = $app->beginBackgroundTask();
        });
        $app->beginBackgroundTask();
        App::activeChanged(false);
        same(['expired', 'timer', 'input', 'input'], $events, 'pause or focus loss alone is not suspension');
        Power::event('suspend');
        Power::event('suspend');
        same(['expired', 'timer', 'input', 'input', 'second', 'last'], $events, 'one failed callback cannot strand later tasks');
        same('background', Logger::entries()[0]['subsystem'], 'handler failure is logged');
        same(Token::invalid(), $denied, 'cannot renew during suspension');
        same(0.0, $app->backgroundTimeRemaining, 'no execution budget after stop');
        $registry = new \ReflectionProperty(BackgroundTasks::class, 'handlers');
        same([], $registry->getValue(), 'expired tasks released, including no-handler and throwing tasks');
        Power::event('resume');
        $fresh = $app->beginBackgroundTask(expirationHandler: static function () use (&$events): void {
            $events[] = 'quit';
        });
        check($fresh != Token::invalid() && $fresh != $two, 'resume admits new work with a fresh token');
        BackgroundTasks::expire($two->rawValue);
        same(1, count($registry->getValue()), 'an old token cannot affect the next activation');
        $quit = (new \ReflectionProperty(App::class, 'onQuit'))->getValue();
        same(1, count($quit), 'register one cleanup hook');
        reset($quit)();
        BackgroundTasks::resume();
        same('quit', end($events), 'normal quit expires remaining work');
        same(Token::invalid(), $app->beginBackgroundTask(), 'resume cannot restart a terminated app');
    } finally {
        foreach ($saved as [$property, $value]) {
            $property->setValue(null, $value);
        }
    }
});

$root = dirname(__DIR__);
$ios = file_get_contents("$root/src/Platform/iOS/launcher/main.m");
check(str_contains($ios, 'beginBackgroundTaskWithName:reason expirationHandler:')
    && str_contains($ios, 'phone_turn(token, -3)')
    && str_contains($ios, 'endBackgroundTask:task.unsignedIntegerValue'), 'UIKit owns the assertion and triggers a guarded expiry turn');
$activity = file_get_contents("$root/bin/template/android/src/com/owner888/myphp/MyphpActivity.java");
$bridge = file_get_contents("$root/src/Platform/Android/launcher/myphp_launcher.c");
$backend = file_get_contents("$root/src/Platform/Android/Backend.php");
check(str_contains($activity, "protected void onStop() {\n        nativeStop();")
    && str_contains($bridge, 'MYPHP_EVENT_STOP = ' . \MyPHP\Native\Android::EVENT_STOP . ',')
    && str_contains($bridge, 'MyphpActivity_nativeStop(')
    && str_contains($backend, 'BackgroundTasks::suspend();')
    && str_contains($backend, 'BackgroundTasks::resume();'), 'Android stop and resume reach the app loop without a wake lock');
