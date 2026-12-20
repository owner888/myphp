<?php

// A counter in native UI: a window MyPHP
// draws itself from PHP, with no web page. The arrow keys count too.
// Run: myphp run -d macos examples/counter-native
declare(strict_types=1);

use MyPHP\App;
use MyPHP\UI\Content;
use MyPHP\Window;
use MyPHP\WindowOptions;

// MyPHP, and its declarative views (VStack, Text…): loaded already in a phone's app, whose launcher loads them
class_exists(\MyPHP\App::class) || (require __DIR__ . '/../../src/autoload.php');

/** The state the window shows. */
final class Counter
{
    public int $n = 0;
}

$s = new Counter();
App::setName('Counter');
App::whenReady(function () use ($s) {
    new Window(new WindowOptions(
        title: 'Counter',
        width: 360,
        height: 260,
        content: Content::file(__DIR__ . '/view.php', $s),
    ));
});
App::run();
