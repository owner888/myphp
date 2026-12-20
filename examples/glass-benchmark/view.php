<?php

declare(strict_types=1);

use MyPHP\App;
use MyPHP\UI\Painter;

$row = static fn(string $name, ?array $values) => HStack(spacing: 4)(
    Text($name),
    Spacer(),
    Text($values === null ? '—' : sprintf('%.1f', $values[0]))->frame(width: 54),
    Text($values === null ? '—' : sprintf('%.2f', $values[1]))->frame(width: 68),
    Text($values === null ? '—' : sprintf('%.2f', $values[2]))->frame(width: 68),
)
    ->font(Font::caption)
    ->monospaced();

$pattern = static fn(int $index, float $phase) => Canvas(static function (GraphicsContext $g) use (
    $index,
    $phase,
): void {
    $g->withPainter(static function (Painter $p, array $r) use ($index, $phase): void {
        [$x, $y, $w, $h] = $r;
        $colors = [0x0065bd, 0x31c9be, 0xffc54a, 0xff745c, 0x9b59df, 0x273b88];
        $step = $w / 6;
        // An identical workload in both modes. The pattern scrolls under the actual floating tab bar.
        for ($i = 0; ($i * $step) < $h; ++$i) {
            $shift = $step * (1 + sin($phase + ($i * 0.5)));
            for ($j = -2; $j < 6; ++$j) {
                $p->fill(
                    [$x + ($j * $step) + $shift, $y + ($i * $step), $step, $step],
                    $colors[($i + $j + 6) % 6],
                    $index === 0 ? 0 : $step / 2,
                );
            }
        }
    });
})->frame(maxWidth: INF, height: 1500)->clipped();

$page = fn(int $index, float $phase) => VStack(spacing: 0)(
    App::isAndroid()
        ? VStack(spacing: 6)(
            HStack(spacing: 12)(
                Toggle('Live glass', isOn: $this->live)->toggleStyle(ToggleStyle::switch),
                Toggle('Motion', isOn: $this->motion)->toggleStyle(ToggleStyle::switch),
            )->onChange(of: $this->motion, action: fn() => $this->reset()),
            HStack(spacing: 4)(
                Text('Surface'),
                Spacer(),
                Text('FPS')->frame(width: 54),
                Text('GL ms')->frame(width: 68),
                Text('Swap ms')->frame(width: 68),
            )
                ->font(Font::caption)
                ->foregroundStyle(Color::secondary),
            $row('Standard', $this->samples[$index][0] ?? null),
            $row('Glass', $this->samples[$index][1] ?? null),
        )->padding()
        : Text('Run on Android to compare bar materials and frame times.')->padding(),
    ScrollView()($pattern($index, $phase)),
)
    ->navigationTitle('Glass Lab')
    ->navigationBarTitleDisplayMode(TitleDisplayMode::inline)
    ->toolbar(App::isAndroid() ? Button('Reset', action: fn() => $this->reset()) : null);

return fn() => TimelineView()(function (TimelineViewContext $tick) use ($page) {
    // A static background still draws frames so the readings include cache hits.
    $phase = $this->motion ? $tick->nanoseconds / 1e9 : 0.0;
    return TabView(selection: $this->pattern)(
        Tab('Tiles', systemImage: 'rectangle.grid.3x2.fill', value: 0)($page(0, $phase)),
        Tab('Circles', systemImage: 'circle.fill', value: 1)($page(1, $phase)),
    )->androidBarGlass($this->live);
});
