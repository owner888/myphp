<?php

// Builds data-notes' view headless, with no window or display, over a store in memory, and drives it as a user
// would: php -d ffi.enable=1 examples/data-notes/tests/ui_test.php
declare(strict_types=1);

$framework = getenv('MYPHP_HOME') ?: dirname(__DIR__, 3); // the checkout this example is in
require "$framework/tests/Headless.php";
require __DIR__ . '/../src/Folder.php';
require __DIR__ . '/../src/Note.php';
require __DIR__ . '/../src/Notes.php';

use MyPHP\Data\ModelConfiguration;
use MyPHP\Data\ModelContainer;
use MyPHP\Plugins\Sqlite\Sqlite;
use MyPHP\Tests\Headless;
use MyPHP\UI\Content;

use function MyPHP\Tests\check;
use function MyPHP\Tests\same;

try {
    Sqlite::load();
} catch (\Throwable $e) {
    echo "  skipped: sqlite: {$e->getMessage()}\n";
    exit(0);
}

$c = new ModelContainer(for: [Note::class], configuration: new ModelConfiguration(isStoredInMemoryOnly: true));
$ctx = new MyPHP\Data\ModelContext($c); // saved by the test, not a run loop's turns
$ctx->undoManager = MyPHP\App::undoManager(); // as main.php's isUndoEnabled
$turns = []; // the run loop's turns, which close an undo's group: run by the test
MyPHP\Native\Docs\Host::$later = function (Closure $fn) use (&$turns): void {
    $turns[] = $fn;
};
$s = new Notes($ctx);
$h = new Headless(Content::file(__DIR__ . '/../view.php', $s)->view, 900, 640);
$h->frame();
check($h->byText('No notes') !== null, 'no notes at first');

// A note: New makes it and shows it; its title shows in the sidebar once saved.
$h->clickLabel('New note');
$h->frame();
$s->current()->title = 'Milk';
$ctx->save();
$h->frame();
check($h->byText('Milk') !== null, 'the new note in the sidebar: ' . json_encode($h->texts()));

// A folder: made, chosen, a note made in it; All Notes shows both, the folder its own.
$s->folderName = 'Shopping';
$s->addFolder();
$h->frame();
same('Shopping', $s->folder()?->name, 'the new folder is chosen');
$h->clickLabel('New note');
$h->frame();
$s->current()->title = 'Bread';
$ctx->save();
$h->frame();
same(['Bread'], array_map(fn(Note $n) => $n->title, $s->notes->results), 'the folder shows its notes');
$s->folderId = 0;
$h->frame();
same(['Bread', 'Milk'], array_map(fn(Note $n) => $n->title, $s->notes->results), 'all the notes, newest first');

// Moving a note to the folder, then deleting the folder: its notes go with it.
$milk = $s->notes->results[1];
$s->move($milk, $s->folders->results[0]->id);
$h->frame();
same(2, count($s->folders->results[0]->notes), 'moved, the folder has both');
$s->folderId = $s->folders->results[0]->id;
while ($turns !== []) {
    array_shift($turns)();
}
$s->deleteFolder();
$h->frame();
same([[], [], 0], [$s->folders->results, $s->notes->results, $s->folderId], 'the folder deleted, with its notes');

// The Edit menu's Undo: the folder back, its notes in it.
$h->input->push(['edit', 'undo']);
$h->frame();
$ctx->save();
$h->frame();
same(
    ['Shopping', 2],
    [$s->folders->results[0]->name ?? null, count($s->notes->results)],
    'Undo: the folder deleted back, with its notes',
);

exit(empty($GLOBALS['failures']) ? 0 : 1);
