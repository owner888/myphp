<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use AVPlayer;
use AVURLAsset;
use AVPlayerItem;
use AVPlayerItemStatus;
use AVPlayerStatus;
use AVPlayerTimeControlStatus as Control;
use CMTime;
use MyPHP\App;
use MyPHP\UI\Reactive\{Observer, Scope};

$types = [
    kCMVideoCodecType_H264 => 'avc1', kCMVideoCodecType_HEVC => 'hvc1',
    kCMVideoCodecType_DolbyVisionHEVC => 'dvh1', kCMVideoCodecType_VP9 => 'vp09', kCMVideoCodecType_AV1 => 'av01',
];
if (PHP_OS_FAMILY === 'Darwin') {
    $vt = \FFI::cdef('unsigned char VTIsHardwareDecodeSupported(unsigned int);',
        '/System/Library/Frameworks/VideoToolbox.framework/VideoToolbox');
}
foreach ($types as $codec => $fourCC) {
    same($fourCC, pack('N', $codec), 'CMVideoCodecType ' . $fourCC);
    $supported = VTIsHardwareDecodeSupported($codec);
    if (PHP_OS_FAMILY === 'Darwin') {
        same((bool) $vt->VTIsHardwareDecodeSupported($codec), $supported, 'VideoToolbox reports ' . $fourCC);
    } else {
        check(is_bool($supported), 'hardware availability does not require a player: ' . $fourCC);
    }
}
$time = new CMTime(seconds: 1.25, preferredTimescale: 600);
same([750, 600, 1.25], [$time->value, $time->timescale, $time->seconds], 'CMTime ticks');
same(0.0, CMTime::zero()->seconds, 'seek origin');
same(1.25, (new CMTime(value: 5, timescale: 4))->seconds, 'CMTime(value:timescale:)');
check(CMTime::indefinite()->isIndefinite && is_nan(CMTime::indefinite()->seconds), 'unknown duration is not a zero length film');
$empty = new AVPlayer();
$layer = new \AVPlayerLayer(player: $empty);
$pip = new \AVPictureInPictureController(playerLayer: $layer);
check(!$layer->isReadyForDisplay && !$pip->isPictureInPicturePossible && !$pip->isPictureInPictureActive,
    'PiP needs a real video output');
try {
    $pip->startPictureInPicture();
    check(false, 'no picture should not start PiP');
} catch (\MyPHP\Platform\Unsupported) {
    check(true, 'unavailable PiP is explicit');
}
check(!\AVAudioSession::isSupported(), 'explicit audio category control is iOS-only');
same([null, AVPlayerStatus::unknown, Control::paused, 0.0], [$empty->currentItem, $empty->status, $empty->timeControlStatus, $empty->rate], 'empty player');
foreach ([
    static fn() => new CMTime(seconds: 1, preferredTimescale: 0),
    static fn() => new CMTime(seconds: INF),
    static fn() => new CMTime(value: 1, timescale: 0),
    static fn() => new CMTime(seconds: 2, value: 1, timescale: 2),
    static fn() => VTIsHardwareDecodeSupported(-1),
    static fn() => VTIsHardwareDecodeSupported(0x100000000),
    static fn() => new AVPlayer(url: ''),
    static fn() => new AVURLAsset('a', options: ['unknown' => true]),
    static fn() => new AVURLAsset('a', options: [AVURLAssetHTTPCookiesKey => 'Cookie: a=b']),
    static fn() => new AVURLAsset('a', options: [AVURLAssetHTTPCookiesKey => ['raw']]),
    static fn() => new AVURLAsset('a', options: [AVURLAssetHTTPCookiesKey => [new \MyPHP\Cookie('bad', "a\tb", 'example.org')]]),
    static fn() => new AVURLAsset('a', options: [AVURLAssetHTTPUserAgentKey => null]),
    static fn() => new AVURLAsset('a', options: [AVURLAssetHTTPUserAgentKey => []]),
    static fn() => new AVURLAsset('a', options: [AVURLAssetHTTPUserAgentKey => '']),
    static fn() => new AVURLAsset('a', options: [AVURLAssetHTTPUserAgentKey => "test\r\nX: more"]),
    static fn() => new AVURLAsset('a', options: [AVURLAssetHTTPUserAgentKey => "test\0agent"]),
    static fn() => new AVPlayer(url: 'one', playerItem: new AVPlayerItem(url: 'two')),
    static fn() => $empty->seek(to: CMTime::indefinite()),
    static fn() => $empty->seek(to: -1),
    static fn() => $empty->addBoundaryTimeObserver(forTimes: [], using: static fn() => null),
    static fn() => $empty->addBoundaryTimeObserver(forTimes: [CMTime::indefinite()], using: static fn() => null),
    static fn() => $empty->rate = NAN,
    static fn() => $empty->defaultRate = 0,
    static fn() => $empty->volume = 2,
    static fn() => $empty->addPeriodicTimeObserver(forInterval: 0, using: static fn() => null),
] as $bad) {
    try {
        $bad();
        check(false, 'invalid playback argument accepted');
    } catch (\InvalidArgumentException) {
        check(true, 'invalid playback argument rejected');
    }
}
$options = [AVURLAssetHTTPUserAgentKey => 'MyPHP/Asset'];
same(null, (new AVURLAsset('local.mp4', options: $options))->userAgent, 'local assets ignore HTTP settings');
$asset = new AVURLAsset('https://example.org/video', options: $options);
$options[AVURLAssetHTTPUserAgentKey] = 'Another';
same('MyPHP/Asset', $asset->userAgent, 'the asset snapshots its options without opening the URL');
same(null, (new AVURLAsset($asset->url))->userAgent, 'same URL does not inherit another asset’s agent');
$parameters = (new \ReflectionFunction('VideoPlayer'))->getParameters();
same(['player', 'videoOverlay'], array_map(static fn($p) => $p->name, $parameters), 'only SwiftUI labels');
same('?AVPlayer', (string) $parameters[0]->getType(), 'a single optional timeline');
same([], array_intersect(['open', 'close', 'setSpeed', 'onChange', 'position', 'duration', 'stop', 'playing'],
    get_class_methods(AVPlayer::class)), 'no second set of transport controls');
$h = new Headless(fn() => VideoPlayer(player: null, videoOverlay: fn() => Text('Overlay'))->frame(height: 180));
$h->frame();
check($h->byText('Overlay') !== null && $h->byLabel('Play') === null, 'nil player can show an overlay without controls');
$h->rt->overLayer = true;
$h->paint();
same(1, count($h->rt->overPaints), 'video overlay goes to the transparent Metal pass');
$trailing = new Headless(fn() => VideoPlayer(player: null)(fn() => Text('Preview')));
$trailing->frame();
check($trailing->byText('Preview') !== null, 'SwiftUI trailing videoOverlay');

$queue = new \ReflectionProperty(App::class, 'whenReady');
$ready = new \ReflectionProperty(App::class, 'ready');
$saved = [$queue->getValue(), $ready->getValue()];
$queue->setValue(null, []);
$ready->setValue(null, false);
try {
    $first = new AVPlayerItem(url: 'first.mp4');
    $p = new AVPlayer(playerItem: $first);
    check($p->currentItem === $first, 'AVPlayer(playerItem:) keeps identity');
    check($first->duration->isIndefinite && $first->status === AVPlayerItemStatus::unknown, 'metadata initially unknown');
    try {
        $empty->replaceCurrentItem(with: $first);
        check(false, 'cannot attach an active item twice');
    } catch (\LogicException) {
        same(null, $empty->currentItem, 'failed attachment is atomic');
    }
    $scope = new Scope();
    $scope->begin();
    Observer::run($scope, static fn() => $p->timeControlStatus);
    $p->defaultRate = 1.5;
    $p->play();
    check(!$scope->isClean(), 'external playback transitions wake declarative views');
    same([Control::waitingToPlayAtSpecifiedRate, 1.5], [$p->timeControlStatus, $p->rate], 'play before ready remembers rate');
    $p->seek(to: $time);
    same(1.25, $first->currentTime()->seconds, 'pending seek belongs to item');
    $p->replaceCurrentItem(with: $first);
    same(1.25, $p->currentTime()->seconds, 'replacing with the same item does nothing');
    $p->replaceCurrentItem(with: new AVPlayerItem(url: __DIR__ . '/testdata/clip.mkv'));
    same(0.0, $p->currentTime()->seconds, 'pending seek never leaks into the next film');
    $loads = $queue->getValue();
    $loads[0]();
    same(null, $p->presentation(), 'a stale prelaunch load cannot install its engine');
    $boundary = $p->addBoundaryTimeObserver(forTimes: [$time], using: static fn() => null);
    $p->rate = 0;
    $p->volume = 0.4;
    $p->isMuted = true;
    same([Control::paused, 0.4], [$p->timeControlStatus, $p->volume], 'cancel autoplay without losing volume');
    $token = $p->addPeriodicTimeObserver(forInterval: new CMTime(seconds: 1), queue: null, using: static fn(CMTime $t) => null);
    $p->removeTimeObserver($token);
    try {
        $p->removeTimeObserver($token);
        check(false, 'removed token must not match again');
    } catch (\InvalidArgumentException) {
        check(true, 'removed token no longer valid');
    }
    $custom = new Headless(fn() => VideoPlayer(player: $p, videoOverlay: fn() =>
        Button('Toggle mute', fn() => $p->isMuted = !$p->isMuted)
    )->showsPlaybackControls(false)->frame(height: 180));
    $custom->frame();
    check(!$custom->byLabel('Play'), 'custom controls hide the system bar');
    $custom->clickLabel('Toggle mute');
    check(!$p->isMuted, 'custom overlay receives the tap');

    $bar = new Headless(fn() => VideoPlayer(player: $p, videoOverlay: Text('Lesson'))
        ->playbackControls(fn(AVPlayer $timeline) => Button('Custom mute', fn() => $timeline->isMuted = true))
        ->frame(height: 220), 400, 240);
    $bar->frame();
    check($bar->byLabel('Custom mute')->y > $bar->byText('Lesson')->y && !$bar->byLabel('Mute'),
        'custom transport replaces, rather than duplicates, built-in controls');
    $bar->clickLabel('Custom mute');
    check($p->isMuted, 'transport builder receives the mounted timeline');
    $p->isMuted = false;
    if (PHP_OS_FAMILY === 'Darwin') {
        $loads[1]();
        same(AVPlayerStatus::readyToPlay, $p->status, 'desktop decoder ready');
        $oldEngine = $p->presentation();
        $boundaries = new \ReflectionProperty($oldEngine, 'boundaries');
        same(1, count($boundaries->getValue($oldEngine)), 'queued desktop crossing attaches when ready');
        same(Control::paused, $p->timeControlStatus, 'prepare does not autoplay');
        check($p->currentItem->duration->seconds > 1 && $p->currentItem->presentationSize->width > 0, 'desktop metadata');
        same(0.4, $p->presentation()->volume(), 'stored volume applied when ready');
        $p->seek(to: $time);
        check(abs($p->currentTime()->seconds - 1.25) < 0.1, 'desktop seek');
        $h = new Headless(fn() => VideoPlayer(player: $p, videoOverlay: fn() => Text('Watermark'))->frame(height: 240), 400, 240);
        $h->frame();
        $h->paint();
        same(1, count($h->rt->videoPlaces), 'underlying movie surface placed');
        check($h->byLabel('Play')->y > $h->byText('Watermark')->y, 'bottom controls do not cover the center overlay');
        $h->clickLabel('Full screen');
        $h->frame();
        $h->paint();
        check($p->isFullScreen && $h->byLabel('Exit full screen') && $h->byText('Watermark'), 'full screen retains the overlay and controls');
        same(1, count($h->rt->videoPlaces), 'only one live surface during full screen');
        same([0.0, 0.0, 400.0, 240.0], $h->rt->videoPlaces[0]['frame'], 'full-window surface ignores the inline bounds');
        $h->clickLabel('Exit full screen');
        $h->frame();
        check(!$p->isFullScreen && $h->byLabel('Full screen'), 'exit returns to the embedded transport');
        $h->clickLabel('Mute');
        same(0.0, $p->presentation()->volume(), 'inline mute reaches output');
        $h->frame();
        check($h->byLabel('Unmute') !== null, 'mute state is reflected in control accessibility');
        $p->rate = 1.25;
        check($p->timeControlStatus === Control::playing && $p->presentation()->rate() === 1.25, 'rate starts playback');
        $p->pause();
        same(0.0, $p->rate, 'pause clears effective rate');
        $p->play();
        same(1.5, $p->rate, 'play restores defaultRate');

        [$base, $stop] = rangeServer(__DIR__ . '/testdata');
        $remote = new AVPlayer();
        $default = \MyPHP\Media\HttpBytes::$userAgent;
        try {
            \MyPHP\Media\HttpBytes::$userAgent = 'Other/Player';
            foreach (['clip.mp4', 'hls/master.m3u8', 'hls/fm.m3u8'] as $name) {
                $source = new AVURLAsset("$base/agent/$name", options: [AVURLAssetHTTPUserAgentKey => 'MyPHP/Asset']);
                $remote->replaceCurrentItem(with: new AVPlayerItem(asset: $source));
                $jobs = $queue->getValue();
                end($jobs)();
                same(AVPlayerStatus::readyToPlay, $remote->status, "asset agent on $name and nested requests: " . $remote->error);
            }
            foreach (['clip.mp4', 'hls/fm.m3u8'] as $name) {
                $source = new AVURLAsset("$base/scoped/$name", options: [AVURLAssetHTTPCookiesKey => [
                    new \MyPHP\Cookie('media', 'fixture', '127.0.0.1', '/scoped'),
                ]]);
                $remote->replaceCurrentItem(with: new AVPlayerItem(asset: $source));
                $jobs = $queue->getValue();
                end($jobs)();
                same(AVPlayerStatus::readyToPlay, $remote->status, "cookie-authenticated $name: " . $remote->error);
            }
            same('Other/Player', \MyPHP\Media\HttpBytes::$userAgent, 'per-asset agent leaves the desktop preference intact');
        } finally {
            $remote->replaceCurrentItem(with: null);
            \MyPHP\Media\HttpBytes::$userAgent = $default;
            $stop();
        }

        $sub = new AVPlayerItem(url: __DIR__ . '/testdata/clip-subs.mkv');
        $movie = new AVPlayer(playerItem: $sub);
        $jobs = $queue->getValue();
        end($jobs)();
        $audio = $sub->asset->loadMediaSelectionGroup(for: \AVMediaCharacteristic::audible);
        $captions = $sub->asset->loadMediaSelectionGroup(for: \AVMediaCharacteristic::legible);
        same([1, 2], [count($audio->options), count($captions->options)], 'embedded audio and caption options without sidecars');
        same('eng', $captions->options[1]->extendedLanguageTag, 'source language tag');
        $sub->select($captions->options[0], in: $captions);
        check($sub->currentMediaSelection->selectedMediaOption(in: $captions) === $captions->options[0], 'selection by identity');
        $movie->seek(to: 0.6);
        $subView = new Headless(fn() => VideoPlayer(player: $movie)->frame(height: 200), 360, 240);
        $subView->frame();
        check($subView->byText('第一句 字幕') !== null, 'selected embedded caption on screen');
        foreach ([[$audio->options[0], $captions], [null, $audio]] as [$option, $group]) {
            try {
                $sub->select($option, in: $group);
                check(false, 'invalid track selection');
            } catch (\InvalidArgumentException) {
                check(true, 'reject mixed groups and disabled empty selection');
            }
        }
        $sub->select(null, in: $captions);
        $subView->frame();
        check(!$subView->byText('第一句 字幕'), 'deselect removes captions');
        $movie->replaceCurrentItem(with: null);
    }
    $p->replaceCurrentItem(with: null);
    same([null, Control::paused, 0.0], [$p->currentItem, $p->timeControlStatus, $p->rate], 'nil releases and resets');
    if (PHP_OS_FAMILY === 'Darwin') {
        same([], $boundaries->getValue($oldEngine), 'no callbacks left on detached clock');
        $p->adopt($oldEngine);
        same(1, count($boundaries->getValue($oldEngine)), 'preloaded item reuses the same observer once');
    }
    if (PHP_OS_FAMILY === 'Darwin') {
        $embedded = new Headless(fn() => VideoPlayer(player: $p)
            ->playbackControls(fn(AVPlayer $movie) => Button($movie->isFullScreen ? 'Shrink' : 'Expand',
                fn() => $movie->isFullScreen = !$movie->isFullScreen))
            ->frame(height: 120), 480, 360);
        $embedded->frame();
        $embedded->clickLabel('Expand');
        $embedded->frame();
        $embedded->paint();
        check($embedded->byLabel('Shrink') && count($embedded->rt->videoPlaces) === 1, 'same custom bar in full screen');
        same([0.0, 0.0, 480.0, 360.0], $embedded->rt->videoPlaces[0]['frame'], 'custom full screen is not the inline frame');
        $embedded->clickLabel('Shrink');
        $embedded->frame();
        $embedded->paint();
        same(120.0, $embedded->rt->videoPlaces[0]['frame'][3], 'original video height restored');
    }
    $p->removeTimeObserver($boundary);
    $p->replaceCurrentItem(with: null);
    $empty->replaceCurrentItem(with: $first);
    same($first, $empty->currentItem, 'released item may be reused');
    $empty->replaceCurrentItem(with: null);
    $missing = new AVPlayer(url: __DIR__ . '/testdata/not-here.mkv');
    $loads = $queue->getValue();
    end($loads)();
    check($missing->status === AVPlayerStatus::failed && $missing->error !== null, 'load failure is observable');
    $ref = \WeakReference::create($missing);
    unset($missing);
    same(null, $ref->get(), 'no callback or item retains the player');
} finally {
    $queue->setValue(null, $saved[0]);
    $ready->setValue(null, $saved[1]);
}