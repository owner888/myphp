<?php

declare(strict_types=1);

use MyPHP\{App, Window, WindowOptions};
use MyPHP\UI\Content;

class_exists(App::class) || require __DIR__ . '/../../../src/autoload.php';

final class ToolbarAudit
{
    public string $message = 'Ready';
    public bool $marked = false, $expanded = false;

    public function body(): mixed
    {
        $extra = [];
        if ($this->expanded) {
            foreach (range(1, 20) as $i) {
                $extra[] = Button("Action $i", action: fn() => $this->message = "Selected $i");
            }
        }
        return NavigationStack()(
            VStack(spacing: 16)(
                Text(verbatim: $this->message . ($this->marked ? ' marked' : '')),
                Button('Extend toolbar', action: fn() => $this->expanded = !$this->expanded),
            )->frame(maxWidth: INF, maxHeight: INF)
                ->navigationTitle('Library')
                ->toolbar(
                    Button('Earlier', action: fn() => $this->message = 'Earlier', systemImage: 'arrow.left'),
                    Button('Later', action: fn() => $this->message = 'Later', systemImage: 'arrow.right'),
                    Button('Favorites', action: fn() => $this->message = 'Favorites', systemImage: 'star'),
                    Button('Add', action: fn() => $this->message = 'Add', systemImage: 'plus'),
                    Button('Edit item', action: fn() => $this->message = 'Unexpected', systemImage: 'pencil')->disabled(true),
                    Button('Link', action: fn() => $this->message = 'Link', systemImage: 'link'),
                    Button('Photos', action: fn() => $this->message = 'Photos', systemImage: 'photo.stack'),
                    Button('Profile', action: fn() => $this->message = 'Profile', systemImage: 'person'),
                    Toggle('Mark', isOn: $this->marked)->toggleStyle(ToggleStyle::button),
                    Menu('Sort', systemImage: 'folder')(Button('By name', action: fn() => $this->message = 'Sorted')),
                    Button('Save for another day', action: fn() => $this->message = 'Saved'),
                    ...$extra,
                ),
        );
    }
}

App::whenReady(static function (): void {
    $audit = new ToolbarAudit();
    new Window(new WindowOptions(width: 470, height: 420, content: Content::view($audit->body(...))));
});
App::run();
