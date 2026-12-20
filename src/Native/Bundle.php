<?php

declare(strict_types=1);

namespace MyPHP\Native;

/**
 * The .app bundle the app runs from, as `myphp build` lays it out: the phar
 * of a static app's Contents/MacOS/<Name>, or the framework under
 * Contents/Resources/app/myphp/src; and what its Info.plist says (the reference implementation's
 * packageInfo). On Linux, the directory of the app's launcher, with app/,
 * the resources and info.json, which says what Info.plist does
 * (Build\Linux).
 *
 * @internal
 */
final class Bundle
{
    /** @var array<string, mixed>|null */
    private static ?array $info = null;

    /** @var string|false|null the bundle the launcher named, false for none, null before it was read */
    private static string|false|null $launched = null;

    /**
     * The bundle's path, null when the app runs from no bundle (php
     * app.php): the micro launcher's phar is the bundle's executable, the
     * exec launcher of `myphp build` and `myphp dev` names its bundle in
     * MYPHP_BUNDLE, which is not meant for the processes the app starts.
     */
    public static function path(): ?string
    {
        $phar = class_exists(\Phar::class) ? \Phar::running(false) : '';
        if ($phar !== '' && preg_match('~^(.*\.app)/Contents/MacOS/[^/]+$~', $phar, $m) === 1) {
            return $m[1];
        }
        if ($phar !== '' && PHP_OS_FAMILY === 'Linux' && PHP_SAPI === 'micro') {
            return dirname($phar);
        }
        if (self::$launched === null) {
            $env = getenv('MYPHP_BUNDLE');
            self::$launched = is_string($env) && $env !== '' ? $env : false;
            putenv('MYPHP_BUNDLE');
        }
        return self::$launched === false ? null : self::$launched;
    }

    /** Where the bundle's resources are (App::path('resources')): Contents/Resources on macOS, the bundle itself on iOS, the files directory on Android, on Linux and Windows the app's directory; null without a bundle. */
    public static function resources(): ?string
    {
        $app = self::path();
        return (
            $app === null
                ? null
                : (self::flat() || \MyPHP\App::isIOS() || \MyPHP\App::isAndroid() ? $app : "$app/Contents/Resources")
        );
    }

    /** Whether the bundle is a directory of the launcher, app/ and info.json (Build\Linux::INFO), as Linux's and Windows's are, rather than a .app. */
    private static function flat(): bool
    {
        return (
            !\MyPHP\App::isIOS()
            && !\MyPHP\App::isAndroid()
            && (PHP_OS_FAMILY === 'Linux' || PHP_OS_FAMILY === 'Windows')
        );
    }

    /** The string $key of the bundle's Info.plist, as `myphp build` writes it, or null. */
    public static function info(string $key): ?string
    {
        $v = self::plist()[$key] ?? null;
        return is_string($v) ? $v : null;
    }

    /** What the bundle's Info.plist says; nothing without a bundle. @return array<string, mixed> */
    public static function plist(): array
    {
        if (self::$info === null) {
            $app = self::path();
            if ($app !== null && self::flat()) {
                $json = @file_get_contents("$app/info.json");
                $info = $json === false
                    ? throw new \RuntimeException("myphp: $app has no info.json: build the app with myphp build")
                    : json_decode($json, true);
                return self::$info = is_array($info)
                    ? $info
                    : throw new \RuntimeException("$app/info.json is no object");
            }
            if ($app !== null && \MyPHP\App::isAndroid()) {
                return self::$info = getenv('MYPHP_PRODUCTION') === '1' ? ['MyPHPProduction' => true] : [];
            }
            $plistFile = $app === null ? '' : (\MyPHP\App::isIOS() ? "$app/Info.plist" : "$app/Contents/Info.plist");
            $xml = $plistFile === '' ? false : @file_get_contents($plistFile);
            $plist = $xml === false ? [] : Plist::parse($xml);
            self::$info = is_array($plist) ? $plist : throw new \RuntimeException("$plistFile is no dictionary");
        }
        return self::$info;
    }

    /**
     * The executable running this PHP: a static app's own (phpmicro leaves
     * PHP_BINARY empty, and its phar is the executable), else PHP_BINARY.
     */
    public static function executable(): string
    {
        if (PHP_SAPI !== 'micro') {
            return PHP_BINARY;
        }
        $phar = class_exists(\Phar::class) ? \Phar::running(false) : '';
        return $phar !== '' ? $phar : throw new \RuntimeException('myphp: a static app runs from no phar');
    }

    /** The executable that starts the app: the bundle's, else the PHP that runs it with the script. @return list<string> */
    public static function command(): array
    {
        $app = self::path();
        $exe = $app === null ? null : self::info('CFBundleExecutable');
        if ($app !== null && $exe !== null) {
            return [self::flat() || \MyPHP\App::isIOS() ? "$app/$exe" : "$app/Contents/MacOS/$exe"];
        }
        return [PHP_BINARY, '-d', 'ffi.enable=1', ...array_slice($_SERVER['argv'] ?? [], 0)];
    }
}
