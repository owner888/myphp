<?php
// The state of examples/data-notes and its actions: the view (view.php) reads it and calls them.
declare(strict_types=1);

use MyPHP\Data\{ModelContext, Query, SortOrder};

final class Notes
{
    /** The notes, newest first, those whose title has the search in it. */
    public Query $notes;
    /** The id of the note shown. */
    public ?int $selected = null;
    public string $search = '';

    public function __construct(public readonly ModelContext $context)
    {
        $this->notes = new Query(Note::class, in: $context, sort: 'created', order: SortOrder::reverse,
            filter: fn(Note $n) => $this->search === '' || str_contains(strtolower($n->title), strtolower($this->search)));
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

    /** Makes a note and shows it: saved at once, for the id the sidebar selects it by. */
    public function add(): void
    {
        $n = new Note();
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
}
