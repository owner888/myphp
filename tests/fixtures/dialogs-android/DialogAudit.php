<?php

declare(strict_types=1);

use MyPHP\App;

final class DialogAudit
{
    public bool $confirm = false, $alert = false, $list = false, $transient = false;
    public string $result = 'Ready';
    public int $count = 0;

    private function record(string $action): void
    {
        $this->count++;
        $this->result = $this->confirm || $this->alert || $this->list || $this->transient ? 'Binding still true' : $action;
    }

    public function body(): mixed
    {
        $remove = Button('Remove', role: ButtonRole::destructive, action: fn() => $this->record('Removed'));
        $keep = Button('Keep', role: ButtonRole::cancel, action: fn() => $this->record('Cancelled'));
        $archive = Button('Archive', action: function (): void {
            $this->record('Archived');
            $this->alert = true;
        });
        return ScrollView()(VStack(spacing: 16)(
            Text("Result: $this->result"),
            Text("Callbacks: $this->count"),
            Button('Choose', action: fn() => $this->confirm = true)
                ->confirmationDialog('Remove this entry?', $this->confirm, [$remove, $archive, $keep], 'This change will sync.'),
            Button('Show alert', action: fn() => $this->alert = true)
                ->alert('Remove this entry?', $this->alert, [$remove, $keep], 'This cannot be undone.'),
            Button('More actions', action: fn() => $this->list = true)
                ->confirmationDialog('Choose an action', $this->list, [
                    $remove, $archive,
                    Button('Restore', action: fn() => $this->record('Restored')),
                    Button('Share', action: fn() => $this->record('Shared')),
                    $keep,
                ], 'This change will sync.'),
            Button('Withdraw', action: function (): void {
                $this->transient = true;
                App::after(1.5, function (): void {
                    $this->transient = false;
                    $this->result = 'Withdrawn';
                });
            })->alert('Transient', $this->transient, [Button('Undo', action: fn() => $this->record('Undo')), $keep]),
        )->padding(24)->frame(maxWidth: INF));
    }
}
