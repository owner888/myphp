<?php

declare(strict_types=1);

namespace MyPHP;

use RuntimeException;

/**
 * The desktop: URLs and files opened with their default
 * applications, the Finder, the Trash, file icons, the installed apps and
 * the alert sound. Call it once the app runs.
 */
final class Shell
{
    /** Opens a URL with its default application, as a web page in the browser; throws when it is no URL or no app opens it. */
    public static function openExternal(string $url): void
    {
        self::backend()->openExternal($url);
    }

    /** Opens a file or folder with its default application; throws when it cannot. */
    public static function openPath(string $path): void
    {
        self::backend()->openPath($path);
    }

    /** Shows the file in a Finder window, selected. */
    public static function showItemInFolder(string $path): void
    {
        self::backend()->showItemInFolder($path);
    }

    /** Moves a file or folder to the Trash; throws with the system's reason when it cannot. */
    public static function trashItem(string $path): void
    {
        App::backend()->shell()->trashItem($path);
    }

    /**
     * The icon the Finder shows for a file, a folder or an application, as
     * a PNG image of $size by $size pixels: the size in
     * points times the display's scale gives a sharp one. A symbolic link
     * gets the icon of what it points to.
     */
    public static function fileIcon(string $path, int $size): string
    {
        if ($size <= 0) {
            throw new \InvalidArgumentException('myphp: Shell::fileIcon: size must be positive');
        }
        return self::backend()->fileIcon(self::real($path), $size);
    }

    /**
     * @internal UI\AVPlayerViewController: whether the file at $path is on a
     * volume of this computer, not a mounted remote drive, as IINA asks
     * before making a film's thumbnails.
     */
    public static function isLocal(string $path): bool
    {
        return App::backend()->shell()->isLocal($path);
    }

    /** @internal UI\MediaPlayerWelcome: the app's icon (the Dock's) as a PNG of $size by $size pixels. */
    public static function appIcon(int $size): string
    {
        return App::backend()->shell()->appIcon($size);
    }

    /**
     * The applications installed on the computer, sorted by name, as a
     * launcher shows them. It reads the disk.
     * @return list<InstalledApp>
     */
    public static function installedApps(): array
    {
        return App::backend()->applications();
    }

    /**
     * The application that opens the file at $path when it is opened
     * (openPath), or null when the system knows none for it. macOS only:
     * throws Platform\Unsupported elsewhere.
     */
    public static function defaultApp(string $path): ?InstalledApp
    {
        self::macOnly('defaultApp');
        return Platform\Darwin\Shell::defaultApp(self::real($path));
    }

    /**
     * Opens the file at $path with $app, an application of installedApps()
     * or defaultApp(), rather than with the one that opens it by default.
     * macOS only: throws Platform\Unsupported elsewhere.
     */
    public static function openPathWith(string $path, InstalledApp $app): void
    {
        self::macOnly('openPathWith');
        if ($app->path === '') {
            throw new \InvalidArgumentException('myphp: Shell::openPathWith: the app has no path');
        }
        Platform\Darwin\Shell::openPathWith(self::real($path), $app->path);
    }

    /**
     * What Quick Look shows of the file at $path in place of its icon — a
     * picture, a PDF's first page, a film's frame — as a PNG no larger
     * than $size by $size pixels, or null when the system makes none of it
     * within a few seconds (fileIcon() is then what the Finder shows). The
     * system makes it elsewhere and the call waits for it: call it in a
     * fiber (App::go), where the app runs on meanwhile. macOS only: throws
     * Platform\Unsupported elsewhere.
     */
    public static function fileThumbnail(string $path, int $size): ?string
    {
        self::macOnly('fileThumbnail');
        if ($size <= 0) {
            throw new \InvalidArgumentException('myphp: Shell::fileThumbnail: size must be positive');
        }
        return Platform\Darwin\Shell::fileThumbnail(self::real($path), $size);
    }

    private static function macOnly(string $what): void
    {
        if (!App::isMacOS()) {
            throw new Platform\Unsupported("Shell::$what is macOS only");
        }
        self::backend(); // the running app
    }

    private static function real(string $path): string
    {
        $real = realpath($path);
        return $real !== false ? $real : throw new RuntimeException("myphp: $path: no such file");
    }

    /** Starts an app of installedApps(), or brings it to the front if it runs. */
    public static function launchApp(InstalledApp $app): void
    {
        if ($app->path === '') {
            throw new \InvalidArgumentException('myphp: Shell::launchApp: the app has no path');
        }
        self::backend()->openApplication($app->path);
    }

    /** Plays the system's alert sound. */
    public static function beep(): void
    {
        self::backend()->beep();
    }

    private static function backend(): Platform\Shell
    {
        if (!App::running()) {
            throw new RuntimeException('myphp: Shell needs the running app (App::whenReady)');
        }
        return App::backend()->shell();
    }
}
