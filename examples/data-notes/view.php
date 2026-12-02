<?php
// The window's view of the state main.php makes, $this in it (Content::file): saved, it hot reloads. On a
// phone the split view collapses, as SwiftUI's: the list, and the note pushed over it as one is chosen.
declare(strict_types=1);

/** A note's row in the sidebar: its title over when it was made. */
$row = fn(Note $n) => VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
    Text(verbatim: $n->title === '' ? 'New Note' : $n->title)->lineLimit(1),
    Text(verbatim: $n->created->format('M j, H:i'))->font(Font::caption)->foregroundStyle(Color::secondary),
);

return function () use ($row) {
    $notes = $this->notes->results;
    $note = $this->current();
    return NavigationSplitView(
        sidebar: ($notes === []
            ? ListView()(Text($this->search === '' ? 'No notes' : 'No note matches.')->foregroundStyle(Color::secondary))
            : ListView($notes, id: 'id', selection: $this->selected)($row)
        )->searchable(text: $this->search)->navigationTitle('Notes')->toolbar(
            Button('New', systemImage: 'square.and.pencil', action: $this->add(...))->keyboardShortcut('n')->accessibilityLabel('New note'),
        ),
        detail: ($note === null
            ? ContentUnavailableView('No Note', systemImage: 'note.text', description: 'Make one with the New button.')
            : VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                TextField('Title', text: $note->title)->font(Font::title2),
                TextEditor(text: $note->body),
            )->padding(20)->id($note->id)
        )->toolbar(
            Button('Delete', systemImage: 'trash', action: $this->deleteCurrent(...))->keyboardShortcut(KeyEquivalent::delete)->disabled($note === null)->accessibilityLabel('Delete note'),
        ),
    );
};
