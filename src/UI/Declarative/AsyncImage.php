<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\{App, Http, Logger};
use MyPHP\UI\{Context, Image, Node, Runtime};
use MyPHP\UI\Reactive\Observer;

/**
 * AsyncImage, as SwiftUI's: loads a picture from $url over HTTP(S) in a
 * fiber, caches it in memory across frames and views and on disk from one
 * run of the app to the next (AsyncImageStore), and shows a spinner (or
 * $placeholder) while it loads, then the ImageView (or $content($img)).
 */
final class AsyncImage extends View
{
    private const MAX_CACHE = 64;
    /** How long a window's first frame waits in all for pictures kept on disk. The rest of them come in the frames after it. */
    private const FIRST_FRAME_NS = 50_000_000;

    /** @var array<string, Image> */
    private static array $cache = [];
    /** @var array<string, \WeakMap<AsyncImageRequest, true>> */
    private static array $loading = [];
    /** @var array<string, true> the URLs whose server answered in this run: what the disk has of them is its answer */
    private static array $asked = [];
    /** @var ?\WeakMap<Runtime, int> how long the window's first frame waited, in nanoseconds */
    private static ?\WeakMap $waited = null;
    /** @var ?\WeakMap<\MyPHP\UI\ListState, array<string, AsyncImageRequest>> */
    private static ?\WeakMap $lists = null;
    private static int $generation = 0;
    private readonly ?Closure $phase;

    private bool $resizable = false, $fit = false, $fill = false;

    public function __construct(
        public readonly ?string $url,
        public readonly float $scale = 1.0,
        public readonly ?Closure $content = null,
        public readonly ?Closure $placeholder = null,
        public readonly int $maxSize = 1024,
        ?Closure $phase = null,
    ) {
        // PHP cannot overload content(Image) and content(AsyncImagePhase).
        if ($phase === null && $content !== null && $placeholder === null) {
            $param = (new \ReflectionFunction($content))->getParameters()[0] ?? null;
            $type = $param?->getType();
            if ($type instanceof \ReflectionNamedType && is_a($type->getName(), AsyncImagePhase::class, true)) {
                $phase = $content;
            }
        }
        $this->phase = $phase;
    }

    public function resizable(): static
    {
        $this->resizable = true;
        return $this;
    }

    public function scaledToFit(): static
    {
        $this->fit = true;
        $this->fill = false;
        return $this;
    }

    public function scaledToFill(): static
    {
        $this->fill = true;
        $this->fit = false;
        return $this;
    }

    public function aspectRatio(\ContentMode $contentMode = \ContentMode::fit): static
    {
        return $contentMode === \ContentMode::fill ? $this->scaledToFill() : $this->scaledToFit();
    }

    /** Clears the in-memory image cache. What is kept on disk shows again, and the server is asked anew. */
    public static function clearCache(): void
    {
        self::$cache = self::$asked = [];
        self::$lists = null;
        self::$generation++;
    }

    protected function build(Context $c, Env $env): ?Node
    {
        $url = trim((string) $this->url);
        $key = self::$generation . ':' . $this->maxSize . ':' . $url;
        $box = $c->column(0, 0)->center();
        $rt = $c->runtime;
        $list = $c->rowList();
        if ($list !== null && $rt !== null && $url !== '') {
            // A lazy row leaving the viewport is not a new user retry.
            // Share the request, not a negative result in the global image cache.
            $mount = $rt->local($box->id, static fn() => new AsyncImageMount(), AsyncImageMount::class);
            if ($mount->request?->key !== $key) {
                self::$lists ??= new \WeakMap();
                self::$lists[$list] ??= [];
                if (!isset(self::$lists[$list][$key])) {
                    if (count(self::$lists[$list]) >= self::MAX_CACHE) {
                        array_shift(self::$lists[$list]);
                    }
                    self::$lists[$list][$key] = new AsyncImageRequest();
                }
                $mount->request = self::$lists[$list][$key];
            }
            $request = $mount->request;
        } else {
            $request = $rt?->local($box->id, static fn() => new AsyncImageRequest(), AsyncImageRequest::class)
                ?? new AsyncImageRequest();
        }
        if ($request->key !== $key) {
            $request->key = $key;
            $request->reset();
        }
        $image = self::$cache[$key] ?? null;
        if ($image !== null && array_key_last(self::$cache) !== $key) { // the least recently shown goes first, not one in view
            unset(self::$cache[$key]);
            self::$cache[$key] = $image;
        }
        if ($url !== '' && ($image === null || isset(self::$loading[$key]))) { // one kept on disk shows while the server is asked for a newer
            if ($image === null && $rt?->frameNumber === 1) {
                $image = $this->atOnce($rt, $url, $key);
            }
            Observer::track($request, 'phase');
            if ($request->error === null) {
                $request->runtime = $rt === null ? null : \WeakReference::create($rt);
                $this->load($key, $url, $request);
            } elseif (isset(self::$loading[$key])) {
                // A different mount can supply a success, not reset this mount's retry budget.
                self::$loading[$key][$request] = true;
            }
        }
        if ($image !== null && $request->error !== null) {
            $request->reset();
        }
        $view = $image === null ? null : new ImageView($image);
        if ($this->phase !== null) {
            $error = $image === null ? $request->error : null;
            $retry = $error === null ? null : static function () use ($request, $key, $error): void {
                if ($request->key === $key && $request->error === $error) {
                    $request->reset();
                    $request->wake();
                }
            };
            $view = ($this->phase)(new AsyncImagePhase($view, $error, $retry));
        } elseif ($view !== null) {
            $view = $this->content === null ? $view : ($this->content)($view);
        } elseif ($this->placeholder !== null) {
            $view = ($this->placeholder)();
        } elseif ($url !== '' && $request->error === null) {
            $c->spinner();
        }
        if ($view instanceof ImageView) {
            if ($this->resizable) {
                $view->resizable();
            }
            if ($this->fit) {
                $view->scaledToFit();
            } elseif ($this->fill) {
                $view->scaledToFill();
            }
        }
        if ($view instanceof View) {
            $view->render($c, $env->inBox());
        }
        $c->end();
        View::takeRoom($box, $env->axis, $this->resizable ? View::FLEX_X | View::FLEX_Y : View::flexOfKids($box));
        return $box;
    }

    private function load(string $key, string $url, AsyncImageRequest $request): void
    {
        $pending = isset(self::$loading[$key]);
        self::$loading[$key] ??= new \WeakMap();
        self::$loading[$key][$request] = true;
        if ($pending) {
            return;
        }
        $max = $this->maxSize;
        $generation = self::$generation;
        App::go(static function () use ($url, $key, $max, $generation): void {
            $error = null;
            $new = false;
            try {
                $new = self::fetch($url, $key, $max, $generation);
            } catch (\Throwable $e) {
                // A synchronous failure's trace can run through Fiber::start into the
                // view build. Keep the message and code, never its arguments or chain.
                $error = new \RuntimeException($e->getMessage(), (int) $e->getCode());
                (new \ReflectionProperty(\Exception::class, 'trace'))->setValue($error, []);
            }
            $listeners = self::$loading[$key];
            unset(self::$loading[$key]);
            if ($new || $error !== null) {
                self::tell($listeners, $key, $error);
            }
        });
    }

    /**
     * Loads the picture of $url into the cache. One kept on disk shows at
     * once; unless what its server said of it still holds, the server is
     * then asked whether it has another.
     * @return bool whether the cache has a picture the views were not told of
     */
    private static function fetch(string $url, string $key, int $max, int $generation): bool
    {
        $store = self::disk(static fn(): AsyncImageStore => AsyncImageStore::default());
        $kept = $store?->get($url);
        $shown = isset(self::$cache[$key]); // a first frame took the one kept (atOnce)
        if (!$shown && $kept !== null && self::shows($url, $kept)) {
            try {
                self::hold($key, Image::fromBytes($kept->bytes, $max), $generation);
                $shown = true;
                self::tell(self::$loading[$key], $key, null);
            } catch (\RuntimeException) { // it decoded when it was kept: a fault of the disk's. Loaded again
                $store->forget($url);
                $kept = null;
            }
        }
        if ($shown && $kept !== null && (isset(self::$asked[$url]) || $kept->holds())) {
            return false;
        }
        try {
            $r = Http::get($url, $kept?->conditions() ?? []);
            if ($kept !== null && ($r->status === 304 || $r->ok() && $r->body === $kept->bytes)) {
                self::$asked[$url] = true;
                self::disk(static fn() => $store->renew($url, $kept, $r->headers));
                $shown || self::hold($key, Image::fromBytes($kept->bytes, $max), $generation);
                return !$shown;
            }
            if (!$r->ok() || $r->body === '') {
                throw new \RuntimeException("Image request failed (HTTP {$r->status})", $r->status);
            }
            $image = Image::fromBytes($r->body, $max);
        } catch (\Throwable $e) {
            if (in_array($e->getCode(), [404, 410], true) || ($r ?? null)?->status === 304) { // gone, or the same as one that decodes no more: loaded whole next
                $store?->forget($url);
            }
            return $shown ? false : throw $e; // without a connection, what was kept stays in view
        }
        self::$asked[$url] = true;
        self::hold($key, $image, $generation);
        self::disk(static fn() => $store?->put($url, $r->body, $r->headers));
        return true;
    }

    /** Whether the picture kept of $url may show before its server answers: in this run it did already, or need not. */
    private static function shows(string $url, AsyncImageKept $kept): bool
    {
        return isset(self::$asked[$url]) || $kept->shows();
    }

    /**
     * The picture kept on disk of $url, decoded here and now for a window's
     * first frame. Nothing is in view yet that could stutter, and no other
     * picture shows in its place first. Null when there is none, or the
     * frame waited long enough: fetch() shows it then.
     */
    private function atOnce(Runtime $rt, string $url, string $key): ?Image
    {
        self::$waited ??= new \WeakMap();
        $waited = self::$waited[$rt] ?? 0;
        if ($waited >= self::FIRST_FRAME_NS) {
            return null;
        }
        $start = hrtime(true);
        try {
            $kept = self::disk(static fn(): ?AsyncImageKept => AsyncImageStore::default()->get($url));
            if ($kept === null || !self::shows($url, $kept)) {
                return null;
            }
            self::hold($key, Image::fromBytes($kept->bytes, $this->maxSize), self::$generation);
            return self::$cache[$key];
        } catch (\RuntimeException) {
            return null;
        } finally {
            self::$waited[$rt] = $waited + hrtime(true) - $start;
        }
    }

    private static function hold(string $key, Image $image, int $generation): void
    {
        if ($generation !== self::$generation) {
            return;
        }
        unset(self::$cache[$key]);
        if (count(self::$cache) >= self::MAX_CACHE) {
            array_shift(self::$cache);
        }
        self::$cache[$key] = $image;
    }

    /** Wakes the views waiting for $key. @param \WeakMap<AsyncImageRequest, true> $listeners */
    private static function tell(\WeakMap $listeners, string $key, ?\Throwable $error): void
    {
        $waiting = [];
        foreach ($listeners as $listener => $_) {
            $waiting[] = $listener;
        }
        foreach ($waiting as $listener) {
            if ($listener->key === $key && ($error === null || $listener->error === null)) {
                $listener->complete($error);
            }
        }
    }

    /** A disk that is full or not ours to write costs the next run a download, never this one its picture. */
    private static function disk(Closure $use): mixed
    {
        try {
            return $use();
        } catch (\RuntimeException $e) {
            Logger::warn('AsyncImage keeps nothing on disk: ' . $e->getMessage(), 'image');
            return null;
        }
    }
}

/** @internal Keep visible requests alive even when the list's rolling history fills. */
final class AsyncImageMount
{
    public ?AsyncImageRequest $request = null;
}

/** @internal A failed URL belongs to a mount or list, never to the shared success cache. */
final class AsyncImageRequest
{
    private const RETRY_DELAYS = [1, 4];
    // Missing assets may be published late. Do not poll them at the
    // transport-error rate while a list repeatedly exposes the same URL.
    private const MISSING_DELAYS = [10, 10, 10];
    public string $key = '';
    public ?\WeakReference $runtime = null;
    public ?\Throwable $error = null;
    private ?int $timer = null;
    private int $failures = 0;

    public function reset(): void
    {
        if ($this->timer !== null) {
            App::cancelTimer($this->timer);
            $this->timer = null;
        }
        $this->error = null;
        $this->failures = 0;
    }

    public function complete(?\Throwable $error): void
    {
        $this->error = $error;
        $delays = in_array($error?->getCode(), [404, 410], true) ? self::MISSING_DELAYS : self::RETRY_DELAYS;
        if ($error === null) {
            $this->reset();
        } elseif (($delay = $delays[$this->failures++] ?? null) !== null) {
            $weak = \WeakReference::create($this);
            $this->timer = App::after($delay, static function () use ($weak, $error): void {
                $request = $weak->get();
                if ($request !== null && $request->error === $error) {
                    $request->timer = $request->error = null;
                    $request->wake();
                }
            });
        }
        $this->wake();
    }

    public function wake(): void
    {
        Observer::trigger($this, 'phase');
        $this->runtime?->get()?->invalidate();
    }
}
