<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use AVMediaCharacteristic;
use AVPlayer;
use AVPlayerItem;
use AVPlayerStatus;
use AVQueuePlayer;
use AVURLAsset;
use MyPHP\App;

(static function () {
    $loads = new \ReflectionProperty(App::class, 'whenReady');
    $ready = new \ReflectionProperty(App::class, 'ready');
    $saved = [$loads->getValue(), $ready->getValue()];
    $loads->setValue(null, []);
    $ready->setValue(null, false);
    $prepare = static function () use ($loads): void {
        $jobs = $loads->getValue();
        $loads->setValue(null, []);
        foreach ($jobs as $job) $job();
    };
    try {
        $bad = new AVURLAsset(__DIR__ . '/testdata/absent.mkv');
        foreach ([['not an asset'], [1 => $bad]] as $invalid) {
            try {
                new AVPlayerItem(asset: $bad, fallbackAssets: $invalid);
                check(false, 'invalid fallback list accepted');
            } catch (\InvalidArgumentException) {
                check(true, 'invalid fallback list rejected');
            }
        }
        $last = new AVURLAsset(__DIR__ . '/testdata/also-absent.mp4');
        $item = new AVPlayerItem(asset: $bad, fallbackAssets: [$last]);
        $queue = new AVQueuePlayer([$item, $next = new AVPlayerItem(asset: $bad)]);
        $queue->rate = 1.5;
        $queue->seek(0.6);
        $prepare();
        same([$item, $next], $queue->items(), 'failure did not consume a queue entry');
        same($last, $item->asset, 'the failing URL is replaced on the original item');
        same(AVPlayerStatus::unknown, $queue->status, 'not terminal during retry');
        same(0.6, $queue->currentTime()->seconds, 'pending seek survives');
        same(1.5, $queue->rate, 'play intent survives');
        $prepare();
        same(AVPlayerStatus::failed, $queue->status, 'last failure is terminal');
        same(0.0, $queue->rate, 'failed player is paused');
        same([], $loads->getValue(), 'no retry loop');
        $queue->removeAllItems();
        $queue->insert($item, after: null);
        same($bad, $item->asset, 'reinserting restarts the candidate list');
        $prepare();
        $queue->removeAllItems();
        $prepare();
        same(null, $queue->currentItem, 'removal cancels pending fallback');
        if (PHP_OS_FAMILY !== 'Darwin') return;

        $movie = __DIR__ . '/testdata/clip-subs.mkv';
        $original = new AVURLAsset($movie);
        $backup = new AVURLAsset($movie);
        $item = new AVPlayerItem(asset: $bad, fallbackAssets: [$original, $backup]);
        $player = new AVPlayer(playerItem: $item);
        $player->isMuted = true;
        $player->seek(0.5);
        $prepare();
        $prepare();
        same(AVPlayerStatus::readyToPlay, $player->status, 'missing primary recovers to native MKV playback');
        same(0.0, $player->rate, 'paused preparation does not autoplay');
        check(abs($player->currentTime()->seconds - 0.5) < 0.1, 'initial seek applied on recovery');
        $audio = $original->loadMediaSelectionGroup(AVMediaCharacteristic::audible);
        $subs = $original->loadMediaSelectionGroup(AVMediaCharacteristic::legible);
        $item->select($audio->options[0], in: $audio);
        $item->select($subs->options[1], in: $subs);
        $player->rate = 1.25;
        $decoder = $player->presentation();
        $position = $player->currentTime()->seconds;
        $readError = new \ReflectionProperty($decoder, 'readError');
        $readError->setValue($decoder, 'simulated interrupted transfer');
        (new \ReflectionMethod($decoder, 'tick'))->invoke($decoder);
        same($backup, $item->asset, 'runtime failure moves to next asset');
        check(!$decoder->playing(), 'retired decoder is paused');
        $prepare();
        same(AVPlayerStatus::readyToPlay, $player->status, 'runtime recovery ready');
        check(abs($player->currentTime()->seconds - $position) < 0.15, 'replacement timeline resumed');
        same(1.25, $player->rate, 'runtime recovery restores rate');
        same(0.0, $player->presentation()->volume(), 'mute survives');
        foreach ([[$audio, 0], [$subs, 1]] as [$old, $index]) {
            $new = $backup->loadMediaSelectionGroup($old->characteristic);
            check($new !== $old, 'fresh selection group');
            same($new->options[$index], $item->currentMediaSelection->selectedMediaOption(in: $new), 'track restored');
            try {
                $item->select($old->options[0], in: $old);
                check(false, 'stale group accepted');
            } catch (\InvalidArgumentException) {
                check(true, 'old group rejected');
            }
        }
        try {
            $original->loadMediaSelectionGroup(AVMediaCharacteristic::legible);
            check(false, 'old asset returned new tracks');
        } catch (\LogicException) {
            check(true, 'old asset no longer resolves this item');
        }
        $player->replaceCurrentItem(null);
    } finally {
        $loads->setValue(null, $saved[0]);
        $ready->setValue(null, $saved[1]);
    }
})();