<?php
declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

use MyPHP\{Autoplay, BackgroundThrottling, DevTools, WebViewOptions, Window};
use MyPHP\Platform\Darwin\Window as DarwinWindow;
use MyPHP\Platform\Unsupported;

/** @internal The explicitly restricted first integration with the public WebView shape. */
final class Preview
{
    public static function validate(WebViewOptions $o): void
    {
        $p = $o->page;
        if (!$p->untrusted || $p->trustedOrigins !== [] || $p->preloadScript !== '' || $p->preloadAllFrames) {
            throw new Unsupported('Chromium preview requires untrusted pages and no PHP bridge or preload');
        }
        if ($o->url !== '' && !Runtime::allowsFixtureURL($o->url)) { throw new Unsupported('Chromium preview only supports local fixture documents'); }
        if ($p->session !== null || $p->sessionState !== null || $p->contentRules !== [] || $p->pictureInPicture
            || $p->devTools === DevTools::Enabled || $p->zoomFactor !== 1.0 || $p->userAgent !== '' || $p->userAgentSuffix !== ''
            || $p->swipeNavigation || $p->pinchZoom || $p->autoplay !== Autoplay::UserGesture || $p->backgroundThrottling !== BackgroundThrottling::On
            || $o->transparent || $o->scrollToContainer) {
            throw new Unsupported('Chromium local preview does not support these page/view options yet');
        }
    }

    /** @return array{LocalPage, LocalSurface} */
    public static function make(Window $window, WebViewOptions $o): array
    {
        self::validate($o);
        $host = $window->native();
        if (!$host instanceof DarwinWindow) { throw new Unsupported('Chromium preview requires macOS arm64'); }
        $page = Runtime::current()->open($host->container, $host->contentView(), 0, 'about:blank');
        return [new LocalPage($page), new LocalSurface($host, $page)];
    }
}
