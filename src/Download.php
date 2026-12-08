<?php
declare(strict_types=1);

namespace MyPHP;

/** A download that ended, given to a page's 'downloadDone' listeners (mygo's Download): $error is why it failed, null when it did not. */
final class Download
{
    public function __construct(
        public readonly string $url,
        public readonly string $path,
        public readonly ?string $error = null,
    ) {}

    /** @internal the file name a download suggests, without directories (mygo's DownloadStarted) */
    public static function fileName(string $suggested): string
    {
        $name = basename('/' . str_replace('\\', '/', $suggested));
        // Keep the server's suggestion a single visible path component,
        // never a control/bidi-disguised filename or a hidden dot file.
        $name = preg_replace('/[\x00-\x1f\x7f\x{200e}\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u', '_', $name) ?? '';
        $name = ltrim(trim($name), '. ');
        $name = mb_strcut($name, 0, 255, 'UTF-8');
        return $name === '' ? 'download' : $name;
    }

    /** @internal $path, or numbered as "name (2).ext" when a file has its name (mygo's uniquePath) */
    public static function uniquePath(string $path): string
    {
        if (!file_exists($path) && !is_link($path)) {
            return $path;
        }
        $ext = pathinfo($path, PATHINFO_EXTENSION);
        $base = $ext === '' ? $path : substr($path, 0, -strlen($ext) - 1);
        for ($i = 2; ; $i++) {
            $p = "$base ($i)" . ($ext === '' ? '' : ".$ext");
            if (!file_exists($p) && !is_link($p)) {
                return $p;
            }
        }
    }
}
