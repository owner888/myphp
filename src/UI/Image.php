<?php

declare(strict_types=1);

namespace MyPHP\UI;

use Closure;
use FFI\CData;
use MyPHP\{App, MemoryPressure, RunLoop};
use MyPHP\Native\{CoreImage, Fibers, ImageDecoder};
use MyPHP\Native\Mem;
use RuntimeException;

/**
 * A decoded image the UI draws with Context::image(): RGBA pixels at
 * their own size (at most $max on a side), put into the image atlas the
 * first frame they are drawn and again whenever the atlas starts over,
 * so the pixels stay (w*h*4 bytes), unless releasePixels() lets them go.
 * Make one once and keep it in the app's state; it is not a per-frame
 * object.
 */
final class Image
{
    private static int $next = 0;
    /** @internal Only while the incoming page is outside the clip, on the UI stack. */
    public static bool $offscreenBuild = false;
    private CoreImage|ImageDecoder|null $preparing = null;
    // Shares the successful decoder's CoW input, not a second copy or a path-based guess.
    private ?string $androidSource = null;
    /** @var ?\WeakReference<self> At most one upcoming image, without keeping it alive. */
    private static ?\WeakReference $ahead = null;

    /** @internal Advance native work only on frames the app was already drawing. */
    public static function advanceDecode(?FrameCounters $counts): void
    {
        $img = self::$ahead?->get();
        if ($img === null) {
            return;
        }
        if ($counts !== null) {
            $start = hrtime(true);
        }
        try {
            if ($img->preparing->advance()) {
                $img->takePixels();
                if ($img->released) {
                    $img->stageForUpload();
                }
            }
        } catch (RuntimeException $e) {
            // Do not fail a different window's frame. The consuming view
            // will use the normal decoder with the original input.
            $img->cancelPreparation();
            \MyPHP\Logger::warn('Image preparation failed: ' . $e->getMessage(), 'image');
        }
        if ($counts !== null) {
            $counts->imageAdvanceNs += hrtime(true) - $start;
        }
    }

    // Only a single, unextended lossless WebP chunk: no EXIF rotation,
    // animation or alternate frames. Keep the normal decoder for anything
    // else, including unsupported files and invalid or incomplete headers.
    private static function prepare(string $bytes, int $max): ?self
    {
        $len = strlen($bytes);
        if ($max < 1 || $len < 25 || $len > self::STAGING_BYTES || self::$ahead?->get() !== null
            || App::memoryPressure() !== MemoryPressure::Normal || substr($bytes, 0, 4) !== 'RIFF'
            || substr($bytes, 8, 8) !== 'WEBPVP8L' || $bytes[20] !== "\x2f" || (ord($bytes[24]) >> 5) !== 0
            || unpack('V', $bytes, 4)[1] !== $len - 8
            || ((unpack('V', $bytes, 16)[1] + 1) & ~1) !== $len - 20) {
            return null;
        }
        $counts = FrameCounters::building();
        if ($counts !== null) {
            $start = hrtime(true);
        }
        // VP8L stores the two dimensions minus one, in 14 bits each.
        $bits = unpack('V', $bytes, 21)[1];
        $w = ($bits & 0x3fff) + 1;
        $h = (($bits >> 14) & 0x3fff) + 1;
        if (max($w, $h) <= $max || $w * $h * 4 > self::STAGING_BYTES) {
            return null;
        }
        $android = App::isAndroid();
        if ($android) {
            // A valid Android header is not proof of a decodable payload. Only
            // overlap a smaller variant of an already successful file.
            if (!self::decodedLarger($bytes, $max) || ($job = ImageDecoder::prepare($bytes, $max)) === null) {
                return null;
            }
            [$tw, $th] = $job->size();
        } else {
            if (\MyPHP\Native\ImageIO::stillSize($bytes) !== [$w, $h]) {
                return null;
            }
            $k = $max / max($w, $h);
            $tw = max(1, (int) round($w * $k));
            $th = max(1, (int) round($h * $k));
            $job = CoreImage::start($bytes, $max, App::isIOS() ? ['w' => $tw, 'h' => $th] : null);
        }
        $img = new self(['w' => $tw, 'h' => $th, 'pix' => null, 'addr' => 0]);
        $img->decode = $android
            ? static fn() => ImageDecoder::decode($bytes, $max)
            : static fn() => CoreImage::decode($bytes, $max);
        $img->preparing = $job;
        $img->released = $android || App::isIOS();
        self::watchPressure();
        self::$ahead = \WeakReference::create($img);
        if ($counts !== null) {
            $counts->imageStarts++;
            $counts->imageStartNs += hrtime(true) - $start;
        }
        return $img;
    }

    private static function decodedLarger(string $bytes, int $max): bool
    {
        foreach (self::$fileCache as $image) {
            if ($image->androidSource === $bytes && max($image->w, $image->h) > $max) {
                return true;
            }
        }
        return false;
    }

    private function takePixels(): void
    {
        try {
            $d = $this->preparing->finish();
            if ($d['w'] !== $this->w || $d['h'] !== $this->h) {
                Mem::free($d['pix']);
                throw new RuntimeException('inconsistent decoded image dimensions');
            }
        } catch (RuntimeException $e) {
            // Do not leave a failed preparation in the successful file cache.
            $key = array_search($this, self::$fileCache, true);
            if ($key !== false) {
                unset(self::$fileCache[$key]);
            }
            throw $e;
        } finally {
            $this->cancelPreparation();
        }
        [$this->pix, $this->addr] = [$d['pix'], $d['addr']];
    }

    private function cancelPreparation(): void
    {
        if ($this->preparing !== null) {
            self::$ahead = null;
            $this->preparing = null;
        }
    }

    /** What the atlas holds it by, and its size: update() changes them where the size changes. */
    public string $key;
    public int $w, $h;
    /** Its pixels and their address, none while released. */
    private ?CData $pix = null;
    private int $addr = 0;
    /**
     * What decodes its pixels again, an image fromBytes() made's (and a
     * level of one's), and whether releasePixels() let them go: they are
     * decoded again when something needs them, and go again once uploaded
     * (the reference implementation's decode, released).
     * @var ?Closure(): array{w: int, h: int, pix: CData, addr: int}
     */
    private ?Closure $decode = null;
    private bool $released = false;
    /** That update() gave it new pixels the atlas has yet to take. @internal */
    public bool $updated = false;
    /** @internal how many times update() gave it new pixels, which a texture a shader reads it from was made of */
    public int $version = 0;
    /** Shows its pixels as squares when scaled up, sampled at the nearest rather than blended, as pixel art wants; its levels, smaller, stay smooth. */
    public bool $pixelated = false;
    /** @internal the canvas whose bitmap this is: its pixels are on the GPU (Canvas::bitmap) */
    public ?Canvas $canvas = null;
    /** @var list<Image> the image halved once, twice…, made as a smaller showing asks */
    private array $levels = [];

    private function __construct(array $decoded)
    {
        $this->key = 'img' . ++self::$next;
        $this->w = $decoded['w'];
        $this->h = $decoded['h'];
        $this->pix = $decoded['pix'];
        $this->addr = $decoded['addr'];
        \MyPHP\MemoryTrace::$active?->track($this);
    }

    /** @internal CPU RGBA only. Do not restore dropped pixels or count a canvas's GPU bitmap. */
    public function residentPixelBytes(): int
    {
        return $this->pix !== null && $this->canvas === null ? $this->w * $this->h * 4 : 0;
    }

    /**
     * Decodes a PNG, JPEG, HEIC or whatever else the system reads (Core
     * Image on macOS and iOS, AImageDecoder on Android), upright as its
     * orientation says, at most $max pixels on a side (the reference implementation's
     * DecodeBitmap), off the main thread: in a fiber (App::go) it waits
     * while the app draws and takes events; outside one, it blocks until
     * the image is there.
     */
    public static function fromBytes(string $bytes, int $max = 1024): self
    {
        $counts = FrameCounters::building();
        if ($counts !== null) {
            $start = hrtime(true);
        }
        $img = self::decoded(match (true) {
            App::isAndroid() => static fn(): array => ImageDecoder::decode($bytes, $max),
            PHP_OS_FAMILY === 'Linux' => static fn(): array => self::decodeGdkPixbuf($bytes, $max),
            PHP_OS_FAMILY === 'Windows' => static fn(): array => self::decodeWic($bytes, $max),
            default => static fn(): array => CoreImage::decode($bytes, $max),
        });
        if ($counts !== null) {
            $counts->buildImageDecodes++;
            $counts->buildImageDecodeNs += hrtime(true) - $start;
        }
        if (App::isIOS() || App::isAndroid()) {
            $img->stageForUpload();
        }
        return $img;
    }

    /** Decodes PNG/JPEG/WebP on Linux via GdkPixbuf, premultiplying alpha into a Mem-allocated RGBA buffer. @return array{w: int, h: int, pix: CData, addr: int} */
    private static function decodeGdkPixbuf(string $bytes, int $max): array
    {
        static $g = null;
        $g ??= \FFI::cdef('
            void* gdk_pixbuf_loader_new(void);
            int gdk_pixbuf_loader_write(void*, const char*, size_t, void**);
            int gdk_pixbuf_loader_close(void*, void**);
            void* gdk_pixbuf_loader_get_pixbuf(void*);
            void* gdk_pixbuf_apply_embedded_orientation(void*);
            void* gdk_pixbuf_scale_simple(void*, int, int, int);
            void* gdk_pixbuf_add_alpha(void*, int, unsigned char, unsigned char, unsigned char);
            int gdk_pixbuf_get_width(void*);
            int gdk_pixbuf_get_height(void*);
            int gdk_pixbuf_get_rowstride(void*);
            int gdk_pixbuf_get_n_channels(void*);
            unsigned char* gdk_pixbuf_get_pixels(void*);
            void g_object_unref(void*);
        ', 'libgdk_pixbuf-2.0.so.0');
        $loader = $g->gdk_pixbuf_loader_new();
        $ok = $bytes !== '' && $g->gdk_pixbuf_loader_write($loader, $bytes, strlen($bytes), null);
        $ok = $g->gdk_pixbuf_loader_close($loader, null) && $ok;
        $pb = $ok ? $g->gdk_pixbuf_loader_get_pixbuf($loader) : null;
        if ($pb === null) {
            $g->g_object_unref($loader);
            throw new RuntimeException('not an image GdkPixbuf can read');
        }
        $owned = [];
        $oriented = $g->gdk_pixbuf_apply_embedded_orientation($pb);
        if ($oriented !== null) {
            $pb = $owned[] = $oriented;
        }
        [$w, $h] = [$g->gdk_pixbuf_get_width($pb), $g->gdk_pixbuf_get_height($pb)];
        if (max($w, $h) > $max) {
            $k = $max / max($w, $h);
            [$w, $h] = [max(1, (int) round($w * $k)), max(1, (int) round($h * $k))];
            $pb = $owned[] = $g->gdk_pixbuf_scale_simple($pb, $w, $h, 2); // GDK_INTERP_BILINEAR
        }
        if ($g->gdk_pixbuf_get_n_channels($pb) !== 4) {
            $pb = $owned[] = $g->gdk_pixbuf_add_alpha($pb, 0, 0, 0, 0);
        }
        $stride = $g->gdk_pixbuf_get_rowstride($pb);
        $src = $g->gdk_pixbuf_get_pixels($pb);
        $n = $w * $h * 4;
        $raw = Mem::alloc($n);
        $dst = Svg\Layer::ffi()->cast('uint8_t*', $raw);
        $di = 0;
        for ($y = 0; $y < $h; $y++) {
            $si = $y * $stride;
            for ($x = 0; $x < $w; $x++, $si += 4, $di += 4) {
                $a = $src[$si + 3];
                if ($a === 255) {
                    $dst[$di] = $src[$si];
                    $dst[$di + 1] = $src[$si + 1];
                    $dst[$di + 2] = $src[$si + 2];
                    $dst[$di + 3] = 255;
                } elseif ($a === 0) {
                    $dst[$di] = $dst[$di + 1] = $dst[$di + 2] = $dst[$di + 3] = 0;
                } else {
                    $dst[$di] = (($src[$si] * $a) + 127) >> 8;
                    $dst[$di + 1] = (($src[$si + 1] * $a) + 127) >> 8;
                    $dst[$di + 2] = (($src[$si + 2] * $a) + 127) >> 8;
                    $dst[$di + 3] = $a;
                }
            }
        }
        foreach ($owned as $o) {
            $g->g_object_unref($o);
        }
        $g->g_object_unref($loader);
        return ['w' => $w, 'h' => $h, 'pix' => $raw, 'addr' => Mem::addr($raw)];
    }

    /** Decodes PNG/JPEG on Windows via WIC, premultiplying alpha into a Mem-allocated RGBA buffer. @return array{w: int, h: int, pix: CData, addr: int} */
    private static function decodeWic(string $bytes, int $max): array
    {
        $rgba = \MyPHP\Native\Wic::pixels($bytes, $max);
        // Wic::pixels returns straight RGBA; determine dimensions from image header or Wic
        $info = @getimagesizefromstring($bytes);
        [$ow, $oh] = $info !== false ? [$info[0], $info[1]] : [1, 1];
        if (max($ow, $oh) > $max) {
            $k = $max / max($ow, $oh);
            [$w, $h] = [max(1, (int) round($ow * $k)), max(1, (int) round($oh * $k))];
        } else {
            [$w, $h] = [$ow, $oh];
        }
        $n = strlen($rgba);
        $raw = Mem::alloc(max(4, $n));
        \FFI::memcpy($raw, $rgba, $n);
        $dst = Svg\Layer::ffi()->cast('uint8_t*', $raw);
        for ($i = 0; $i < $n; $i += 4) {
            $a = $dst[$i + 3];
            if ($a < 255 && $a > 0) {
                $dst[$i] = (($dst[$i] * $a) + 127) >> 8;
                $dst[$i + 1] = (($dst[$i + 1] * $a) + 127) >> 8;
                $dst[$i + 2] = (($dst[$i + 2] * $a) + 127) >> 8;
            } elseif ($a === 0) {
                $dst[$i] = $dst[$i + 1] = $dst[$i + 2] = 0;
            }
        }
        return ['w' => $w, 'h' => $h, 'pix' => $raw, 'addr' => Mem::addr($raw)];
    }

    /**
     * The image $decode decodes, which it keeps to decode it again after
     * releasePixels(): it gives the same pixels each time.
     * @internal fromBytes, tests
     * @param Closure(): array{w: int, h: int, pix: CData, addr: int} $decode
     */
    public static function decoded(Closure $decode): self
    {
        $img = new self($decode());
        $img->decode = $decode;
        return $img;
    }

    /** An image of $w × $h premultiplied RGBA pixels, four bytes a pixel, top row first. */
    public static function fromPixels(int $w, int $h, string $rgba): self
    {
        $n = $w * $h * 4;
        if (strlen($rgba) !== $n) {
            throw new RuntimeException("image {$w}x{$h} needs $n bytes, got " . strlen($rgba));
        }
        $pix = Mem::alloc($n);
        \FFI::memcpy($pix, $rgba, $n);
        return new self(['w' => $w, 'h' => $h, 'pix' => $pix, 'addr' => Mem::addr($pix)]);
    }

    /** @internal the bitmap of $c, whose pixels the GPU holds */
    public static function ofCanvas(Canvas $c): self
    {
        $pix = Mem::alloc(4);
        $img = new self(['w' => $c->w, 'h' => $c->h, 'pix' => $pix, 'addr' => Mem::addr($pix)]);
        $img->canvas = $c;
        return $img;
    }

    /** @var array<string, self> cached system symbols by name/size/rgb/weight/scale */
    private static array $symbolCache = [];
    /** @var array<string, self> cached file images by path/mtime/max */
    private static array $fileCache = [];
    private const FILE_LIMIT = 64;
    /** @var array<string, object{done: bool, image: ?self, error: ?string}> file requests currently suspended in a decoder */
    private static array $loading = [];

    // Phones discard CPU pixels after upload. Discarding them at decode
    // time makes the first paint decode again on the UI stack. Stage at
    // most one default atlas page, without keeping the images themselves.
    private const STAGING_BYTES = 2048 * 2048 * 4;
    /** @var ?\WeakMap<self, int> Pending first reads, oldest first. */
    private static ?\WeakMap $pending = null;

    private function stageForUpload(): void
    {
        $this->released = true;
        $size = $this->residentPixelBytes();
        if ($size > self::STAGING_BYTES || App::memoryPressure() !== MemoryPressure::Normal) {
            $this->drop();
            return;
        }
        self::watchPressure();
        foreach (self::$pending as $bytes) {
            $size += $bytes;
        }
        // Removing the current key advances a WeakMap iterator. Walk a
        // snapshot only on eviction, so adjacent images are not skipped.
        if ($size > self::STAGING_BYTES || count(self::$pending) >= self::FILE_LIMIT) {
            foreach (clone self::$pending as $image => $bytes) {
                $size -= $bytes;
                $image->drop();
                if ($size <= self::STAGING_BYTES && count(self::$pending) < self::FILE_LIMIT) {
                    break;
                }
            }
        }
        self::$pending[$this] = $this->residentPixelBytes();
    }

    private static function watchPressure(): void
    {
        if (self::$pending === null) {
            self::$pending = new \WeakMap();
            App::onDidResignActive(self::discardPending(...));
            App::onMemoryPressure(static function (MemoryPressure $level): void {
                if ($level !== MemoryPressure::Normal) {
                    self::discardPending();
                }
            });
        }
    }

    private static function discardPending(): void
    {
        self::$ahead?->get()?->cancelPreparation();
        foreach (clone self::$pending as $image => $_) {
            $image->drop();
        }
    }

    /**
     * SF Symbol $name (gearshape, play.fill, speaker.wave.2.fill…), the
     * system's icon of that name, at $size points in $rgb, of $weight
     * (NSFontWeight: -0.8 ultra-light, 0 regular, 0.23 semibold, 0.4 bold,
     * 0.62 black), in $scale pixels a point (2 for a Retina screen, which
     * Context::image shows it at its size on), as the system draws it
     * (Platform\Symbols): on macOS the SF Symbol, which throws for a name
     * the system has no symbol of; on Linux the GTK icon theme's symbolic
     * icon Linux\Symbols maps the name to, its weight not drawn, and a
     * transparent square of the size, told once in the log, for a name
     * with none.
     */
    public static function symbol(
        string $name,
        float $size,
        int $rgb = 0xffffff,
        float $weight = 0.0,
        float $scale = 2.0,
    ): self {
        $key = sprintf('%s/%.2f/%d/%.2f/%.2f', $name, $size, $rgb, $weight, $scale);
        if (isset(self::$symbolCache[$key])) {
            return self::$symbolCache[$key];
        }
        if (count(self::$symbolCache) >= 256) {
            array_shift(self::$symbolCache);
        }
        [$w, $h, $rgba] = \MyPHP\App::backend()->symbols()->draw($name, $size, $weight, $rgb, $scale);
        return self::$symbolCache[$key] = self::fromPixels($w, $h, $rgba);
    }

    /** Decodes as fromBytes; caches by path, mtime and max. Concurrent Fiber requests share the result. */
    public static function fromFile(string $path, int $max = 1024): self
    {
        $mtime = @filemtime($path);
        $key = "$path:$mtime:$max";
        if ($mtime !== false && isset(self::$fileCache[$key])) {
            return self::$fileCache[$key];
        }
        // Only a Fiber can join. A synchronous caller must never pump the
        // loop waiting for the Fiber that will publish the result.
        $join = $mtime !== false && \Fiber::getCurrent() !== null;
        while ($join && isset(self::$loading[$key])) {
            $pending = self::$loading[$key];
            $ready = static fn(): bool => $pending->done;
            if (App::running()) {
                RunLoop::await($ready);
            } else {
                Fibers::until($ready);
            }
            if ($pending->image !== null) {
                return $pending->image;
            }
            if ($pending->error !== null) {
                throw new RuntimeException($pending->error);
            }
            // A cancelled owner left no result. Recheck for a successor.
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException("cannot read image $path");
        }
        if ($mtime === false) {
            return self::fromBytes($bytes, $max);
        }
        if ($join) {
            $pending = self::$loading[$key] = (object) ['done' => false, 'image' => null, 'error' => null];
        }
        try {
            $img = self::$offscreenBuild && !$join && !isset(self::$loading[$key]) && (PHP_OS_FAMILY === 'Darwin' || App::isAndroid())
                ? self::prepare($bytes, $max) : null;
            if ($img === null) {
                $img = self::fromBytes($bytes, $max);
                if (App::isAndroid() && strlen($bytes) <= self::STAGING_BYTES && substr($bytes, 8, 8) === 'WEBPVP8L') {
                    $img->androidSource = $bytes;
                }
            }
            // A synchronous lookup may have won while the decoder ran.
            if (isset(self::$fileCache[$key])) {
                $img = self::$fileCache[$key];
            } else {
                if (count(self::$fileCache) >= self::FILE_LIMIT) {
                    array_shift(self::$fileCache);
                }
                self::$fileCache[$key] = $img;
            }
            if ($join) {
                $pending->image = $img;
            }
            return $img;
        } catch (RuntimeException $e) {
            if ($join) {
                $pending->error = $e->getMessage();
            }
            throw $e;
        } finally {
            if ($join) {
                unset(self::$loading[$key]);
                $pending->done = true;
                if (App::running()) {
                    RunLoop::completed();
                }
            }
        }
    }

    /**
     * Shows $w × $h premultiplied RGBA pixels in place of the image's, for
     * one that changes as video does: of the same
     * size, they go into the image's slot of the atlas, which the GPU
     * uploads, where a new image a frame would take a slot each; of
     * another, the image is drawn anew. Its smaller levels are made again.
     */
    public function update(int $w, int $h, string $rgba): void
    {
        if ($this->canvas !== null) {
            throw new RuntimeException("myphp: a canvas's bitmap is drawn by Canvas::draw");
        }
        $n = $w * $h * 4;
        if (strlen($rgba) !== $n) {
            throw new RuntimeException("image {$w}x{$h} needs $n bytes, got " . strlen($rgba));
        }
        $this->cancelPreparation();
        unset(self::$pending[$this]);
        $this->androidSource = null;
        // The pixels are no longer what it decoded: it keeps them.
        [$this->decode, $this->released] = [null, false];
        if ($w !== $this->w || $h !== $this->h) {
            $this->drop();
            $this->w = $w;
            $this->h = $h;
            $this->key = 'img' . ++self::$next; // a slot of its new size
        } else {
            $this->updated = true;
        }
        if ($this->pix === null) {
            $this->pix = Mem::alloc($n);
            $this->addr = Mem::addr($this->pix);
        }
        \FFI::memcpy($this->pix, $rgba, $n);
        $this->version++;
        $this->levels = [];
    }

    /** The size of the image in pixels, which Context::image shows as points. @return array{0: int, 1: int} */
    public function size(): array
    {
        return [$this->w, $this->h];
    }

    /** Makes the image pixelated ($pixelated) and returns it. */
    public function pixelated(): self
    {
        $this->pixelated = true;
        return $this;
    }

    /** The pixels, premultiplied RGBA, four bytes a pixel, top row first. */
    public function pixels(): string
    {
        if ($this->canvas !== null) {
            throw new RuntimeException("myphp: a canvas's pixels are on the GPU");
        }
        $this->restore();
        $s = \FFI::string($this->pix, $this->w * $this->h * 4);
        if ($this->released) {
            $this->drop();
        }
        return $s;
    }

    /**
     * Lets go of the pixels of an image fromBytes() made, and of its
     * smaller levels, keeping the copies the GPU took: it draws as before
     *. They are decoded again from the bytes it
     * keeps when something needs them, as the image atlas starting over or
     * a level for drawing it smaller, and go again once uploaded; the bytes
     * cost a fraction of the pixels. An image fromPixels() made, a
     * canvas's, a symbol, or one update() changed has nothing else to make
     * its pixels from, and keeps them. Call it once the image has shown.
     */
    public function releasePixels(): void
    {
        $this->cancelPreparation();
        if ($this->released) {
            if (isset(self::$pending[$this])) {
                $this->drop();
            }
            return;
        }
        if ($this->decode === null || $this->canvas !== null) {
            return;
        }
        $this->released = true;
        $this->drop();
        foreach ($this->levels as $i => $lvl) {
            [$lvl->decode, $lvl->released] = [$this->levelDecode($i), true];
            $lvl->drop();
        }
    }

    /**
     * The address of its pixels, decoded again if released, for the atlas
     * or a texture to copy; uploaded() says it has.
     * @internal
     */
    public function address(): int
    {
        $this->restore();
        unset(self::$pending[$this]); // A borrowed pointer is no longer evictable.
        return $this->addr;
    }

    /** The atlas or a texture took the pixels: a released image lets them go again. @internal */
    public function uploaded(): void
    {
        if ($this->released) {
            $this->drop();
        }
    }

    private function restore(): void
    {
        if ($this->pix !== null || $this->decode === null) {
            return;
        }
        if ($this->preparing !== null) {
            if (\Fiber::getCurrent() !== null) {
                // A frame or another reader may take the result while we sleep.
                $ready = fn(): bool => $this->preparing === null || $this->preparing->advance();
                if ($this->preparing instanceof ImageDecoder && App::running()) {
                    RunLoop::await($ready);
                } else {
                    Fibers::until($ready);
                }
                if ($this->preparing === null) {
                    $this->restore();
                    return;
                }
            }
            $counts = FrameCounters::$painting ?? FrameCounters::building();
            if ($counts !== null) {
                $started = hrtime(true);
            }
            $this->takePixels();
            if ($counts !== null) {
                $counts->imageJoins++;
                $counts->imageJoinNs += hrtime(true) - $started;
            }
            return;
        }
        $counts = FrameCounters::$painting;
        if ($counts !== null) {
            $started = hrtime(true);
        }
        $d = ($this->decode)();
        if ($counts !== null) {
            $counts->paintImageRestores++;
            $counts->paintImageRestoreNs += hrtime(true) - $started;
        }
        [$this->pix, $this->addr] = [$d['pix'], $d['addr']];
    }

    private function drop(): void
    {
        if ($this->pix === null) {
            return;
        }
        unset(self::$pending[$this]);
        Mem::free($this->pix);
        [$this->pix, $this->addr] = [null, 0];
    }

    /** What decodes level $i again, $i + 1 halvings of the image decoded again. @return Closure(): array{w: int, h: int, pix: CData, addr: int} */
    private function levelDecode(int $i): Closure
    {
        $decode = $this->decode;
        return static function () use ($decode, $i): array {
            $img = new self($decode());
            for ($j = 0; $j <= $i; $j++) {
                $img = $img->halved();
            }
            $d = ['w' => $img->w, 'h' => $img->h, 'pix' => $img->pix, 'addr' => $img->addr];
            [$img->pix, $img->addr] = [null, 0]; // its pixels the level's now
            return $d;
        };
    }

    /**
     * The image, or a halving of it, for showing $shrink times smaller
     * than its pixels, as the reference implementation's smaller: far smaller than its pixels, a
     * level of it, so it is sampled smooth rather than aliased. Levels are
     * made once and kept.
     */
    public function smaller(float $shrink): self
    {
        if ($shrink < 2 || $this->canvas !== null) {
            return $this;
        } // a canvas has no pixels here to halve
        $k = (int) log($shrink, 2); // halvings that stay as large
        $img = $this;
        for ($i = 0; $i < $k; $i++) {
            if ($i === count($this->levels)) {
                if ($img->w < 2 && $img->h < 2) {
                    return $img;
                }
                $counts = FrameCounters::$painting;
                if ($counts !== null) {
                    $started = hrtime(true);
                }
                $lvl = $img->halved();
                if ($counts !== null) {
                    $counts->imageLevels++;
                    $counts->imageLevelNs += hrtime(true) - $started;
                }
                if ($this->released) {
                    [$lvl->decode, $lvl->released] = [$this->levelDecode($i), true];
                }
                $this->levels[] = $lvl;
            }
            $img = $this->levels[$i];
        }
        return $img;
    }

    private const HALF_API = 'void myphp_image_half(const void *src, void *dst, size_t w, size_t h);';
    private static ?\FFI $half = null;

    /** This image half as large, each pixel the average of the 2 × 2 it covers, of premultiplied colors; an odd last row or column counts twice. */
    private function halved(): self
    {
        $w = max(1, intdiv($this->w + 1, 2));
        $h = max(1, intdiv($this->h + 1, 2));
        $this->restore();
        // A desktop preview can request phone UI without a phone launcher.
        // Only Embed can load the kernel; host tests can bind it explicitly.
        if ((PHP_SAPI === 'embed' || self::$half !== null) && (App::isAndroid() || App::isIOS())) {
            // One synchronous call per new level. Both buffers are still
            // owned here; the launcher neither allocates nor frees pixels.
            $f = self::$half ??= \FFI::cdef(self::HALF_API, App::isAndroid() ? 'libmyphp.so' : null);
            $raw = Mem::alloc($w * $h * 4);
            $f->myphp_image_half($this->pix, $raw, $this->w, $this->h);
        } else {
            $raw = $this->halfPixels($w, $h);
        }
        if ($this->released) {
            $this->drop();
        }
        return new self(['w' => $w, 'h' => $h, 'pix' => $raw, 'addr' => Mem::addr($raw)]);
    }

    private function halfPixels(int $w, int $h): CData
    {
        $f = Svg\Layer::ffi();
        $raw = Mem::alloc($w * $h * 4);
        $dst = $f->cast('uint32_t*', $raw);
        // Two neighboring pixels per word. Odd strides would misalign every
        // second row, so assemble those pairs and repeat the last pixel.
        $pairs = $this->w % 2 === 0;
        $src = $f->cast($pairs ? 'int64_t*' : 'uint32_t*', $this->pix);
        $stride = $pairs ? $w : $this->w;
        $mask = 0x00ff00ff00ff00ff;
        $di = 0;
        for ($y = 0; $y < $h; $y++) {
            $r0 = 2 * $y * $stride;
            $r1 = min((2 * $y) + 1, $this->h - 1) * $stride;
            for ($x = 0; $x < $w; $x++) {
                if ($pairs) {
                    $a = $src[$r0 + $x];
                    $b = $src[$r1 + $x];
                } else {
                    $left = 2 * $x;
                    $right = min($left + 1, $stride - 1);
                    $a = $src[$r0 + $left] | ($src[$r0 + $right] << 32);
                    $b = $src[$r1 + $left] | ($src[$r1 + $right] << 32);
                }
                // Sum vertically in 16-bit lanes, then fold the right pixel
                // onto the left. Round each channel with (sum + 2) >> 2;
                // for the high bytes combine the division and placement.
                $rb = ($a & $mask) + ($b & $mask);
                $ga = (($a >> 8) & $mask) + (($b >> 8) & $mask);
                $dst[$di++] = ((($rb + ($rb >> 32) + 0x00020002) >> 2) & 0x00ff00ff)
                    | ((($ga + ($ga >> 32) + 0x00020002) << 6) & 0xff00ff00);
            }
        }
        return $raw;
    }

    public function __destruct()
    {
        $this->drop();
    }
}
