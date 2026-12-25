<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use AVPlayerItem;
use Notification;
use NotificationCenter;

$center = NotificationCenter::default();
$name = AVPlayerItem::didPlayToEndTimeNotification;
$one = new AVPlayerItem(url: 'a');
$two = new AVPlayerItem(url: 'b');
$received = [];
$token = $center->addObserver(forName: $name, object: $one, queue: null, using:
    static function (Notification $note) use (&$received): void {
        $received[] = [$note->name, $note->object, $note->userInfo];
    });
$center->post(name: $name, object: $two);
$center->post(name: 'other', object: $one);
$center->post(name: $name, object: $one, userInfo: ['key' => 1]);
$center->removeObserver($token);
$center->post(name: $name, object: $one);
same([[$name, $one, ['key' => 1]]], $received, 'filter by identity and name, deliver sender and payload, remove by token');

$state = (object) ['item' => $one, 'count' => 0, 'show' => true, 'enabled' => true, 'label' => 0];
$h = new Headless(static function () use ($state, $name, $center) {
    if (!$state->show) {
        return Color(\Color::clear);
    }
    $label = ++$state->label;
    $view = Text('Movie');
    return !$state->enabled ? $view : $view->onReceive(
        $center->publisher(for: $name, object: $state->item),
        perform: static function (Notification $note) use ($state, $label): void {
            ++$state->count;
            $state->latest = $label;
        },
    );
});
$h->frame(4);
$center->post($name, $one);
same([1, $state->label], [$state->count, $state->latest], 'one observer after four frames, always current action');
$state->item = $two;
$h->frame();
$center->post($name, $one);
$center->post($name, $two);
same(2, $state->count, 'same view, new item');
$state->enabled = false;
$h->frame();
$center->post($name, $two);
same(2, $state->count, 'removing just the modifier detaches it');
$state->enabled = true;
$h->frame();
$state->show = false;
$h->frame();
$center->post($name, $two);
same(2, $state->count, 'disappearance cancels delivery');
