<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Audio\Capture;
use MyPHP\Audio\CapturePermission;
use MyPHP\Native\AudioQueue;

// Never request permission or open a microphone in a headless test.
if (Capture::supported()) {
    $c = AudioQueue::c();
    $format = $c->new('AudioStreamBasicDescription');
    same(40, \FFI::sizeof($format), 'AudioStreamBasicDescription has the Apple ABI layout');
    check(
        Capture::permission() instanceof CapturePermission,
        'microphone authorization can be read through ObjC/FFI without a prompt',
    );
} else {
    try {
        Capture::permission();
        check(false, 'unsupported capture is explicit');
    } catch (\RuntimeException) {
        check(true, 'unsupported capture is explicit');
    }
}
try {
    Capture::open(0);
    check(false, 'invalid recording format refused before permission');
} catch (\InvalidArgumentException) {
    check(true, 'invalid recording format refused before permission');
}
