<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\UI\{Context, Node, Route, RouteEntry, Router, ScrollState, ViewFile};

/**
 * NavigationStack, as SwiftUI's: its root view, and over it the pages its
 * $path (a NavigationPath, a Router) holds, each the destination of the
 * first navigationDestination pattern its path matches — a closure or a
 * view file (pages/note.php), given the path's parts by name and type
 * (fn(int $id) => …), as navigationDestination(for:) gives a value — under
 * a navigation bar: the page's navigationTitle, the way back, its toolbar.
 * NavigationLink and $path->append() go to a page; the bar's back button,
 * Back and the edge swipe come back unless onBack takes over. A page keeps its state while
 * it is in the history.
 */
final class NavigationStack extends View
{
    /** @var list<mixed> */
    private array $content = [];
    /** @var array<string, string|Closure> */
    private array $destinations = [];
    private Router $router;

    public function __construct(
        public readonly ?Router $path = null,
    ) {}

    private bool $continuousBackground = false;

    /** One background behind the entire stack, including the toolbar and status area. */
    public function toolbarBackground(View $background): static
    {
        $this->continuousBackground = true;
        return $this->background($background);
    }

    /** The root view. */
    public function __invoke(View|Closure|array|null ...$content): static
    {
        $this->content = $content;
        return $this;
    }

    /**
     * The page of the paths $for matches ('/notes/{id}'): $destination a
     * view file, or a closure, given the parts the pattern names by name and
     * type, and the Route by its type: fn(int $id) => NoteView(…).
     */
    public function navigationDestination(string $for, string|Closure $destination): static
    {
        $this->destinations[$for] = $destination;
        return $this;
    }

    protected function build(Context $c, Env $env): ?Node
    {
        $rt = $c->runtime;
        $this->router =
            $this->path
            ?? (
                $rt === null
                    ? new Router('/')
                    : $rt->local($c->upcomingId(), static fn() => new Router('/'), Router::class)
            );
        $n = $c->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))->alignSelf(Node::STRETCH);
        $tabs = $env->backdrop;
        $inherited = $tabs->tabBarHidden ?? false;
        $c->key('navigation-content');
        $this->router->view($c, function (Route $r) use ($c, $env, $tabs, $inherited, $n): void {
            $entry = $r->entry;
            $backdrop = new Backdrop(tabBarHidden: $inherited);
            $e = $env->with([
                'route' => $r,
                'stack' => $this,
                'title' => null,
                'titleMode' => null,
                'toolbar' => null,
                'backdrop' => $backdrop,
            ]);
            foreach ($this->wraps as [$kind, $value]) {
                if ($kind === 'backHidden' || $kind === 'onBack') {
                    $r->$kind = $value;
                }
            }
            $safe = $c->safeArea;
            $c->safeArea[0] = 0.0;
            $inset = $tabs->tabInset ?? 0.0;
            $savedInset = $c->bottomInset;
            $savedScroll = $c->insetScroll;
            $outer = $c->pageBackdrop;
            if ($inset > 0) {
                $c->bottomInset = $inset;
                $c->insetScroll = null;
                $c->pageBackdrop = $backdrop;
            }
            // Resolve the page's preferences once, then put its bar first in layout order.
            $entry->barSeen = [];
            $panel = $c->column(0, 0, 1)->alignSelf(Node::STRETCH);
            $body = $c->key('body')->column(0, 0, 1)->alignSelf(Node::STRETCH);
            View::renderAll($c, $e->along(Node::COLUMN), [$this->page($c, $r)]);
            $c->end();
            $active = !$c->isInert() && $entry === $this->router->entry();
            if ($active) {
                $this->applyBack($r);
            }
            foreach (['toolbar', 'largeTitle'] as $k) {
                if (!isset($entry->barSeen[$k])) {
                    $entry->$k = null;
                }
            }
            $entry->navBarHidden = $backdrop->navBarHidden;
            $bar = !$entry->navBarHidden && ($entry->title !== '' || $r->hasBack && !$entry->backHidden
                || $entry->toolbar !== null || $entry->largeTitle !== null);
            $c->safeArea = $safe;
            $bottom = $safe[2];
            if ($inset > 0) {
                $tabs->pageInsets = true;
                if ($backdrop->tabBarHidden) {
                    $tabs->tabSlide += $r->coverage;
                    $bottom = $tabs->safeBottom;
                } elseif ($c->bottomInset > 0) {
                    $bottom = $inset;
                } else {
                    $color = $backdrop->color;
                    $body->drawOver(static function (\MyPHP\UI\Painter $p, array $rect) use ($inset, $color): void {
                        $p->displayList()->gradient($rect[0], $rect[1] + $rect[3] - $inset - 16, $rect[2],
                            $inset + 16, $color ?? $p->theme()->background, 0.0, 0.9);
                    });
                }
                $c->bottomInset = $savedInset;
                $c->pageBackdrop = $outer;
                if (!$active) {
                    $c->insetScroll = $savedScroll;
                }
            }
            $body->padding($bar || $entry->navBarHidden ? 0 : $safe[0], $safe[1], max($bottom, $c->keyboard), $safe[3]);
            if ($bar) {
                $this->bar($c, $env, $r);
                $panel->kids = [$panel->kids[1], $body];
                $c->safeArea = $safe;
                if (!$this->continuousBackground && ($c->runtime?->touch ?? false)) {
                    $panel->drawOver(self::scrollEdge(...));
                }
            }
            $c->end();
            if ($active && $tabs !== null) {
                $tabs->tabBarHidden = $backdrop->tabBarHidden;
            }
            if (!$this->continuousBackground && $backdrop->color !== null && ($c->runtime?->touch ?? false)) {
                $panel->background($backdrop->color);
                if ($active) {
                    $n->background($backdrop->color);
                }
                if ($active && $tabs !== null) {
                    $tabs->color ??= $backdrop->color;
                }
            }
        });
        $c->end();
        return $n;
    }

    private function bar(Context $c, Env $env, Route $route): void
    {
        $toolbar = $route->entry->toolbar;
        $leadingItems = array_values(array_filter($toolbar ?? [], fn($i) => $i instanceof Group && $i->isLeading()));
        $trailingItems = array_values(array_filter(
            $toolbar ?? [],
            fn($i) => !($i instanceof Group && $i->isLeading()),
        ));
        $renderItems = fn(array $items): Closure => function () use ($c, $env, $items): void {
            View::renderAll(
                $c,
                $env->along(Node::ROW)->with([
                    'buttonStyle' => \ButtonStyle::borderless,
                    'labelStyle' => Label::inToolbar($env),
                ]),
                $items,
            );
        };
        $c->key('bar')->navigationBar(
            $route->entry->title,
            $this->router,
            $trailingItems === [] ? null : $renderItems($trailingItems),
            $route->entry->largeTitle,
            $leadingItems === [] ? null : $renderItems($leadingItems),
            $env->androidBarGlass,
            $route,
        );
    }

    /**
     * iOS 26's scroll edge under a phone's bar: what the page scrolled up fades into the page's color over the 20
     * points below the bar, rather than being cut at its edge; at rest, the page's top shows whole.
     */
    private static function scrollEdge(\MyPHP\UI\Painter $p, array $r, Node $n): void
    {
        $bar = $n->kids[0] ?? null;
        if ($bar === null) {
            return;
        }
        $queue = array_slice($n->kids, 1);
        $scrolled = 0.0;
        while ($queue !== []) { // the page's first scroll down
            $k = array_shift($queue);
            if ($k->scroll !== null && $k->scrollY) {
                $scrolled = $k->scroll->extent()[0];
                break;
            }
            array_push($queue, ...$k->kids);
        }
        if ($scrolled <= 0) {
            return;
        }
        $p->displayList()->gradient(
            $r[0],
            $bar->y + $bar->h,
            $r[2],
            20,
            $n->color ?? $p->theme()->background,
            min(1.0, $scrolled / 20),
            0.0,
        );
    }

    private function applyBack(Route $route): void
    {
        $entry = $route->entry;
        $entry->backHidden = $route->backHidden;
        $action = $route->onBack;
        $entry->handlesBack = $action !== null;
        if (!$entry->backRequested) {
            return;
        }
        $entry->backRequested = false;
        if ($action === null) {
            $this->router->back();
        } elseif (!$entry->backRunning) {
            $entry->backRunning = true;
            \MyPHP\App::go(static function () use ($entry, $action): void {
                try {
                    $action();
                } finally {
                    $entry->backRunning = false;
                }
            });
        }
    }

    /** The view of the page $r shows: the root's at "/", else the destination of the first pattern it matches. */
    private function page(Context $c, Route $r): View|array|null
    {
        if ($r->match('/')) {
            return Group()(...$this->content);
        }
        foreach ($this->destinations as $pattern => $page) {
            if ($r->match($pattern)) {
                $fn = is_string($page) ? ViewFile::of($page, $c->state)->view() : $page;
                return $fn(...self::args($fn, $r, $pattern));
            }
        }
        return Text('No page for ' . $r->path())->foregroundStyle(\Color::secondary);
    }

    /** The arguments of page $fn: the parts of the path $pattern named, by name and type, and the Route by its type. @return list<mixed> */
    public static function args(Closure $fn, Route $r, string $pattern): array
    {
        $named = $r->params();
        $args = [];
        foreach (new \ReflectionFunction($fn)->getParameters() as $p) {
            $type = $p->getType() instanceof \ReflectionNamedType ? $p->getType()->getName() : 'string';
            if ($type === Route::class) {
                $args[] = $r;
                continue;
            }
            $name = $p->getName();
            if (!array_key_exists($name, $named)) {
                if ($p->isDefaultValueAvailable()) {
                    $args[] = $p->getDefaultValue();
                    continue;
                }
                throw new \LogicException("the page of $pattern takes \$$name, which the pattern does not name");
            }
            $v = $named[$name];
            $args[] = match ($type) {
                'int' => (int) $v,
                'float' => (float) $v,
                'bool' => $v !== '' && $v !== '0' && $v !== 'false',
                default => $v,
            };
        }
        return $args;
    }

    /** What the page $env is on puts in the bar: its toolbar (View::toolbar). @internal */
    public function setToolbar(Env $env, array $items): void
    {
        if ($env->route === null) {
            return;
        }
        $entry = $env->route->entry;
        $entry->barSeen['toolbar'] = true;
        $entry->toolbar = $items;
    }

    /** What scrolls the large title of the page $env is on: its ScrollView's ScrollState, kept by the page, or $scroll, a list's; null unless the page asks for one. @internal */
    public function largeTitle(Context $c, Env $env, ?\MyPHP\UI\Scrollable $scroll = null): ?\MyPHP\UI\Scrollable
    {
        // automatic: large on a phone, as SwiftUI's stack on iOS; inline on the desktop, where macOS has none
        $mode = $env->titleMode ?? \TitleDisplayMode::automatic;
        $large =
            $mode === \TitleDisplayMode::large
            || $mode === \TitleDisplayMode::automatic && ($c->runtime?->touch ?? false) && ($env->title ?? '') !== '';
        if ($env->route === null || !$large) {
            return null;
        }
        $entry = $env->route->entry;
        if (isset($entry->barSeen['largeTitle'])) {
            return null;
        } // the page's first scroll has it, not one inside it
        $entry->barSeen['largeTitle'] = true;
        $scroll ??= $entry->largeScroll ??= new ScrollState(); // a ScrollView's, kept by the page; or a list's own
        return $entry->largeTitle = $scroll;
    }
}
