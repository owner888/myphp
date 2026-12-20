<?php

// Notes kept by MyPHP\Data, the models of SwiftData over SQLite: Note is a
// #[Model] in a Folder (a relationship: deleting a folder deletes its notes),
// the container keeps them in default.store in the app's folder of user data,
// the sidebar is a Query of the notes of the folder chosen, newest first,
// filtered by the search field, and the main context saves the edits itself;
// the Edit menu's Undo takes back a note or a folder deleted, an edit, a move
// (isUndoEnabled).
// Run: myphp run -d macos examples/data-notes
declare(strict_types=1);

use MyPHP\App;
use MyPHP\Data\ModelContainer;
use MyPHP\UI\Content;
use MyPHP\Window;
use MyPHP\WindowOptions;

// MyPHP, and its declarative views (VStack, Text…): loaded already in a phone's app, whose launcher loads them
class_exists(\MyPHP\App::class) || (require __DIR__ . '/../../src/autoload.php');
require __DIR__ . '/src/Folder.php';
require __DIR__ . '/src/Note.php';
require __DIR__ . '/src/Notes.php';

App::setName('Data Notes'); // before the container, whose store is in the app's folder of user data
App::whenReady(function () {
    $s = new Notes(new ModelContainer(for: [Note::class], isUndoEnabled: true)->mainContext);
    new Window(new WindowOptions(
        title: 'Notes',
        width: 860,
        height: 560,
        minWidth: 520,
        minHeight: 360,
        stateKey: 'data-notes',
        content: Content::file(__DIR__ . '/view.php', $s),
    ));
});
App::run();
