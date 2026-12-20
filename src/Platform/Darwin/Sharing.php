<?php

declare(strict_types=1);

namespace MyPHP\Platform\Darwin;

use MyPHP\Native\ObjC;

/**
 * @internal macOS's sharing services for an item (NSSharingService): Mail, Messages, AirDrop, Notes…, as SwiftUI's ShareLink
 * lists them in a menu's Share submenu and Arc's Share does. A web address is shared as a URL, anything else as text.
 */
final class Sharing
{
    /** The services that take $item, in the system's order: each one's title and icon (PNG, 32 pixels: a menu's 16 points on Retina). @return list<array{title: string, png: ?string}> */
    public static function services(string $item): array
    {
        $list = ObjC::msg('p:p', ObjC::cls('NSSharingService'), 'sharingServicesForItems:', self::items($item));
        $services = [];
        for ($i = 0, $n = $list === null ? 0 : ObjC::msg('L:', $list, 'count'); $i < $n; $i++) {
            $service = ObjC::msg('p:L', $list, 'objectAtIndex:', $i);
            $image = ObjC::msg('p:', $service, 'image');
            $services[] = [
                'title' => ObjC::phpStr(ObjC::msg('p:', $service, 'title')),
                'png' => $image === null ? null : Shell::png($image, 32),
            ];
        }
        return $services;
    }

    /** Shares $item with the service titled $title, as services() lists it; false when there is no such service now. */
    public static function share(string $item, string $title): bool
    {
        $items = self::items($item);
        $list = ObjC::msg('p:p', ObjC::cls('NSSharingService'), 'sharingServicesForItems:', $items);
        for ($i = 0, $n = $list === null ? 0 : ObjC::msg('L:', $list, 'count'); $i < $n; $i++) {
            $service = ObjC::msg('p:L', $list, 'objectAtIndex:', $i);
            if (ObjC::phpStr(ObjC::msg('p:', $service, 'title')) === $title) {
                ObjC::msg('v:p', $service, 'performWithItems:', $items);
                return true;
            }
        }
        return false;
    }

    private static function items(string $item): mixed
    {
        $scheme = strtolower((string) parse_url($item, PHP_URL_SCHEME));
        $url =
            $scheme === 'http' || $scheme === 'https'
                ? ObjC::msg('p:p', ObjC::cls('NSURL'), 'URLWithString:', ObjC::str($item))
                : null;
        return ObjC::msg('p:p', ObjC::cls('NSArray'), 'arrayWithObject:', $url ?? ObjC::str($item));
    }
}
