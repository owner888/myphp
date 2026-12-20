<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

use MyPHP\Autoplay;
use MyPHP\BackgroundThrottling;
use MyPHP\DevTools;
use MyPHP\Platform\Darwin\Window as DarwinWindow;
use MyPHP\Platform\Unsupported;
use MyPHP\WebViewOptions;
use MyPHP\Window;

/** @internal The explicitly restricted first integration with the public WebView shape. */
final class Preview
{
    /** The popup the next make() puts in its window, in place of a new page (adopting()). */
    private static ?PageHandle $adopting = null;

    /** @internal Runs $make (Window::newWebView) with $popup as the web view's page: a popup Chromium made with its opener. */
    public static function adopting(PageHandle $popup, \Closure $make): mixed
    {
        self::$adopting = $popup;
        try {
            return $make();
        } finally {
            self::$adopting = null;
        }
    }

    public static function validate(WebViewOptions $o, bool $remote = false): void
    {
        $p = $o->page;
        if (
            $o->chromiumPrivate !== null
            && (!$remote || $o->chromiumProfile !== null || $o->chromiumPrivate->isClosed())
        ) {
            throw new Unsupported('Private Chromium contexts require remote mode and cannot share a named profile');
        }
        if ($o->chromiumProfile !== null && (!$remote || !Profile::validId($o->chromiumProfile))) {
            throw new Unsupported('Named Chromium profiles require a valid ID and persistent remote runtime');
        }
        if (!$p->untrusted || $p->trustedOrigins !== [] || $p->preloadScript !== '' || $p->preloadAllFrames) {
            throw new Unsupported('Chromium preview requires untrusted pages and no PHP bridge or preload');
        }
        if ($o->url !== '' && !Runtime::allowsDocumentURL($o->url, $remote)) {
            throw new Unsupported('Chromium preview URL is outside the enabled local fixture/HTTP(S) policy');
        }
        // pictureInPicture is taken: Page::togglePictureInPicture runs its script through DevTools (UI-51).
        if (
            $p->session !== null
            || $p->sessionState !== null
            || $p->contentRules !== []
            || $p->devTools === DevTools::Enabled
            || $p->zoomFactor !== 1.0
            || $p->userAgent !== ''
            || $p->userAgentSuffix !== ''
            || $p->swipeNavigation
            || $p->pinchZoom
            || $p->autoplay !== Autoplay::UserGesture
            || $p->backgroundThrottling !== BackgroundThrottling::On
            || $o->transparent
            || $o->scrollToContainer
        ) {
            throw new Unsupported('Chromium preview does not support these page/view options yet');
        }
    }

    /** @return array{LocalPage, LocalSurface} */
    public static function make(Window $window, WebViewOptions $o): array
    {
        $runtime = Runtime::current();
        self::validate($o, $runtime->remoteEnabled());
        $host = $window->native();
        if (!$host instanceof DarwinWindow) {
            throw new Unsupported('Chromium preview requires macOS arm64');
        }
        $page = self::$adopting;
        self::$adopting = null;
        if ($page !== null) {
            $runtime->adopt($page, $host->container, $host->contentView());
        } else {
            $page = $runtime->open(
                $host->container,
                $host->contentView(),
                0,
                'about:blank',
                $o->chromiumProfile,
                $o->chromiumPrivate,
            );
        }
        return [new LocalPage($page, $window), new LocalSurface($host, $page)];
    }
}
