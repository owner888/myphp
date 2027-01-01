<?php

declare(strict_types=1);

use MyPHP\{App, Window, WindowOptions};
use MyPHP\UI\Content;

class_exists(App::class) || require __DIR__ . '/../../../src/autoload.php';

final class DialogAudit
{
    public bool $choices = false, $alert = false, $reset = false;
    public int $callbacks = 0;
    public string $result = 'Ready';

    public function record(string $name): void
    {
        $this->callbacks++;
        $this->result = $this->choices || $this->alert || $this->reset ? 'Binding still true' : $name;
    }

    public function withdraw(): void
    {
        $this->reset = true;
        App::after(1.5, function (): void {
            $this->reset = false;
            $this->result = 'Withdrawn';
        });
    }

    public function body(): mixed
    {
        return VStack(spacing: 24)(
            Text("Result: $this->result"),
            Text("Callbacks: $this->callbacks"),
            Button('Choose', action: fn() => $this->choices = true)
                ->confirmationDialog('Remove this entry?', $this->choices, [
                    Button('Remove', role: ButtonRole::destructive, action: fn() => $this->record('Removed')),
                    Button('Archive', action: function (): void {
                        $this->record('Archived');
                        $this->alert = true;
                    }),
                    Button('Keep', role: ButtonRole::cancel, action: fn() => $this->record('Cancelled')),
                ], 'This change will sync.'),
            Button('Show alert', action: fn() => $this->alert = true)
                ->alert('Remove this entry?', $this->alert, [
                    Button('Keep', role: ButtonRole::cancel, action: fn() => $this->record('Kept')),
                    Button('Remove', role: ButtonRole::destructive, action: fn() => $this->record('Deleted')),
                ], 'This change will sync.'),
            Button('Withdraw', action: $this->withdraw(...))
                ->confirmationDialog('Transient', $this->reset, [
                    Button('Undo', action: fn() => $this->record('Undo')),
                    Button('Cancel', role: ButtonRole::cancel, action: fn() => $this->record('Unexpected cancel')),
                ], 'Closes automatically.'),
        );
    }
}

App::whenReady(static function (): void {
    $audit = new DialogAudit();
    new Window(new WindowOptions(content: Content::view($audit->body(...))));
});
App::run();
