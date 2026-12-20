<?php

declare(strict_types=1);

namespace MyPHP;

use Closure;
use LogicException;
use MyPHP\Native\Docs\Host;

/**
 * What undo and redo undo, as Foundation's UndoManager: an action registered
 * is a function that puts back what a change changed, and registers the one
 * that puts it again, which a redo runs. The actions registered within a
 * turn of the run loop are one group, which one undo undoes
 * ($groupsByEvent), or those between beginUndoGrouping() and
 * endUndoGrouping(). A new action clears what can be redone.
 *
 * App::undoManager() is the app's, which the Edit menu's Undo and Redo (⌘Z,
 * ⇧⌘Z; Ctrl+Z, Ctrl+Y) act on when the focus is on no text field, as SwiftUI's
 * @Environment(\.undoManager); a ModelContainer(isUndoEnabled: true)'s main
 * context registers its changes there, as SwiftData's.
 *
 *     $undo = App::undoManager();
 *     $old = $this->color;
 *     $this->color = $new;
 *     $undo->registerUndo(function () use ($old) { $this->setColor($old); }); // setColor registers its own undo: the redo
 *     $undo->setActionName('Color');
 */
final class UndoManager
{
    /** Whether the actions registered within a turn of the run loop are a group of their own, opened by the first. */
    public bool $groupsByEvent = true;
    /** How many groups it keeps to undo, the oldest dropped; 0 for no limit. */
    public int $levelsOfUndo = 0;
    /** Whether an undo is running: what it registers is a redo. */
    public private(set) bool $isUndoing = false;
    /** Whether a redo is running: what it registers is an undo again. */
    public private(set) bool $isRedoing = false;
    /** How deep the groups opened and not closed go. */
    public private(set) int $groupingLevel = 0;

    /** Whether there is a group to undo (after a checkpoint, as Foundation's). */
    public bool $canUndo {
        get {
            $this->checkpoint();
            return $this->undoStack !== [] || $this->open !== null && $this->open['actions'] !== [];
        }
    }

    /** Whether there is a group to redo. */
    public bool $canRedo {
        get {
            $this->checkpoint();
            return $this->redoStack !== [];
        }
    }

    /** The name of the group an undo undoes ('Typing', 'Delete Note'), '' when none was set. */
    public string $undoActionName {
        get => ($this->open ?? end($this->undoStack) ?: ['name' => ''])['name'];
    }

    /** The name of the group a redo redoes. */
    public string $redoActionName {
        get => (end($this->redoStack) ?: ['name' => ''])['name'];
    }

    /** @var list<array{actions: list<Closure>, name: string}> */
    private array $undoStack = [];
    /** @var list<array{actions: list<Closure>, name: string}> */
    private array $redoStack = [];
    /** @var ?array{actions: list<Closure>, name: string} the group being registered into */
    private ?array $open = null;
    /** Whether the open group is the run loop turn's, closed as it ends. */
    private bool $byEvent = false;
    private int $disabled = 0;
    private bool $checking = false;
    /** @var list<Closure(): void> */
    private array $checkpoints = [];

    /**
     * Registers $handler, which undoes a change: it runs on undo, and what it registers then is the redo. Outside a
     * group, it opens one for this turn of the run loop ($groupsByEvent).
     */
    public function registerUndo(Closure $handler): void
    {
        if ($this->disabled > 0) {
            return;
        }
        if ($this->open === null) {
            if (!$this->groupsByEvent || $this->isUndoing || $this->isRedoing) {
                throw new LogicException('undo: an action is registered within a group: beginUndoGrouping() first');
            }
            $this->beginUndoGrouping();
            $this->byEvent = true;
            Host::later(function (): void {
                if ($this->byEvent && $this->groupingLevel === 1) {
                    $this->byEvent = false;
                    $this->endUndoGrouping();
                }
            });
        }
        $this->open['actions'][] = $handler;
    }

    /** Names the group being registered, or the last one: the menu's "Undo $name". */
    public function setActionName(string $name): void
    {
        if ($this->open !== null) {
            $this->open['name'] = $name;
        } elseif ($this->undoStack !== []) {
            $this->undoStack[array_key_last($this->undoStack)]['name'] = $name;
        }
    }

    /** Opens a group: the actions registered until endUndoGrouping() are undone together; groups nest into the outer one. */
    public function beginUndoGrouping(): void
    {
        if ($this->groupingLevel === 0) {
            $this->checkpoint(); // what it registers opens this turn's group, which this one is then in, as Foundation's
        }
        if ($this->groupingLevel === 0) {
            $this->open = ['actions' => [], 'name' => ''];
        }
        $this->groupingLevel++;
    }

    /** Closes the group beginUndoGrouping() opened; the outermost goes on the stack, unless it is empty. */
    public function endUndoGrouping(): void
    {
        if ($this->groupingLevel === 0) {
            throw new LogicException('undo: endUndoGrouping() with no group open');
        }
        if ($this->groupingLevel === 1) {
            $this->checkpoint();
        }
        if (--$this->groupingLevel > 0) {
            return;
        }
        $group = $this->open;
        $this->open = null;
        $this->byEvent = false;
        if ($group['actions'] === []) {
            return;
        }
        if ($this->isUndoing) {
            $this->redoStack[] = $group;
            return;
        }
        $this->undoStack[] = $group;
        if (!$this->isRedoing) {
            $this->redoStack = []; // a new change: what was undone cannot be redone
        }
        if ($this->levelsOfUndo > 0 && count($this->undoStack) > $this->levelsOfUndo) {
            array_shift($this->undoStack);
        }
    }

    /** Undoes the last group, its actions last first; what they register is the group a redo runs. */
    public function undo(): void
    {
        $this->checkpoint();
        if ($this->open !== null && $this->byEvent && $this->groupingLevel === 1) {
            $this->byEvent = false;
            $this->endUndoGrouping(); // this turn's group: undone too
        }
        if ($this->groupingLevel > 0) {
            throw new LogicException('undo: undo() within a group: endUndoGrouping() first');
        }
        $group = array_pop($this->undoStack) ?? throw new LogicException('undo: nothing to undo');
        $this->run($group, undoing: true);
    }

    /** Redoes the last group undone. */
    public function redo(): void
    {
        $this->checkpoint();
        if ($this->groupingLevel > 0) {
            throw new LogicException('undo: redo() within a group: endUndoGrouping() first');
        }
        $group = array_pop($this->redoStack) ?? throw new LogicException('undo: nothing to redo');
        $this->run($group, undoing: false);
    }

    /** Forgets every action, to undo and to redo. */
    public function removeAllActions(): void
    {
        $this->undoStack = $this->redoStack = [];
        if ($this->open !== null) {
            $this->open['actions'] = [];
        }
    }

    /** Stops registering actions until enableUndoRegistration(), as while a change is made that is not to be undone. */
    public function disableUndoRegistration(): void
    {
        $this->disabled++;
    }

    public function enableUndoRegistration(): void
    {
        if ($this->disabled === 0) {
            throw new LogicException('undo: enableUndoRegistration() with registration enabled');
        }
        $this->disabled--;
    }

    /** Whether actions are registered (enableUndoRegistration()'s and disableUndoRegistration()'s). */
    public function isUndoRegistrationEnabled(): bool
    {
        return $this->disabled === 0;
    }

    /**
     * Has what keeps changes it registers late register them now, as Foundation's checkpoint notification: a model
     * context registers its models' properties changed since. It comes before an undo, a redo, a group and the
     * questions canUndo and canRedo, and as the window takes a click or moves the focus.
     */
    public function checkpoint(): void
    {
        if ($this->checking || $this->isUndoing || $this->isRedoing) {
            return; // an undo's actions put back what they register themselves
        }
        $this->checking = true;
        try {
            foreach ($this->checkpoints as $fn) {
                $fn();
            }
        } finally {
            $this->checking = false;
        }
    }

    /** @internal Calls $fn at each checkpoint, as Core Data's context observes Foundation's notification. @param Closure(): void $fn */
    public function onCheckpoint(Closure $fn): void
    {
        $this->checkpoints[] = $fn;
    }

    /** @param array{actions: list<Closure>, name: string} $group */
    private function run(array $group, bool $undoing): void
    {
        $undoing ? ($this->isUndoing = true) : ($this->isRedoing = true);
        $this->beginUndoGrouping();
        $this->open['name'] = $group['name'];
        try {
            foreach (array_reverse($group['actions']) as $action) {
                $action();
            }
        } finally {
            $this->endUndoGrouping();
            $undoing ? ($this->isUndoing = false) : ($this->isRedoing = false);
        }
    }
}
