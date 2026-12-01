<?php
// A window occupied by one system WebView, without native IPC.
declare(strict_types=1);

use MyPHP\{App, Window, WindowOptions};

class_exists(App::class) || require __DIR__ . '/../../src/autoload.php';
App::setName('HTML Window');
App::whenReady(static function (): void {
    new Window(new WindowOptions(title: 'HTML Window', width: 480, height: 560, html: <<<'HTML'
        <!doctype html>
        <html lang="en">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <style>
        :root { color-scheme: light dark; }
        body { font: 16px system-ui; margin: 24px; }
        button, input { font: inherit; padding: 12px; display: block; margin: 12px 0; max-width: 100%; }
        </style>
        </head>
        <body>
        <h1>MyPHP HTML Window</h1>
        <p id="status">0 clicks</p>
        <button id="press">Press me</button>
        <label>Name <input placeholder="Type here"></label>
        <p><a href="https://github.com/owner888/myphp">MyPHP on GitHub</a></p>
        <script>
        let clicks = 0;
        document.querySelector('#press').addEventListener('click', () => {
            document.querySelector('#status').textContent = `${++clicks} clicks`;
        });
        </script>
        </body>
        </html>
        HTML));
});
App::run();
