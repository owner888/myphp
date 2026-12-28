<?php

// A short native route using only local state. Row 30 is not built on launch.
declare(strict_types=1);

use MyPHP\{App, Window, WindowOptions};
use MyPHP\UI\Content;

require dirname(__DIR__, 3) . '/src/autoload.php';

App::setName('ReplayProbe');
App::whenReady(static function (): void {
    $detail = State(0);
    new Window(new WindowOptions(title: 'Replay', width: 360, height: 320, content: Content::view(
        static fn() => $detail->value > 0
            ? VStack(spacing: 16)(
                Text("Detail {$detail->value}"),
                Button('Back', action: static fn() => $detail->value = 0)->id('back'),
            )->id('detail')
            : ScrollView()(LazyVStack(spacing: 0)(
                Each(range(1, 30))(static fn(int $i) => Button("Item $i", action: static fn() => $detail->value = $i)
                    ->frame(height: 44)->id("item-$i")),
            ))->id('items')
    )));
});
App::run();
