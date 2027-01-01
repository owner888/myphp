<?php

declare(strict_types=1);

use MyPHP\{App, Window, WindowOptions};
use MyPHP\UI\Content;

class_exists(App::class) || require __DIR__ . '/../../../src/autoload.php';

final class SheetAudit
{
    public bool $open = false, $alert = false;
    public string $mode = '', $title = '';
    public int $closed = 0, $confirmed = 0;

    private function present(string $mode): void
    {
        $this->mode = $mode;
        $this->open = true;
        if ($mode === 'Withdraw') {
            App::after(5, function (): void {
                $this->open = false;
            });
        }
    }

    private function editor(): mixed
    {
        $view = GeometryReader(fn($g) => VStack(spacing: 16)(
            Text('Edit note'),
            Text(sprintf('Size %dx%d', ...$g->size)),
            TextField('Title', text: $this->title)->frame(width: 220),
            HStack(spacing: 24)(
                Button('Check', action: fn() => $this->alert = true)
                    ->alert('Confirm', $this->alert, [
                        Button('Accept', action: fn() => $this->confirmed++),
                    ]),
                Button('Done', action: fn() => $this->open = false),
            ),
        )->frame(maxWidth: INF, maxHeight: INF));
        return match ($this->mode) {
            'Steps' => $view->presentationDetents([PresentationDetent::medium(), PresentationDetent::large()]),
            'Locked' => $view->presentationDetents([PresentationDetent::medium()])->interactiveDismissDisabled(),
            'Custom' => $view->presentationDetents([PresentationDetent::height(260), PresentationDetent::fraction(0.8)])
                ->presentationDragIndicator(Visibility::visible),
            default => $view,
        };
    }

    public function body(): mixed
    {
        return VStack(spacing: 20)(
            Text("Closed $this->closed"),
            Text("Confirmed $this->confirmed"),
            Text("Title: $this->title"),
            Button('Default', action: fn() => $this->present('Default')),
            Button('Steps', action: fn() => $this->present('Steps')),
            Button('Locked', action: fn() => $this->present('Locked')),
            Button('Custom', action: fn() => $this->present('Custom')),
            Button('Withdraw', action: fn() => $this->present('Withdraw')),
        )->sheet(isPresented: $this->open, content: $this->editor(...))
            ->onChange(of: $this->open, action: function (bool $old, bool $new): void {
                if ($old && !$new) {
                    $this->closed++;
                }
            });
    }
}

App::whenReady(static function (): void {
    $audit = new SheetAudit();
    new Window(new WindowOptions(content: Content::view($audit->body(...))));
});
App::run();
