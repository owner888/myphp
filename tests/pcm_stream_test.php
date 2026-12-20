<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Audio\Mixer;
use MyPHP\Audio\Output;
use MyPHP\Audio\PcmSource;
use MyPHP\Audio\PcmStream;

$source = new PcmSource(1, 8);
same([[], false], $source->read(4), 'no live data is not EOF');
$source->append(pack('v*', 0, 32767, 32768, 65535));
same(4, $source->bufferedFrames(), 'whole PCM16 frames are buffered');
same([[0.0, 32767 / 32768.0, -1.0], false], $source->read(3), 'little-endian signed PCM conversion');
try {
    $source->append("\0");
    check(false, 'incomplete frames refused');
} catch (\InvalidArgumentException) {
    check(true, 'incomplete frames refused');
}
try {
    $source->append(str_repeat("\0", 8));
    check(false, 'backlog refused');
} catch (\OverflowException) {
    check(true, 'backlog refused');
}
$source->finish();
same([[-1 / 32768.0], true], $source->read(4), 'finish drains the queue and marks EOF');
same([[], true], $source->read(4), 'finished source has EOF');
$raw = new PcmSource(1, 8);
$raw->append(pack('v*', 1, 2, 3));
same(pack('v*', 1, 2), $raw->takePCM(2), 'device-bound queue consumes original PCM16 bytes');
same(1, $raw->bufferedFrames(), 'raw and mixer paths share the same bounded read offset');
same(pack('v', 3), $raw->takePCM(4), 'no extra bytes after underrun');

$old = [Output::$testMode, Mixer::$voices, Mixer::$volume, Mixer::$mixed, Mixer::$held, Mixer::$unheard];
Output::$testMode = true;
Mixer::$voices = [];
Mixer::$volume = 1.0;
try {
    $pcm = new PcmStream(24000);
    $pcm->play();
    same(array_fill(0, 256, 0.0), Mixer::mix(128)[0], 'a live stream waits silently');
    check($pcm->playing(), 'underrun did not stop playback');
    $pcm->append(str_repeat(pack('v', 8192), 1024));
    $out = Mixer::mix(512)[0];
    check(
        abs($out[256] - 0.25) < 0.0001 && abs($out[257] - 0.25) < 0.0001,
        '24k mono PCM goes through the 48k stereo mixer',
    );
    Mixer::mix(4096);
    check($pcm->playing(), 'later underrun keeps the player open');
    $pcm->append(str_repeat(pack('v', 16384), 128));
    $pcm->finish();
    check(max(Mixer::mix(512)[0]) > 0.45, 'new samples resume without restarting the player');
    check(!$pcm->playing(), 'finished stream ends once drained');
    $pcm->close();
    same([], Mixer::$voices, 'voice was released');
} finally {
    [Output::$testMode, Mixer::$voices, Mixer::$volume, Mixer::$mixed, Mixer::$held, Mixer::$unheard] = $old;
}
