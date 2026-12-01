<?php
// Run on macOS / Android: myphp dev examples/airpods-translate | myphp run -d android examples/airpods-translate
declare(strict_types=1);

use Examples\AirPodsTranslate\TranslationSession;
use MyPHP\{App, Catalog, Device, I18n, Window, WindowOptions};
use MyPHP\UI\Content;

class_exists(App::class) || require __DIR__ . '/../../src/autoload.php';
require_once __DIR__ . '/AudioDeviceDetector.php';
require_once __DIR__ . '/AndroidAudio.php';
require_once __DIR__ . '/LiveConnection.php';
require_once __DIR__ . '/TranslationSession.php';

$session = new TranslationSession();
App::setName('Live Translation');
App::whenReady(static function () use ($session): void {
    I18n::register(new Catalog(__DIR__ . '/locales', 'en'));
    App::setLocale('en');
    [$w, $h] = Device::isDesktop() ? [460, 780] : [402, 874];
    $window = new Window(new WindowOptions(
        title: 'Live Translation', width: $w, height: $h,
        content: Content::file(__DIR__ . '/view.php', $session),
    ));
    $window->on('closed', static fn() => $session->close());
    $session->init();
});
App::onQuit($session->close(...));
register_shutdown_function($session->close(...));
App::run();