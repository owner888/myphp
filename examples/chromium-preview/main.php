<?php

// The normal CLI packages and initializes Chromium when myphp.json opts in.
// Run on an interactive arm64 Mac: myphp run -d macos examples/chromium-preview --smoke
// This is a restricted preview, not a browser for credentials or downloads.
declare(strict_types=1);

use MyPHP\App;
use MyPHP\LoadError;
use MyPHP\Logger;
use MyPHP\PageOptions;
use MyPHP\TitleEvent;
use MyPHP\UI\Content;
use MyPHP\WebEngine;
use MyPHP\WebView;
use MyPHP\WebViewOptions;
use MyPHP\Window;
use MyPHP\WindowOptions;

if (!class_exists(App::class)) {
    require
        is_file(__DIR__ . '/myphp/src/autoload.php')
            ? __DIR__ . '/myphp/src/autoload.php'
            : __DIR__ . '/../../src/autoload.php';
}

final class ChromiumPreview
{
    public ?Window $window = null;
    public ?WebView $web = null;
    private ?WebView $hidden = null;
    public string $title = 'Chromium preview', $url = '';
    private bool $smoke, $passed = false;
    private string $finishedURL = '';

    public function __construct(bool $smoke)
    {
        $this->smoke = $smoke;
    }

    public function open(): void
    {
        $this->window = new Window(new WindowOptions(
            title: 'Chromium Preview',
            width: 960,
            height: 680,
            content: Content::file(__DIR__ . '/view.php', $this),
        ));
        $this->web = $this->window->newWebView(new WebViewOptions(
            url: 'https://example.com/',
            page: new PageOptions(untrusted: true),
            engine: WebEngine::Chromium,
        ));
        $weak = WeakReference::create($this);
        $this->web->page()->on('pageTitleUpdated', static function (TitleEvent $e) use ($weak): void {
            $weak->get()?->titled($e->title);
        });
        $this->web->page()->on('didNavigate', static function (string $url) use ($weak): void {
            $weak->get()?->navigated($url);
        });
        $this->web->page()->on('didFinishLoad', static function () use ($weak): void {
            $weak->get()?->finished();
        });
        $this->web->page()->on('didFailLoad', static function (LoadError $e) use ($weak): void {
            $weak->get()?->failed($e);
        });
        if ($this->smoke) {
            // Reproduce quitting with a visible real page and a hidden blank
            // sibling through the actual application's native window lifecycle.
            $this->hidden = $this->window->newWebView(new WebViewOptions(
                url: 'about:blank',
                page: new PageOptions(untrusted: true),
                engine: WebEngine::Chromium,
            ));
            App::after(20, function (): void {
                if (!$this->passed) {
                    Logger::error('Chromium packaged smoke timed out', 'chromium');
                    App::quit();
                }
            });
        }
    }

    private function titled(string $title): void
    {
        $this->title = $title;
        $this->check();
    }

    private function navigated(string $url): void
    {
        $this->url = $url;
    }

    private function finished(): void
    {
        $this->finishedURL = $this->web?->page()->url() ?? '';
        $this->check();
    }

    private function check(): void
    {
        if (
            $this->smoke
            && !$this->passed
            && $this->title === 'Example Domain'
            && $this->finishedURL === 'https://example.com/'
        ) {
            $this->passed = true;
            Logger::info(
                'Chromium packaged WebView HTTPS smoke passed; quitting with visible and hidden pages',
                'chromium',
            );
            // Test actual window-driven destruction and automatic App shutdown.
            App::later(App::quit(...));
        }
    }

    private function failed(LoadError $e): void
    {
        if ($e->getCode() !== -3) {
            Logger::warn($e->getMessage(), 'chromium');
        }
    }
}

$smoke = in_array('--smoke', $argv ?? [], true);
if ($smoke) {
    Logger::console(true);
    Logger::setLevel(Logger::INFO);
}
App::setName('Chromium Preview');
$preview = new ChromiumPreview($smoke);
App::whenReady($preview->open(...));
App::run();
