<?php

// A terminal app in native UI: the user's shell
// in a window, with the terminal plugin, which emulates it with Ghostty's
// libghostty-vt. The window takes the shell's title and closes when the
// shell exits.
// Run: myphp run -d macos examples/terminal
declare(strict_types=1);

use MyPHP\App;
use MyPHP\Plugins\Terminal\Options;
use MyPHP\Plugins\Terminal\Terminal;
use MyPHP\UI\Content;
use MyPHP\Window;
use MyPHP\WindowOptions;

// MyPHP, and its declarative views (VStack, Text…): loaded already in a phone's app, whose launcher loads them
class_exists(\MyPHP\App::class) || (require __DIR__ . '/../../src/autoload.php');

App::setName('Terminal');
App::whenReady(function () {
    $win = null;
    $term = Terminal::new(new Options(
        onTitle: function (string $title) use (&$win) {
            $win?->setTitle($title);
        },
        onExit: function (int $code) use (&$win) {
            $win?->close();
        },
    ));
    $win = new Window(new WindowOptions(
        title: 'Terminal',
        width: 760,
        height: 480,
        content: Content::file(__DIR__ . '/view.php', $term),
    ));
    $win->on('closed', fn() => $term->close());
});
App::run();
