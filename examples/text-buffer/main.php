<?php

// A large editable document in an indexed text buffer (the reference implementation's
// examples/text-buffer): 100 000 lines, with emoji and right-to-left text.
// Run: myphp run -d macos examples/text-buffer
declare(strict_types=1);

use MyPHP\App;
use MyPHP\Menu;
use MyPHP\MenuItem;
use MyPHP\UI\Content;
use MyPHP\UI\TextBuffer;
use MyPHP\Window;
use MyPHP\WindowOptions;

// MyPHP, and its declarative views (VStack, Text…): loaded already in a phone's app, whose launcher loads them
class_exists(\MyPHP\App::class) || (require __DIR__ . '/../../src/autoload.php');

function document(int $lines): TextBuffer
{
    $source = '';
    for ($i = 1; $i <= $lines; $i++) {
        $source .= "Line $i: editable text, 😀, العربية, עברית\n";
    }
    return new TextBuffer($source);
}

$s = document((int) ($argv[1] ?? 100000));
App::setName('Text buffer');
App::whenReady(function () use ($s) {
    App::setMenu(new Menu([new MenuItem(role: 'appMenu'), new MenuItem(role: 'editMenu')]));
    new Window(new WindowOptions(
        title: 'Indexed text buffer',
        width: 900,
        height: 650,
        content: Content::file(__DIR__ . '/view.php', $s),
    ));
});
App::run();
