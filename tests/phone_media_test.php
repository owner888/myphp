<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Audio\Capture;
use MyPHP\{Camera, Dialog, FileFilter, OpenDialogOptions};
use MyPHP\Media\MobilePlayer;
use MyPHP\Native\Build\AppImage;

$p = new MobilePlayer();
same(['idle', 0.0, 0.0, false], [$p->state(), $p->position(), $p->duration(), $p->isFullScreen()], 'idle native player');
foreach ([
    static fn() => $p->open('', 1),
    static fn() => $p->open('https://example.com', NAN),
    static fn() => $p->seek(-1),
    static fn() => $p->setSpeed(INF),
    static fn() => Camera::capture(0),
    static fn() => Camera::capture(1, -1),
    static fn() => Camera::capture(1, INF),
    static fn() => Camera::capture(2147483648),
    static fn() => Dialog::open(new OpenDialogOptions(filters: [new FileFilter('Photos', ['jpeg'])], maxDimension: 0)),
    static fn() => Dialog::open(new OpenDialogOptions(filters: [new FileFilter('Photos', ['heic'])], quality: NAN)),
    static fn() => Dialog::open(new OpenDialogOptions(filters: [new FileFilter('Photos', ['jpg'])], quality: 1.1)),
    static fn() => Dialog::open(new OpenDialogOptions(filters: [new FileFilter('Movies', ['mp4'])], maxDimension: 640)),
    static fn() => Dialog::open(new OpenDialogOptions(quality: 0.5)),
    static fn() => Capture::record('relative.m4a'),
    static fn() => Capture::record('/missing-folder/file.wav'),
] as $invalid) {
    try {
        $invalid();
        check(false, 'invalid input reached the OS');
    } catch (\InvalidArgumentException) {
        check(true, 'invalid input rejected before accessing a phone');
    }
}
$photos = [];
$picker = PhotosPicker('Choose', selection: $photos, maxDimension: 720, quality: 0.0);
same([720, 0.0], [$picker->maxDimension, $picker->quality], 'photo picker carries the pixel limit and explicit zero quality');
$picker = PhotosPicker('Originals', selection: $photos);
same([null, null], [$picker->maxDimension, $picker->quality], 'default photo selection requests no conversion');
$p->close();
try {
    $p->play();
    check(false, 'cannot start a closed player');
} catch (\LogicException) {
    check(true, 'cannot start a closed player');
}
$rc = new \ReflectionClass(Capture::class);
$capture = $rc->newInstanceWithoutConstructor();
foreach ([[0, 0.0], [16384, 0.5], [-32768, 1.0], [-8192, 0.25]] as [$n, $peak]) {
    $rc->getProperty('last')->setValue($capture, pack('v*', 0, $n, 0));
    same($peak, $capture->level(), 'signed PCM16 peak');
}
$live = new \ReflectionProperty(MobilePlayer::class, 'live');
$live->setValue(null, [12 => \WeakReference::create($p)]);
try {
    MobilePlayer::receive(['id' => 11, 'state' => 'failed', 'error' => 'old item']);
    same('idle', $p->state(), 'an old completion cannot fail a newly opened lesson');
    foreach (['loading', 'ready', 'playing', 'buffering', 'paused', 'ended'] as $state) {
        MobilePlayer::receive(['id' => 12, 'state' => $state]);
        same([$state, $state === 'playing', $state === 'ended'], [$p->state(), $p->playing(), $p->ended()], 'player state');
    }
    MobilePlayer::receive(['id' => 12, 'fullscreen' => true]);
    check($p->isFullScreen() && $p->ended(), 'fullscreen transitions preserve playback state');
    MobilePlayer::receive(['id' => 12, 'state' => 'failed', 'error' => 'offline']);
    same('offline', $p->error(), 'failure reason delivered');
} finally {
    $live->setValue(null, []);
}
$root = dirname(__DIR__);
$android = "$root/bin/template/android";
$java = "$android/src/com/owner888/myphp";
$ios = "$root/src/Platform/iOS/launcher";
$manifest = file_get_contents("$android/AndroidManifest.xml");
check(!str_contains($manifest, 'permission.RECORD_AUDIO') && !str_contains($manifest, 'permission.CAMERA'),
    'the framework does not grant every app sensitive permissions');
check(str_contains($manifest, 'PhotoOutput') && str_contains($manifest, 'android:exported="false"')
    && str_contains(file_get_contents("$java/PhotoOutput.java"), 'if (!uri.equals(active))'),
    'camera grant only exposes the single active output');
$appleLauncher = file_get_contents("$ios/main.m");
$activity = file_get_contents("$java/MyphpActivity.java");
$bridge = file_get_contents("$root/src/Platform/Android/launcher/myphp_launcher.c");
check(str_contains($bridge, '"pickFiles", "([Ljava/lang/String;ZZIID)V"')
    && str_contains($activity, 'int maxDimension, double quality)')
    && str_contains($activity, 'PhoneMedia.photoJpeg('), 'Android picker forwards JPEG options to the camera encoder');
check(str_contains($appleLauncher, 'kCGImageSourceCreateThumbnailWithTransform')
    && str_contains($appleLauncher, 'photoJPEG(photoThumbnail(')
    && str_contains(file_get_contents("$ios/PhoneMedia.h"), 'photoJPEG(photo,'), 'photo picker and camera share iOS JPEG output');
$commands = ['camera', 'permission', 'request', 'input', 'inputEnd', 'record', 'finish', 'level', 'discard',
    'open', 'play', 'pause', 'seek', 'position', 'duration', 'speed', 'place', 'fullscreen', 'close'];
$apple = file_get_contents("$ios/PhoneMedia.h") . file_get_contents("$ios/PhonePlayer.h");
$droid = file_get_contents("$java/PhoneMedia.java") . file_get_contents("$java/PhonePlayer.java");
check(str_contains($apple, 'AVAudioSessionCategoryPlayback') && str_contains($apple, 'AVAudioSessionCategoryPlayAndRecord')
    && str_contains($apple, 'self.ready && [self activateAudio]') && str_contains($apple, 'endPlayback();'),
    'iOS selects Playback before setting the player rate, keeping simultaneous input in PlayAndRecord');
$queue = file_get_contents("$root/src/Native/AudioQueue.php");
foreach (['output', 'outputEnd'] as $op) {
    check(str_contains($queue, "PhoneMedia::call('$op')") && str_contains($apple, '@"' . $op . '"'), "iOS mixer: $op");
}
foreach ($commands as $op) {
    check(str_contains($apple, '@"' . $op . '"') && str_contains($droid, '"' . $op . '"'), "phone command: $op");
}
check(!AppImage::keepFrameworkFile('Platform/iOS/launcher/PhoneMedia.h', 'ios'), 'compiled launcher headers stay out of PHP image');
$project = sys_get_temp_dir() . '/phone-media-' . bin2hex(random_bytes(6));
mkdir("$project/res", 0700, true);
try {
    $package = static function ($domains) use ($root, $project, $android): int {
        file_put_contents("$project/myphp.json", json_encode(['android' => ['cleartextDomains' => $domains]]));
        $cmd = [PHP_BINARY, "$root/scripts/android-manifest.php", $project, 'com.example.lesson', $android, $project];
        exec(implode(' ', array_map(escapeshellarg(...), $cmd)) . ' 2>&1', $log, $code);
        return $code;
    };
    same(0, $package([]), 'default network policy');
    $generated = file_get_contents("$project/AndroidManifest.xml");
    check(!str_contains($generated, 'networkSecurityConfig') && str_contains($generated, 'com.example.lesson.myphp.camera'),
        'camera grant is scoped to the packaged ID and HTTP is not enabled by default');
    same(0, $package(['lessons.example.org']), 'opt in for a particular media host');
    $policy = file_get_contents("$project/res/xml/myphp_network.xml");
    check(str_contains($policy, 'includeSubdomains="false">lessons.example.org<')
        && str_contains($policy, '<base-config cleartextTrafficPermitted="false"'), 'HTTP exception is exact');
    foreach (['all', ['*'], ['https://example.org'], ['example.org:81'], ['</domain>']] as $invalid) {
        same(1, $package($invalid), 'reject invalid HTTP policy');
    }
} finally {
    removeTree($project);
}
$pack = file_get_contents("$root/scripts/package-ios-app.sh");
check(str_contains($pack, '_myphp_ext_*') && str_contains($pack, 'swiftc -target "$IOS_TARGET"')
    && str_contains($pack, 'MYPHP_IOS_NATIVE'), 'application native sources share the launcher target and export C entry points');
