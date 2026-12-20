<?php

// The state of examples/data-notes and its actions: the view (view.php) reads it and calls them.
declare(strict_types=1);

use MyPHP\Data\ModelContext;
use MyPHP\Data\Query;
use MyPHP\Data\SortOrder;

final class Notes
{
    /** The folders, by name. */
    public Query $folders;
    /** The notes of the folder chosen (all of them for 0), newest first, those whose title has the search in it. */
    public Query $notes;
    /** The id of the folder chosen, 0 for all the notes. */
    public int $folderId = 0;
    /** The id of the note shown. */
    public ?int $selected = null;
    public string $search = '';
    /** The sheet naming a new folder. */
    public bool $naming = false;
    public string $folderName = '';
    /** The alert asking before the folder chosen is deleted, with its notes. */
    public bool $deletingFolder = false;

    public function __construct(
        public readonly ModelContext $context,
    ) {
        $this->folders = new Query(Folder::class, in: $context, sort: 'name');
        $this->notes = new Query(
            Note::class,
            in: $context,
            sort: 'created',
            order: SortOrder::reverse,
            filter: fn(Note $n) => (
                ($this->search === '' || str_contains(strtolower($n->title), strtolower($this->search)))
                && ($this->folderId === 0 || $n->folder === $this->folder())
            ),
        );
    }

    /** The note shown, null when none is. */
    public function current(): ?Note
    {
        foreach ($this->notes->results as $n) {
            if ($n->id === $this->selected) {
                return $n;
            }
        }
        return null;
    }

    /** The folder chosen, null for all the notes. */
    public function folder(): ?Folder
    {
        return $this->folderOf($this->folderId);
    }

    /** The folder of $id, null for 0 or one there is not. */
    public function folderOf(int $id): ?Folder
    {
        foreach ($this->folders->results as $f) {
            if ($f->id === $id) {
                return $f;
            }
        }
        return null;
    }

    /** Makes a note in the folder chosen and shows it: saved at once, for the id the sidebar selects it by. */
    public function add(): void
    {
        $n = new Note();
        $n->folder = $this->folder();
        $this->context->insert($n);
        $this->context->save();
        $this->search = '';
        $this->selected = $n->id;
    }

    /** Deletes the note shown. */
    public function deleteCurrent(): void
    {
        $n = $this->current();
        if ($n !== null) {
            $this->context->delete($n);
            $this->selected = null;
        }
    }

    /** Makes a folder of the name the popover asked for, and chooses it. */
    public function addFolder(): void
    {
        $name = trim($this->folderName);
        $this->naming = false;
        $this->folderName = '';
        if ($name === '') {
            return;
        }
        $f = new Folder($name);
        $this->context->insert($f);
        $this->context->save();
        $this->folderId = $f->id;
        $this->selected = null;
    }

    /** Deletes the folder chosen, which the alert asked about: its notes go with it (its delete rule, cascade). */
    public function deleteFolder(): void
    {
        $f = $this->folder();
        if ($f !== null) {
            $this->context->delete($f);
            $this->context->save();
        }
        $this->folderId = 0;
        $this->selected = null;
    }

    /** Moves $n to the folder of $id, none for 0: the note goes to that folder's notes as the context saves. */
    public function move(Note $n, int $id): void
    {
        $n->folder = $this->folderOf($id);
        $this->context->save();
    }
}
