<?php

// A database client in the look of Quarry, the open TablePlus alternative:
// the schema tree of a demo "shop" database on the left, its tables as data
// grids in the middle (a table chosen in the tree opens its grid, a row is
// clicked to put the cursor on it, a cell's double-click edits it in the
// file), and an AI assistant panel on the right with a conversation, tool
// calls and a results table. The demo shop's rows are generated; pressing the
// connection pill opens a real SQLite file, whose tables, rows and queries
// the client then shows — and writes back what the developer edits in it.
// Run: myphp run -d macos examples/quarry
declare(strict_types=1);

use MyPHP\{App, Window, WindowOptions};
use MyPHP\UI\Content;

// MyPHP, and its declarative views (VStack, Text…): loaded already in a phone's app, whose launcher loads them
class_exists(\MyPHP\App::class) || (require __DIR__ . '/../../src/autoload.php');

require __DIR__ . '/src/Quarry.php';

$s = new Quarry();
App::setName('Quarry');
App::whenReady(function () use ($s): void {
    $s->window = new Window(new WindowOptions(
        title: 'Quarry — shop (development)',
        width: 1344,
        height: 880,
        minWidth: 960,
        minHeight: 600,
        stateKey: 'quarry',
        titleBarStyle: 'hidden',
        content: Content::file(__DIR__ . '/view.php', $s),
    ));
});
App::run();
