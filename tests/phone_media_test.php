<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Audio\Capture;
use MyPHP\{Camera, Dialog, FileFilter, OpenDialogOptions};
use AVPlayer;
use MyPHP\Native\PhonePlayback;
use MyPHP\Native\Build\AppImage;

same([], AVPlayer::availableHDRModes(), 'no phone modes advertised on desktop');
$p = new AVPlayer();
same([null, 0.0, 0.0], [$p->currentItem, $p->currentTime()->seconds, $p->rate], 'idle timeline');
foreach ([
    static fn() => new AVPlayer(url: ''),
    static fn() => $p->seek(to: NAN),
    static fn() => $p->seek(to: -1),
    static fn() => $p->rate = INF,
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
$p->play();
same(0.0, $p->rate, 'no item cannot start');
$rc = new \ReflectionClass(Capture::class);
$capture = $rc->newInstanceWithoutConstructor();
foreach ([[0, 0.0], [16384, 0.5], [-32768, 1.0], [-8192, 0.25]] as [$n, $peak]) {
    $rc->getProperty('last')->setValue($capture, pack('v*', 0, $n, 0));
    same($peak, $capture->level(), 'signed PCM16 peak');
}
$peer = (new \ReflectionClass(PhonePlayback::class))->newInstanceWithoutConstructor();
$reply = null;
(new \ReflectionProperty(PhonePlayback::class, 'event'))->setValue($peer,
    static function (string $event) use (&$reply): void { $reply = $event; });
$live = new \ReflectionProperty(PhonePlayback::class, 'live');
$live->setValue(null, [12 => \WeakReference::create($peer)]);
try {
    PhonePlayback::receive(['id' => 11, 'fullscreen' => true]);
    check(!$peer->fullscreen, 'a stale native reply cannot change the new presentation');
    PhonePlayback::receive(['id' => 12, 'fullscreen' => true]);
    check($peer->fullscreen, 'full-screen presentation is tracked independently of the timeline');
    PhonePlayback::receive(['id' => 12, 'fullscreen' => false]);
    check(!$peer->fullscreen && $reply === 'exitFullScreen', 'the same surface returns to inline playback');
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
    'hdrModes', 'size', 'volume', 'open', 'play', 'pause', 'seek', 'position', 'duration', 'speed', 'place', 'fullscreen', 'boundary', 'removeBoundary', 'mediaGroup', 'selectedOption', 'selectOption',
    'displayReady', 'pip', 'pipSupported', 'pipPossible', 'pipActive', 'close'];
$apple = file_get_contents("$ios/PhoneMedia.h") . file_get_contents("$ios/PhonePlayer.h");
$droid = file_get_contents("$java/PhoneMedia.java") . file_get_contents("$java/PhonePlayer.java");
check(str_contains($apple, 'AVAudioSessionCategoryPlayback') && str_contains($apple, 'AVAudioSessionCategoryPlayAndRecord')
    && str_contains($apple, 'self.ready && [self activateAudio]') && str_contains($apple, 'endPlayback();'),
    'iOS selects Playback before setting the player rate, keeping simultaneous input in PlayAndRecord');
check(str_contains($apple, 'options[AVURLAssetHTTPUserAgentKey]') && str_contains($apple, 'playerItemWithAsset:asset')
    && str_contains($droid, 'player.setDataSource(app, android.net.Uri.parse(source),')
    && str_contains($droid, 'Collections.singletonMap("User-Agent", req.getString("userAgent"))'),
    'both native players configure User-Agent on the individual source');
check(str_contains($apple, 'options[AVURLAssetHTTPCookiesKey] = cookies')
    && !str_contains($apple, 'sharedHTTPCookieStorage'), 'use Apple per-asset cookies');
check(str_contains($droid, 'MEDIA_TRACK_TYPE_SUBTITLE') && str_contains($droid, 'setOnSubtitleDataListener')
    && str_contains($droid, 'sample.getTrackIndex() != subtitleIndex')
    && str_contains($droid, 'p.player.getSelectedTrack(type) != index'),
    'Android filters text samples by selected track and verifies native audio choices');
$scoped = file_get_contents("$java/PhoneAssetSource.java");
check(str_contains($scoped, 'isCleartextTrafficPermitted(MediaHls.HOST)')
    && str_contains($droid, 'else player.setDataSource(playlist);')
    && str_contains($scoped, 'if (relay != null) relay.close();'),
    'only explicitly permitted scoped HLS uses a per-asset loopback URL, released with the player');
check(str_contains(file_get_contents("$root/src/Native/PhonePlayback.php"), "'openScoped'")
    && str_contains($droid, '"openScoped".equals(op)') && str_contains($droid, 'player.setDataSource(source);')
    && str_contains($scoped, 'extends MediaDataSource') && str_contains($scoped, 'engine(app).openConnection(url)')
    && str_contains($scoped, 'isCleartextTrafficPermitted(url.getHost())')
    && !str_contains($scoped . $droid, 'CookieHandler.setDefault'), 'native Android reader avoids shared credentials');
check(str_contains($droid, 'SdkExtensions.getExtensionVersion(31) < 7')
    && str_contains($droid, "closeSource();\n        player.release();"), 'guard the system HTTP API and unblock reads before release');
check(str_contains($apple, 'item.appliesPerFrameHDRDisplayMetadata = YES')
    && str_contains($apple, 'playerWithPlayerItem:item')
    && !str_contains($apple, 'self.layer.preferredDynamicRange =')
    && str_contains($apple, 'self.controller.preferredDisplayDynamicRange = AVDisplayDynamicRangeHigh'),
    'AVPlayer keeps per-frame metadata and the inline range, and opts into high range in full screen');
check(str_contains($droid, 'MediaCodecList.REGULAR_CODECS') && str_contains($droid, 'info.isEncoder() || !info.isHardwareAccelerated()')
    && str_contains($droid, '"hardwareCodecs".equals(op)'), 'Android queries the available hardware decoders, not display modes');
check(str_contains($droid, 'alternate && source.startsWith("/")') && str_contains($droid, 'extractor.setDataSource(input.getFD())')
    && str_contains($droid, 'finally { extractor.release(); }') && str_contains($droid, 'MEDIA_INFO_VIDEO_NOT_PLAYING'),
    'local Matroska fallback only checks files, never reopens a protected URL');
check(str_contains($apple, 'p.layer.readyForDisplay && p.clip.window')
    && str_contains($droid, 'return displayReady() && full == null && pip == null')
    && str_contains($droid, 'video.getHolder().getSurface().isValid()'), 'PiP requires a usable attached native surface');
check(str_contains($apple, 'AVPlayer.eligibleForHDRPlayback') && str_contains($droid, 'display.getHdrCapabilities()'),
    'query platform HDR modes before opening an item');
foreach (['HDR10' => 'HDR10', 'HLG' => 'HLG', 'DolbyVision' => 'Dolby Vision'] as $flag => $label) {
    $androidFlag = $flag === 'DolbyVision' ? 'DOLBY_VISION' : $flag;
    check(str_contains($apple, "AVPlayerHDRMode$flag) [modes addObject:@\"$label\"]")
        && str_contains($droid, "HDR_TYPE_$androidFlag: modes.put(\"$label\")"), "same display label: $label");
}
check(str_contains($droid, 'HDR_TYPE_HDR10_PLUS: modes.put("HDR10+")'), 'Android reports HDR10+ separately');
check(str_contains($activity, 'surfaceView.setZOrderMediaOverlay(true)')
    && str_contains($activity, 'PixelFormat.RGBA_8888')
    && str_contains($droid, 'player.setDisplay(holder)')
    && str_contains($droid, 'player.setDisplay(null)')
    && str_contains($droid, 'getHolder().removeCallback(this)'), 'direct video below translucent EGL, detached before release');
check(!str_contains($droid, 'TextureView') && str_contains($droid, 'nativeBar != box.isClickable()')
    && str_contains($droid, 'box.setClickable(nativeBar)'), 'GPU controls get touches; clipping never flattens HDR into a texture');
check(
    str_contains($apple, 'current_host()->view insertSubview:self.clip belowSubview:current_host()->over_view'),
    'Apple controls draw above the AVPlayerLayer',
);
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
    exec('javac -version 2>&1', $jdk, $exit);
    if ($exit === 0 && preg_match('/javac (\d+)/', implode("\n", $jdk), $version) && (int) $version[1] >= 17) {
        $compile = ['javac', '-d', $project, "$java/CaptionClock.java", __DIR__ . '/testdata/CaptionClockTest.java',
            "$java/MediaRequests.java", "$java/MediaRanges.java", "$java/MediaHls.java",
            __DIR__ . '/testdata/MediaRangesTest.java', __DIR__ . '/testdata/MediaHlsTest.java'];
        $run = ['java', '-ea', '-cp', $project];
        foreach ([$compile, [...$run, 'com.owner888.myphp.CaptionClockTest'],
            [...$run, 'com.owner888.myphp.MediaRangesTest'], [...$run, 'com.owner888.myphp.MediaHlsTest']] as $cmd) {
            $output = [];
            exec(implode(' ', array_map(escapeshellarg(...), $cmd)) . ' 2>&1', $output, $exit);
            same(0, $exit, "Android media reader (" . basename(end($cmd)) . "): " . implode("\n", $output));
            if ($exit !== 0) break;
        }
    }
    $package = static function ($domains, $pip = false) use ($root, $project, $android): int {
        file_put_contents("$project/myphp.json", json_encode(['android' => ['cleartextDomains' => $domains, 'pictureInPicture' => $pip]]));
        $cmd = [PHP_BINARY, "$root/scripts/android-manifest.php", $project, 'com.example.lesson', $android, $project];
        exec(implode(' ', array_map(escapeshellarg(...), $cmd)) . ' 2>&1', $log, $code);
        return $code;
    };
    same(0, $package([]), 'default network policy');
    $generated = file_get_contents("$project/AndroidManifest.xml");
    check(!str_contains($generated, 'networkSecurityConfig') && str_contains($generated, 'com.example.lesson.myphp.camera'),
        'camera grant is scoped to the packaged ID and HTTP is not enabled by default');
    check(!str_contains($generated, 'supportsPictureInPicture'), 'PiP is opt-in, not a launcher default');
    same(0, $package([], true), 'enable picture in picture');
    $pipManifest = file_get_contents("$project/AndroidManifest.xml");
    check(str_contains($pipManifest, 'android:supportsPictureInPicture="true"') &&
        str_contains($pipManifest, 'android:name="myphp.pictureInPicture"'), 'activity flags and capability query agree');
    same(1, $package([], 'yes'), 'reject string opt-in');
    same(0, $package(['127.0.0.1']), 'protected HLS can request an exact loopback exception');
    $localPolicy = file_get_contents("$project/res/xml/myphp_network.xml");
    check(str_contains($localPolicy, 'includeSubdomains="false">127.0.0.1<')
        && str_contains($localPolicy, '<base-config cleartextTrafficPermitted="false"'), 'the base HTTP policy stays closed');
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
