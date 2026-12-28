<?php

// A known build stall, then idle. Use a short capture for automatic completion or background the app to flush.
declare(strict_types=1);

use MyPHP\{App, Window, WindowOptions};
use MyPHP\UI\Content;

class_exists(App::class) || require __DIR__ . '/../../../src/autoload.php';

App::setName('FrameProbe');
App::whenReady(static function (): void {
    $counter = State(0);
    new Window(new WindowOptions(title: 'Frame probe', width: 360, height: 600, content: Content::view(
        static fn() => VStack()(
            static function () use ($counter) {
                if ($counter->value === 2) {
                    usleep(30_000); // Forced delay in this test fixture only.
                }
                return Text("Sample {$counter->value}");
            },
            static fn() => Text('Frame trace'),
            static fn() => Text('Phase: build'),
            static fn() => Text('Delay at sample 2'),
            static fn() => Text('Background to end capture'),
        )
    )));
    for ($i = 1; $i <= 11; $i++) {
        App::after($i * 0.16, static function () use ($counter, $i): void {
            $counter->value = $i;
        });
    }
});
App::run();
