<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\{App, Http};
use MyPHP\UI\{Context, Image, Node};
use MyPHP\UI\Reactive\Observer;

/**
 * AsyncImage, as SwiftUI's: loads a picture from $url over HTTP(S) in a
 * fiber, caches it in memory across frames and views, and shows a spinner
 * (or $placeholder) while it loads, then the ImageView (or $content($img)).
 */
final class AsyncImage extends View
{
    private const MAX_CACHE = 64;

    /** @var array<string, Image> */
    private static array $cache = [];
    /** @var array<string, \WeakMap<AsyncImageRequest, true>> */
    private static array $loading = [];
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

    /** Clears the in-memory image cache. */
    public static function clearCache(): void
    {
        self::$cache = [];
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
        if ($image === null && $url !== '') {
            Observer::track($request, 'phase');
            if ($request->error === null) {
                $request->runtime = $rt === null ? null : \WeakReference::create($rt);
                $this->load($key, $url, $request);
            } elseif (isset(self::$loading[$key])) {
                // A different mount can supply a success, not reset this mount's retry budget.
                self::$loading[$key][$request] = true;
            }
        } elseif ($image !== null && $request->error !== null) {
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
            try {
                $r = Http::get($url);
                if (!$r->ok() || $r->body === '') {
                    throw new \RuntimeException("Image request failed (HTTP {$r->status})", $r->status);
                }
                $image = Image::fromBytes($r->body, $max);
                if ($generation === self::$generation) {
                    if (count(self::$cache) >= self::MAX_CACHE) {
                        array_shift(self::$cache);
                    }
                    self::$cache[$key] = $image;
                }
            } catch (\Throwable $e) {
                // A synchronous failure's trace can run through Fiber::start into the
                // view build. Keep the message and code, never its arguments or chain.
                $error = new \RuntimeException($e->getMessage(), (int) $e->getCode());
                (new \ReflectionProperty(\Exception::class, 'trace'))->setValue($error, []);
            }
            $listeners = self::$loading[$key];
            unset(self::$loading[$key]);
            foreach ($listeners as $listener => $_) {
                if ($listener->key === $key && ($error === null || $listener->error === null)) {
                    $listener->complete($error);
                }
            }
        });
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
