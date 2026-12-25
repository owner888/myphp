<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\BGAppRefreshTask;
use BGAppRefreshTaskRequest;
use MyPHP\BGProcessingTask;
use BGProcessingTaskRequest;
use BGTask;
use BGTaskScheduler;
use MyPHP\{App, Logger};
use MyPHP\Platform\{PhoneHost, Unsupported};

require_once __DIR__ . '/RunLoopHost.php';

$scheduler = BGTaskScheduler::shared();
same($scheduler, BGTaskScheduler::shared(), 'one scheduler per process');
$refresh = new BGAppRefreshTaskRequest(identifier: 'com.example.refresh');
$processing = new BGProcessingTaskRequest(identifier: 'com.example.index');
same(null, $refresh->earliestBeginDate, 'no implicit date or timer');
same('com.example.index', $processing->identifier, 'stable identifier');
check(!$processing->requiresExternalPower && !$processing->requiresNetworkConnectivity, 'processing constraints default off');
foreach (['', "id\0suffix", "\xff"] as $bad) {
    try {
        new BGProcessingTaskRequest($bad);
        check(false, 'invalid identifier accepted');
    } catch (\InvalidArgumentException) {
        check(true, 'reject identifiers that cannot round trip through NSString');
    }
}
if (!App::isIOS()) {
    check(!$scheduler->register(forTaskWithIdentifier: $refresh->identifier, using: null, launchHandler: static fn() => null),
        'unsupported platforms never advertise system registration');
    foreach ([
        static fn() => $scheduler->submit($refresh),
        static fn() => $scheduler->cancel(taskRequestWithIdentifier: $refresh->identifier),
        $scheduler->cancelAllTaskRequests(...),
    ] as $call) {
        try {
            $call();
            check(false, 'no emulation using an in-process timer');
        } catch (Unsupported) {
            check(true, 'unsupported scheduler reported');
        }
    }
}

withRunLoop(static function () use ($scheduler): void {
    $handlers = new \ReflectionProperty($scheduler, 'handlers');
    $running = new \ReflectionProperty($scheduler, 'running');
    $level = new \ReflectionProperty(Logger::class, 'level');
    $original = [$handlers->getValue($scheduler), $running->getValue($scheduler), $level->getValue()];
    $events = [];
    $results = [];
    $complete = static function (bool $success) use (&$results): void { $results[] = $success; };
    $refs = [];
    try {
        Logger::setLevel(Logger::FAULT); // the deliberate failures below
        $running->setValue($scheduler, []);
        $handlers->setValue($scheduler, [
            'job' => static function (BGTask $task) use (&$refs, &$events): void {
                $refs[] = \WeakReference::create($task);
                $events[] = [$task::class, \Fiber::getCurrent() !== null];
                $task->expirationHandler = static function () use (&$events): void {
                    $events[] = \Fiber::getCurrent() === null ? 'expiry' : 'wrong stack';
                };
                App::sleep(0);
                $task->setTaskCompleted(success: true);
                $task->setTaskCompleted(success: false);
            },
            'throws' => static function (): void {
                App::sleep(0);
                throw new \RuntimeException('failed after suspension');
            },
            'throws-on-expiry' => static function (BGTask $task): void {
                $task->expirationHandler = static fn() => throw new \RuntimeException('failed to cancel');
            },
            'explicit' => static function (BGTask $task): void {
                $task->expirationHandler = static fn() => $task->setTaskCompleted(success: false);
            },
        ]);
        PhoneHost::start(
            static function () use (&$events): void { $events[] = 'input'; },
            static function () use (&$events): void { $events[] = 'frame'; },
            static fn() => null,
        );
        $scheduler->launch(1, 'job', false, $complete);
        $scheduler->launch(2, 'job', true, $complete);
        $scheduler->launch(2, 'job', true, $complete);
        PhoneHost::turn(2, -5);
        PhoneHost::turn(2, -5);
        same([[BGAppRefreshTask::class, true], [BGProcessingTask::class, true], 'expiry'], $events,
            'two deliveries with one identifier, only one expiration, no unrelated input, timers or frames');
        same([false], $results, 'expiry synchronously fails the matching delivery');
        PhoneHost::turn(0, -2);
        PhoneHost::turn(0, -2);
        PhoneHost::turn(1, -5);
        same([false, true], $results, 'late completion and duplicate signals ignored');
        same(null, $refs[0]->get(), 'normal delivery releases its handler');
        same(null, $refs[1]->get(), 'expired delivery released when its Fiber exits');
        $scheduler->launch(3, 'throws', false, $complete);
        PhoneHost::turn(0, -2);
        $scheduler->launch(4, 'throws-on-expiry', true, $complete);
        $scheduler->expire(4);
        $scheduler->launch(5, 'explicit', true, $complete);
        $scheduler->expire(5);
        $scheduler->launch(6, 'unknown', false, $complete);
        same([false, true, false, false, false, false], $results,
            'failed launch, failed expiry, explicit end in expiry and missing handler each finish once');
        same([], $running->getValue($scheduler), 'no uncompleted deliveries left');
    } finally {
        $handlers->setValue($scheduler, $original[0]);
        $running->setValue($scheduler, $original[1]);
        $level->setValue(null, $original[2]);
    }
});

$main = file_get_contents(dirname(__DIR__) . '/src/Platform/iOS/launcher/main.m');
check(str_contains($main, 'objectForInfoDictionaryKey:@"BGTaskSchedulerPermittedIdentifiers"')
    && str_contains($main, "jobRegistrationOpen = YES;\n        start_php();\n        jobRegistrationOpen = NO;")
    && str_contains($main, 'if (!g_php_started)'), 'only declared jobs start Embed at launch; scene reuses it');
check(str_contains($main, 'usingQueue:dispatch_get_main_queue() launchHandler:')
    && str_contains($main, 'phone_turn(token, -4)') && str_contains($main, 'phone_turn(token, -5)')
    && str_contains($main, 'task.expirationHandler = nil;'), 'system callbacks enter isolated main-queue turns');
check(str_contains($main, 'job.requiresNetworkConnectivity = network != 0;')
    && str_contains($main, 'job.requiresExternalPower = power != 0;')
    && str_contains($main, 'request.earliestBeginDate = [NSDate dateWithTimeIntervalSince1970:earliest]')
    && str_contains($main, 'submitTaskRequest:request error:&error')
    && str_contains($main, 'cancelTaskRequestWithIdentifier:')
    && str_contains($main, 'cancelAllTaskRequests]'), 'constraints, submission and cancellation belong to the OS');
