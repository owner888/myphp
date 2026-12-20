<?php

// The window's view of the state main.php makes, $this in it (Content::file): saved, it hot reloads. On a
// phone the split view collapses, as SwiftUI's: the list, and the note pushed over it as one is chosen.
declare(strict_types=1);

/** A note's row in the sidebar: its title over when it was made, and its folder. */
$row = fn(Note $n) => VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
    Text(verbatim: $n->title === '' ? 'New Note' : $n->title)->lineLimit(1),
    Text(verbatim: $n->created->format('M j, H:i') . ($n->folder === null ? '' : ' · ' . $n->folder->name))
        ->font(Font::caption)
        ->foregroundStyle(Color::secondary),
);

return function () use ($row) {
    $notes = $this->notes->results;
    $folders = $this->folders->results;
    $folder = $this->folder();
    $note = $this->current();
    $inFolder = new Binding(get: fn() => $note?->folder?->id ?? 0, set: fn(int $id) => $this->move($note, $id)); // the note's folder, 0 for none: a Picker's binding, which a variable passes
    return NavigationSplitView(
        sidebar: ($notes === []
            ? ListView()(
                Text($this->search === '' ? 'No notes' : 'No note matches.')->foregroundStyle(Color::secondary),
            )
            : ListView($notes, id: 'id', selection: $this->selected)($row))
            ->searchable(text: $this->search)
            ->navigationTitle($folder?->name ?? 'Notes')
            ->toolbar(
                Menu($folder?->name ?? 'All Notes', systemImage: 'folder')( // the folders to choose from, and making and deleting one: one item of a narrow sidebar's bar
                    Picker('Folder', selection: $this->folderId)( // inline in the menu, the folder chosen checked, as SwiftUI's
                        Text('All Notes')->tag(0),
                        Each($folders, id: 'id')(fn(Folder $f) => Text(verbatim: $f->name)->tag($f->id)),
                    ),
                    Divider(),
                    Button('New Folder…', action: fn() => $this->naming = true),
                    Button(
                        'Delete Folder…',
                        role: ButtonRole::destructive,
                        action: fn() => $this->deletingFolder = $folder !== null,
                    ),
                )->accessibilityLabel('Folder'),
                Button('New', systemImage: 'square.and.pencil', action: $this->add(...))
                    ->keyboardShortcut('n')
                    ->accessibilityLabel('New note'),
            ),
        detail: ($note === null
            ? ContentUnavailableView('No Note', systemImage: 'note.text', description: 'Make one with the New button.')
            : VStack(alignment: HorizontalAlignment::leading, spacing: 10)(
                TextField('Title', text: $note->title)->font(Font::title2),
                Picker('Folder', selection: $inFolder)(
                    Text('No Folder')->tag(0),
                    Each($folders, id: 'id')(fn(Folder $f) => Text(verbatim: $f->name)->tag($f->id)),
                )
                    ->pickerStyle(PickerStyle::menu)
                    ->frame(maxWidth: 260),
                TextEditor(text: $note->body),
            )->padding(20)->id($note->id))
            ->toolbar(
                Button('Delete', systemImage: 'trash', action: $this->deleteCurrent(...))
                    ->keyboardShortcut(KeyEquivalent::delete)
                    ->disabled($note === null)
                    ->accessibilityLabel('Delete note'),
            ),
    )
        ->onChange(of: $this->folderId, action: fn() => $this->selected = null)
        ->sheet(isPresented: $this->naming, content: fn() => Form()(
            Section('New Folder')(
                TextField('Name', text: $this->folderName)->defaultFocus()->onSubmit($this->addFolder(...)),
            ),
            HStack()(
                Spacer(),
                Button('Cancel', role: ButtonRole::cancel, action: fn() => $this->naming = false),
                Button('Add', action: $this->addFolder(...))
                    ->buttonStyle(ButtonStyle::borderedProminent)
                    ->disabled(trim($this->folderName) === ''),
            ),
        )->frame(width: 320))
        ->alert(
            'Delete this folder?',
            isPresented: $this->deletingFolder,
            actions: [
                Button('Cancel', role: ButtonRole::cancel),
                Button('Delete', action: $this->deleteFolder(...), role: ButtonRole::destructive),
            ],
            message: '“' . ($folder?->name ?? '') . '” and its notes go for good.',
        );
};
