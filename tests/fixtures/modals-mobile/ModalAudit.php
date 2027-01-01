<?php

declare(strict_types=1);

final class ModalAudit
{
    public bool $details = false, $wide = false, $cover = false, $sheet = false, $locked = false, $alert = false;
    public string $title = '';
    public bool $rows = false;
    public int $closed = 0;

    public function body(): mixed
    {
        return VStack(spacing: 24)(
            Text("Closed $this->closed"),
            Button('Details', action: fn() => $this->details = true)
                ->popover(isPresented: $this->details, content: fn() => VStack(spacing: 12)(
                    Text('Details panel'),
                    Button('Resize', action: fn() => $this->wide = !$this->wide),
                    Button('Dismiss', action: fn() => $this->details = false),
                )->frame(width: $this->wide ? 344 : 280, height: 180)),
            Button('Cover', action: fn() => $this->cover = true)
                ->fullScreenCover(isPresented: $this->cover, content: fn() => GeometryReader(fn($g) =>
                    VStack(spacing: 20)(
                        Text('Full screen'),
                        Text(sprintf('Size %dx%d', ...$g->size)),
                        Button('Done', action: fn() => $this->cover = false),
                    )->frame(maxWidth: INF, maxHeight: INF))),
            Button('Sheet', action: fn() => $this->sheet = true),
        )->sheet(isPresented: $this->sheet, content: fn() => VStack(spacing: 12)(
            Text('Edit note'),
            Button($this->rows ? 'Editor' : 'Rows', action: fn() => $this->rows = !$this->rows),
            $this->rows
                ? ScrollView()(LazyVStack(spacing: 0)(Each(range(1, 80))(
                    static fn(int $n) => Text("Row $n")->frame(height: 44),
                )))->id('rows')
                : VStack(spacing: 12)(
                    TextField('Title', text: $this->title)->frame(width: 220),
                    Button('Check', action: fn() => $this->alert = true)->alert('Confirm', $this->alert),
                )->id('editor'),
            Button($this->locked ? 'Unlock' : 'Lock', action: fn() => $this->locked = !$this->locked),
            Button('Done', action: fn() => $this->sheet = false),
        )->padding(16)->presentationDetents([PresentationDetent::medium(), PresentationDetent::large()])
            ->interactiveDismissDisabled($this->locked))
            ->onChange(of: $this->cover, action: function (bool $old, bool $new): void {
                if ($old && !$new) {
                    ++$this->closed;
                }
            });
    }
}
