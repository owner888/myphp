<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\{App, PathName};
use RuntimeException;

/**
 * The pictures AsyncImage loaded, kept on disk from one run of the app to
 * the next, as URLSession's URLCache keeps those of SwiftUI's: a file for
 * each URL in image_cache of App::path(Cache), named by the URL's SHA-256
 * (an address can hold a key). Past MAX bytes in all, the least recently
 * shown go until half of that is free, as Media\ThumbnailCache's do.
 *
 * A file: "MIC", its version, until when the picture holds without asking
 * the server (Unix seconds, 64-bit little-endian), whether it waits for
 * the server's answer after that (8 bits), the lengths of its ETag and its
 * Last-Modified (16 bits each) and of the picture (32 bits), then the
 * three.
 * @internal AsyncImage
 */
final class AsyncImageStore
{
    public const VERSION = 1, MAX = 100 << 20;
    private const MAGIC = 'MIC', HEAD = 21;
    /** RFC 9111, 1.2.2: what a longer max-age is taken for. */
    private const LONGEST = 1 << 31;

    private static ?self $default = null;
    /** The bytes kept in all, counted at the first picture written. */
    private ?int $total = null;

    public function __construct(
        private readonly string $dir,
        private readonly int $max = self::MAX,
    ) {}

    /** The app's: image_cache in its caches. */
    public static function default(): self
    {
        return self::$default ??= new self(App::path(PathName::Cache) . '/image_cache');
    }

    /** The picture kept of $url, null when there is none. */
    public function get(string $url): ?AsyncImageKept
    {
        $file = $this->file($url);
        $s = is_file($file) ? @file_get_contents($file) : false;
        if ($s === false || strlen($s) < self::HEAD || substr($s, 0, 4) !== self::MAGIC . chr(self::VERSION)) {
            return null;
        }
        ['until' => $until, 'asks' => $asks, 'e' => $e, 'm' => $m, 'n' => $n] = unpack('Puntil/Casks/ve/vm/Vn', $s, 4);
        if (strlen($s) !== (self::HEAD + $e + $m + $n)) { // cut short: a disk's fault, as it is written whole
            return null;
        }
        @touch($file, (int) filemtime($file), time()); // shown now: its access time, which evict() goes by
        return new AsyncImageKept(
            substr($s, self::HEAD + $e + $m),
            $until,
            $asks === 1,
            substr($s, self::HEAD, $e),
            substr($s, self::HEAD + $e, $m),
        );
    }

    /**
     * Keeps $bytes, the picture of $url, as long as the server's $headers
     * say (RFC 9111); not at all when they say no-store.
     * @param array<string, string> $headers by their names in lower case
     */
    public function put(string $url, string $bytes, array $headers): void
    {
        $kept = self::told($bytes, $headers);
        if ($kept === null) {
            $this->forget($url);
            return;
        }
        $this->write($url, $kept);
    }

    /**
     * The server has $kept of $url still: it holds anew, as $headers say.
     * @param array<string, string> $headers by their names in lower case
     */
    public function renew(string $url, AsyncImageKept $kept, array $headers): void
    {
        $now = self::told($kept->bytes, $headers + ['etag' => $kept->etag, 'last-modified' => $kept->modified]);
        if ($now === null) {
            $this->forget($url);
        } elseif ($now != $kept) { // a server that says nothing of caching costs no write
            $this->write($url, $now);
        }
    }

    public function forget(string $url): void
    {
        @unlink($this->file($url));
    }

    /** $bytes with what $headers say of them, null when they may not be kept. @param array<string, string> $headers */
    private static function told(string $bytes, array $headers): ?AsyncImageKept
    {
        $said = strtolower($headers['cache-control'] ?? '');
        $has = static fn(string $word): bool => preg_match("/(?:^|[\\s,])$word(?:$|[\\s,=])/", $said) === 1;
        if ($has('no-store')) {
            return null;
        }
        $until = 0;
        if ($has('no-cache')) {
            // It may be kept, and shown once the server says it is the same.
        } elseif (preg_match('/(?:^|[\s,])max-age="?(\d+)/', $said, $m) === 1) {
            $until = time() + max(0, min((int) $m[1], self::LONGEST) - (int) ($headers['age'] ?? 0));
        } elseif (($end = strtotime($headers['expires'] ?? '')) !== false) { // by the server's clock, which need not be the device's
            $until = time() + max(0, $end - (strtotime($headers['date'] ?? '') ?: time()));
        }
        [$etag, $modified] = [$headers['etag'] ?? '', $headers['last-modified'] ?? ''];
        return new AsyncImageKept(
            $bytes,
            $until,
            $has('no-cache') || $has('must-revalidate'),
            strlen($etag) > 0xFFFF ? '' : $etag,
            strlen($modified) > 0xFFFF ? '' : $modified,
        );
    }

    /** Through a temporary file, so that another run of the app never reads half a picture. */
    private function write(string $url, AsyncImageKept $kept): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new RuntimeException("myphp: cannot create {$this->dir}");
        }
        $s = self::MAGIC . chr(self::VERSION)
            . pack('PCvvV', $kept->until, $kept->asks ? 1 : 0, strlen($kept->etag), strlen($kept->modified), strlen($kept->bytes))
            . $kept->etag . $kept->modified . $kept->bytes;
        if (strlen($s) > ($this->max / 2)) { // it would push out all the others
            $this->forget($url);
            return;
        }
        $this->evict(strlen($s));
        $file = $this->file($url);
        $tmp = "$file." . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $s) !== strlen($s) || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException("myphp: cannot write the pictures' cache $file");
        }
        $this->total += strlen($s);
    }

    /** Makes room for $bytes more. The folder is read at the first picture of a run, then only when the count is past MAX. */
    private function evict(int $bytes): void
    {
        if ($this->total !== null && ($this->total + $bytes) <= $this->max) {
            return;
        }
        $files = [];
        $this->total = 0;
        foreach (scandir($this->dir) ?: [] as $name) {
            $f = "{$this->dir}/$name";
            if ($name[0] === '.' || !is_file($f)) {
                continue;
            }
            $st = stat($f);
            $files[] = [$st['atime'], $st['size'], $f];
            $this->total += $st['size'];
        }
        if (($this->total + $bytes) <= $this->max) {
            return;
        }
        sort($files);
        foreach ($files as [, $size, $f]) {
            if (($this->total + $bytes) <= ($this->max / 2)) {
                break;
            }
            @unlink($f);
            $this->total -= $size;
        }
    }

    private function file(string $url): string
    {
        return $this->dir . '/' . hash('sha256', $url);
    }
}

/** @internal A picture of AsyncImageStore's, and what its server said of it. */
final readonly class AsyncImageKept
{
    public function __construct(
        public string $bytes,
        /** Until when it holds without asking the server, in Unix seconds; 0 when the server did not say. */
        public int $until,
        /** Whether it waits for the server's answer after that (no-cache, must-revalidate), instead of showing meanwhile. */
        public bool $asks,
        public string $etag,
        public string $modified,
    ) {}

    public function holds(): bool
    {
        return time() < $this->until;
    }

    /** Whether it may show before the server answers. */
    public function shows(): bool
    {
        return !$this->asks || $this->holds();
    }

    /** Has the server send the picture only if it changed. @return array<string, string> */
    public function conditions(): array
    {
        return array_filter(
            ['If-None-Match' => $this->etag, 'If-Modified-Since' => $this->modified],
            static fn(string $v): bool => $v !== '',
        );
    }
}
