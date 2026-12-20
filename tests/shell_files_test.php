<?php

// Shell::defaultApp, openPathWith and fileThumbnail: the application that opens a file, a file opened with another, and
// Quick Look's thumbnail of one. macOS's alone; what runs there is AppKit's and QuickLookThumbnailing's, read here as
// source: only a real app on a Mac tries it.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\InstalledApp;
use MyPHP\Platform\Unsupported;
use MyPHP\Shell;

if (PHP_OS_FAMILY !== 'Darwin') {
    $refused = [];
    foreach ([
        'defaultApp' => static fn() => Shell::defaultApp(__FILE__),
        'openPathWith' => static fn() => Shell::openPathWith(
            __FILE__,
            new InstalledApp('Preview', 'com.apple.Preview', '/System/Applications/Preview.app'),
        ),
        'fileThumbnail' => static fn() => Shell::fileThumbnail(__FILE__, 64),
    ] as $name => $call) {
        try {
            $call();
            $refused[$name] = false;
        } catch (Unsupported $e) {
            $refused[$name] = str_contains($e->getMessage(), "Shell::$name is macOS only");
        }
    }
    same(
        ['defaultApp' => true, 'openPathWith' => true, 'fileThumbnail' => true],
        $refused,
        'off macOS each says it is macOS only, before anything else',
    );
}
$darwin = (string) file_get_contents(__DIR__ . '/../src/Platform/Darwin/Shell.php');
check(
    str_contains($darwin, "'URLForApplicationToOpenURL:', self::fileURL(\$path)")
    && substr_count($darwin, 'self::appAt(') === 2,
    'the default app is the workspace\'s for the file\'s URL, described as installedApps() describes one',
);
check(
    str_contains($darwin, "'openURLs:withApplicationAtURL:configuration:completionHandler:'")
    && str_contains((string) preg_replace(['/\s+/', '/,\s*\)/'], [' ', ')'], $darwin), "'configuration'), null);"),
    'a file opens with the app given, with no handler for what the system says on another thread',
);
check(
    str_contains($darwin, "ObjC::boot(['QuickLookThumbnailing'])")
    && str_contains($darwin, "'initWithFileAtURL:size:scale:representationTypes:'")
    && str_contains($darwin, 'private const THUMBNAIL_TYPE = 1 << 2;'),
    'a thumbnail is asked of QuickLookThumbnailing, of what the file shows, at the size in pixels',
);
preg_match('/public static function fileThumbnail\(.*?^    }/ms', $darwin, $m);
check(
    str_contains($m[0] ?? '', "'saveBestRepresentationForRequest:toFileAtURL:withContentType:completionHandler:'")
    && str_contains($m[0], 'ObjC::noopBlock()')
    && !str_contains($m[0], 'ObjC::block('),
    'it is saved to a file with a handler that does nothing: no PHP runs on the thread the generator answers on',
);
check(
    str_contains($m[0] ?? '', '\MyPHP\App::sleep(self::THUMBNAIL_LOOK)')
    && str_contains($m[0], '$has > 0 && $has === $had')
    && str_contains($m[0], 'unlink($out)'),
    'the file is waited for with the app running on, taken once it no longer grows, and removed',
);
