<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use AVAsset;
use AVURLAsset;
use AVPlayer;
use AVPlayerItem;
use AVQueuePlayer;
use AVPlayerLooper;
use AVPlayerLooperStatus;
use MyPHP\App;

$asset = new AVURLAsset(url: __DIR__ . '/testdata/clip.mp4');
$a = new AVPlayerItem(asset: $asset);
$b = new AVPlayerItem(asset: $asset);
$c = new AVPlayerItem(url: $asset->url);
check($asset instanceof AVAsset && $a->asset === $asset && $asset->duration->isIndefinite, 'asset identity and lazy load');
foreach ([static fn() => new AVPlayerItem(), static fn() => new AVPlayerItem(url: 'f', asset: $asset)] as $invalid) {
    try {
        $invalid();
        check(false, 'expected one source');
    } catch (\InvalidArgumentException) {
        check(true, 'exactly one item source required');
    }
}
$q = new AVQueuePlayer(items: [$a, $b]);
check($q instanceof AVPlayer && $q->currentItem === $a, 'a queue is a player');
check(!$q->canInsert($a, after: null) && !$q->canInsert($c, after: $c), 'reject duplicate or missing predecessor');
check($q->canInsert($c, after: $a), 'insert after a member');
$q->insert($c, after: $a);
check($q->items() === [$a, $c, $b], 'order includes current item');
try {
    new AVPlayer(playerItem: $c);
    check(false, 'pending items are owned');
} catch (\LogicException) {
    check($q->items() === [$a, $c, $b], 'failed attachment leaves queue intact');
}
$q->seek(to: 1);
same(0.0, $b->currentTime()->seconds, 'pending item has no active clock');
$q->remove($c);
$q->replaceCurrentItem(with: $c);
check($q->items() === [$c, $b], 'replacement preserves the tail');
$q->replaceCurrentItem(with: null);
check($q->items() === [$b], 'nil removes just the head');
$q->insert($a, after: null);
$q->remove($b);
check($q->items() === [$a], 'removing the head advances');
$loop = new AVPlayerLooper(player: $q, templateItem: $b);
$replicas = $loop->loopingPlayerItems;
check($q->items() === [...$replicas, $a] && count($replicas) === 3, 'replicas precede earlier entries');
check(!in_array($b, $replicas, true) && $replicas[0]->asset === $asset, 'template is independent, asset shared');
$q->advanceAfterEnd($replicas[0]);
same(1, $loop->loopCount, 'successful crossing advances loop count');
check($q->items() === [$replicas[1], $replicas[2], $replicas[0], $a], 'rotate in front of original queue');
$loop->disableLooping();
check($loop->status === AVPlayerLooperStatus::cancelled && $q->items() === [$replicas[1], $a], 'disable drains current iteration');
$q->removeAllItems();
check($q->items() === [] && $q->currentItem === null && $q->rate === 0.0 && $q->canInsert($a, after: null), 'clear releases every item');
$loop = new AVPlayerLooper(player: $q, templateItem: $b);
unset($loop);
same(1, count($q->items()), 'queue does not retain the looper');
$q->removeAllItems();
