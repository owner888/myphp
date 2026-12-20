<?php

// MyPHP\UndoManager, as Foundation's: an action undoes a change and registers the redo; the actions of a turn of the
// run loop one group (groupsByEvent) or those of beginUndoGrouping()/endUndoGrouping(), nested; a new change clears the
// redos; levelsOfUndo; action names; registration disabled; checkpoints before an undo and the questions.
declare(strict_types=1);

namespace MyPHP\Tests;

use Closure;
use MyPHP\Native\Docs\Host;
use MyPHP\UndoManager;

$later = [];
Host::$later = function (Closure $fn) use (&$later): void {
    $later[] = $fn;
};
$turn = function () use (&$later): void {
    while ($later !== []) {
        array_shift($later)();
    }
};
try {
    $undo = new UndoManager();
    $value = 0;
    $set = function (int $to) use (&$set, &$value, $undo): void {
        $was = $value;
        $value = $to;
        $undo->registerUndo(fn() => $set($was));
    };
    check(!$undo->canUndo && !$undo->canRedo, 'nothing to undo or redo');
    $set(1);
    $set(2);
    $undo->setActionName('Count');
    check($undo->canUndo, 'what this turn registered can be undone before it ends');
    $turn();
    $set(3);
    $turn();
    same('', $undo->undoActionName, 'a group of no name');
    $undo->undo();
    same([2, true], [$value, $undo->canRedo], 'one undo, one turn\'s group');
    same('Count', $undo->undoActionName, 'the name of the group an undo undoes');
    $undo->undo();
    same([0, false], [$value, $undo->canUndo], 'a turn\'s actions undone together, the last first');
    $undo->redo();
    same([2, 'Count'], [$value, $undo->undoActionName], 'a redo puts them again, its name kept');
    $set(5);
    $turn();
    check(!$undo->canRedo, 'a new change clears what could be redone');

    $undo->beginUndoGrouping();
    $set(6);
    $undo->beginUndoGrouping();
    $set(7);
    same(2, $undo->groupingLevel, 'groups nest');
    $undo->endUndoGrouping();
    $undo->endUndoGrouping();
    $undo->undo();
    same(5, $value, 'a nested group undone with the outer one');
    check(dataThrowsUndo(fn() => $undo->endUndoGrouping())
    instanceof \LogicException, 'a group closed that is not open throws');

    $undo->disableUndoRegistration();
    $set(9);
    $undo->enableUndoRegistration();
    $turn();
    $undo->undo();
    same(2, $value, 'a change made while registration is disabled is not undone: the one before it is');

    $limited = new UndoManager();
    $limited->levelsOfUndo = 2;
    $n = 0;
    $bump = function () use (&$bump, &$n, $limited): void {
        $n++;
        $limited->registerUndo(function () use (&$n, &$bump, $limited): void {
            $n--;
            $limited->registerUndo($bump);
        });
    };
    for ($i = 0; $i < 3; $i++) {
        $bump();
        $turn();
    }
    $limited->undo();
    $limited->undo();
    same([1, false], [$n, $limited->canUndo], 'levelsOfUndo: the oldest group dropped');

    $checked = 0;
    $undo->onCheckpoint(function () use (&$checked): void {
        $checked++;
    });
    $before = $checked;
    $undo->canUndo;
    check($checked > $before, 'a checkpoint as canUndo is asked, as Foundation\'s');
    $undo->removeAllActions();
    check(!$undo->canUndo && !$undo->canRedo, 'removeAllActions forgets them all');
} finally {
    Host::$later = null;
}

function dataThrowsUndo(Closure $fn): ?\Throwable
{
    try {
        $fn();
    } catch (\Throwable $e) {
        return $e;
    }
    return null;
}
