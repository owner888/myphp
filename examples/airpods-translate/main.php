<?php
// Run on macOS: myphp dev examples/airpods-translate
declare(strict_types=1);

use Examples\AirPodsTranslate\TranslationSession;
use MyPHP\{App, Logger, Window, WindowOptions};
use MyPHP\UI\Content;

class_exists(App::class) || require __DIR__ . '/../../src/autoload.php';
require_once __DIR__ . '/AudioDeviceDetector.php';
require_once __DIR__ . '/TextTranslator.php';
require_once __DIR__ . '/TranslationSession.php';

if (!App::isMacOS()) {
    Logger::error('Live Translation requires macOS.', 'live-translation');
    exit(1);
}

$session = new TranslationSession();
App::setName('Live Translation');
App::whenReady(static function () use ($session): void {
    $window = new Window(new WindowOptions(
        title: '实时翻译', width: 640, height: 720,
        content: Content::file(__DIR__ . '/view.php', $session),
    ));
    $window->on('closed', static fn() => $session->close());
    $session->refreshDevices();
});
App::onQuit($session->close(...));
register_shutdown_function($session->close(...));
App::run();