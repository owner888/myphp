<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Audio\Device;
use MyPHP\Native\AndroidAudio;
use MyPHP\Platform\Android\Backend;
use MyPHP\Platform\Android\Media;
use MyPHP\Platform\Unsupported;

// Selecting the Android media backend must not load an Android library until audio actually plays.
$backend = new \ReflectionClass(Backend::class)->newInstanceWithoutConstructor();
$media = $backend->media();
check($media instanceof Media, 'Android selects the PCM media backend');
same('AAudio', $media->names()['audio'], 'Android names its native PCM output');
check(is_subclass_of(AndroidAudio::class, Device::class), 'AAudio implements the shared mixer device contract');
try {
    $media->output(true);
    check(false, 'Android does not pretend to support video renderers');
} catch (Unsupported) {
    check(true, 'Android video renderers remain explicitly unsupported');
}
