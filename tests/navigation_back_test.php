<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Key, Router, Theme};

$path = new Router();
$path->transition = Router::NONE;
$app = (object) ['hide' => true, 'guard' => false, 'requests' => 0, 'root' => 0, 'fallback' => 0, 'async' => false];
$body = static fn() => NavigationStack($path)(
    Text('Home')->navigationTitle('Home')->onBack(static fn() => $app->root++),
)->navigationDestination('/edit', static function () use ($app) {
    $v = Text('Body')->navigationTitle('Edit')
        ->toolbar(ToolbarItem('leading', static fn() => Text('Custom')))
        ->navigationBarBackButtonHidden($app->hide);
    if ($app->guard) {
        $v->onBack(static function () use ($app): void {
            $app->requests++;
            $app->async = \Fiber::getCurrent() !== null;
        });
    }
    return $v;
});
$h = poseTester($body, $now, 390, 844);
$h->rt->touch = true;
$h->theme = Theme::phone(false);
$h->rt->back = static function () use ($app): void { $app->fallback++; };
$sendBack = static function () use ($h): void {
    $h->input->push(['key', '', Key::BACK, 0, false]);
    $h->frame(3);
};
$sendBack();
same([1, 0], [$app->root, $app->fallback], 'root can intercept Android Back before task backgrounding');
$path->append('/edit');
$h->frame(3);
check($h->byLabel('Back') === null && $h->byText('Custom') !== null, 'hidden chevron leaves room for leading content');
$app->hide = false;
$app->guard = true;
$h->frame(3);
check($h->byLabel('Back') !== null && $h->byText('Custom') === null, 'back button restored dynamically');
$h->clickOn($h->byLabel('Back'));
$h->frame();
same([1, '/edit', true], [$app->requests, $path->path(), $app->async], 'intercept the bar button once in a UI task');
$app->hide = true;
$h->frame(3);
$sendBack();
same([2, '/edit', 0], [$app->requests, $path->path(), $app->fallback], 'hidden button does not suppress the system handler');
$h->shortcut('[', Key::COMMAND);
$h->frame();
same([3, '/edit'], [$app->requests, $path->path()], 'keyboard back uses the same handler');
foreach ([50, 230] as $endX) {
    $h->hover(10, 300);
    $h->press(10, 300);
    foreach ([20, 40, $endX] as $x) {
        $now += 10_000_000;
        $h->drag($x, 300);
    }
    $now += 300_000_000;
    $h->release($endX, 300);
    $now += 2_000_000_000;
    $h->frame(3);
    same([$endX === 50 ? 3 : 4, '/edit'], [$app->requests, $path->path()], 'only a committed swipe requests back');
}
$path->removeLast();
$h->frame();
same(['/', 4], [$path->path(), $app->requests], 'explicit pop bypasses interception after confirmation');
$path->forward();
$h->frame();
$app->guard = false;
$h->frame();
$sendBack();
same(['/', 4, 1], [$path->path(), $app->requests, $app->root], 'removing the handler restores the default pop');
$h = new Headless(fn() => NavigationStack()(Text('Root')));
$h->rt->back = static function () use ($app): void { $app->fallback++; };
$h->frame();
$h->input->push(['key', '', Key::BACK, 0, false]);
$h->frame();
same(1, $app->fallback, 'unguarded root still leaves Android Back to the host');

$pendingBack = (object) ['task' => null, 'calls' => 0];
$path = new Router();
$path->append('/page');
$h = new Headless(fn() => NavigationStack($path)(Text('Index'))
    ->navigationDestination('/page', fn() => Text('Protected')->navigationTitle('Protected'))
    ->onBack(static function () use ($pendingBack, $path): void {
        $pendingBack->calls++;
        $pendingBack->task = \Fiber::getCurrent();
        if (\Fiber::suspend()) {
            $path->removeLast();
        }
    }));
$h->frame();
foreach ([false, true] as $answer) {
    $h->input->push(['key', '', Key::BACK, 0, false]);
    $h->frame();
    $h->input->push(['key', '', Key::BACK, 0, false]);
    $h->frame();
    same($answer ? 2 : 1, $pendingBack->calls, 'repeated Back while awaiting confirmation is consumed');
    $pendingBack->task->resume($answer);
    $h->frame();
    same($answer ? '/' : '/page', $path->path(), 'stack handler can cancel or explicitly pop after confirmation');
}
