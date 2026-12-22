<?php

declare(strict_types=1);

use MyPHP\{App, Window, WindowOptions};
use MyPHP\UI\Content;

class_exists(App::class) || require __DIR__ . '/../../../src/autoload.php';
require_once __DIR__ . '/src/ProbeState.php';

App::whenReady(static function (): void {
    new Window(new WindowOptions(
        title: 'MyPHP Stack Probe',
        width: 390,
        height: 600,
        content: Content::file(__DIR__ . '/view.php', new ProbeState()),
    ));
});
App::run();