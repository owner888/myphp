<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\App;

check(!App::isIdleTimerDisabled(), 'idle timer follows the system by default');
App::setIdleTimerDisabled(false);
try {
    App::setIdleTimerDisabled(true);
    check(false, 'enabling before readiness must fail');
} catch (\RuntimeException $e) {
    check(str_contains($e->getMessage(), 'App::whenReady'), 'enabling requires a ready app');
}
check(!App::isIdleTimerDisabled(), 'failed request leaves the getter false');

// Stand in for the release closure returned by the native Power service.
$lease = new \ReflectionProperty(App::class, 'idleTimerRelease');
$released = 0;
$lease->setValue(null, static function () use (&$released): void {
    ++$released;
});
try {
    check(App::isIdleTimerDisabled(), 'an outstanding app request is reported');
    App::setIdleTimerDisabled(true);
    same(0, $released, 'enabling twice does not release or acquire again');
    App::setIdleTimerDisabled(false);
    check(!App::isIdleTimerDisabled(), 'disabling clears the request');
    App::setIdleTimerDisabled(false);
    same(1, $released, 'disabling twice releases exactly once');
} finally {
    $lease->setValue(null, null);
}

// The first JNI call from a whenReady Fiber crashed ART on stock Android 12.
$androidPower = file_get_contents(__DIR__ . '/../src/Platform/Android/Power.php');
check(
    str_contains($androidPower, 'if (Fiber::getCurrent() !== null)')
    && str_contains($androidPower, 'App::later($this->updateScreenState(...));')
    && str_contains($androidPower, 'myphp_set_keep_screen_on($this->awakeCount > 0 ? 1 : 0)'),
    'Android: native idle timer update runs on the pthread stack with the latest request count',
);
