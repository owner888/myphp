<?php

declare(strict_types=1);

use MyPHP\{App, Window, WindowOptions};
use MyPHP\UI\Content;

class_exists(App::class) || require __DIR__ . '/../../../src/autoload.php';

require __DIR__ . '/DialogAudit.php';

App::whenReady(static function (): void {
    $audit = new DialogAudit();
    new Window(new WindowOptions(content: Content::view($audit->body(...))));
});
App::run();
