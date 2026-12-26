<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\UI\{Context, Node, ScrollState};

/**
 * ScrollView, as SwiftUI's: its content, one view under the other, 8 apart,
 * scrolled when it outgrows the room, which it takes all of; across with
 * Axis::horizontal. The large title of a NavigationStack's page that asks
 * for one (navigationBarTitleDisplayMode), and pull to refresh
 * (refreshable), are a ScrollView's.
 */
final class ScrollView extends View
{
    /** @var list<mixed> */
    private array $content = [];

    public function __construct(
        public readonly \Axis $axis = \Axis::vertical,
    ) {}

    public function __invoke(View|Closure|array|null ...$content): static
    {
        $this->content = $content;
        return $this;
    }

    private bool $bottom = false;

    /** Where it starts, and stays as its content grows: UnitPoint::bottom, a chat's, as SwiftUI's defaultScrollAnchor. */
    public function defaultScrollAnchor(\UnitPoint $anchor): static
    {
        $this->bottom = $anchor === \UnitPoint::bottom;
        return $this;
    }

    protected function build(Context $c, Env $env): ?Node
    {
        $only = count($this->content) === 1 ? $this->content[0] : null;
        if ($only instanceof LazyVStack) { // what is lazy scrolls itself, only what shows built
            // Choose the new row window before building it, not in View's post-build event pass.
            $target = null;
            foreach ($this->events as [$kind, $position]) {
                if ($kind === 'scrollPos') {
                    $target = $position->takeY() ?? $target;
                }
            }
            return $only->scrolled($c, $env, $this->bottom, $target);
        }
        if ($this->axis === \Axis::horizontal) { // as SwiftUI's: across the room it is given, as high as what it shows
            $state = $c->runtime?->local(
                $c->upcomingId(),
                static fn() => new ScrollState(),
                ScrollState::class,
            ) ?? new ScrollState(); // of its type: another view built here before (an if's other branch) kept other state
            $n = $c
                ->open(new Node(Node::CONTAINER, Node::ROW, 0, 8))
                ->alignItems(Node::CENTER)
                ->scroll($state, horizontal: true, vertical: false);
            View::renderAll($c, $env->along(Node::ROW), $this->content);
            $c->end();
            // What it shows taking all the height it is offered (columns with frame(maxHeight: .infinity)), it is as high as its room, and they with it.
            View::takeRoom($n, $env->axis, View::FLEX_X | (View::flexOfKids($n) & View::FLEX_Y));
            return View::scrollTraits($c, $env, $n);
        }
        $n = self::scroller(
            $c,
            $env,
            function (Env $env) use ($c): void {
                View::renderAll($c, $env->along(Node::COLUMN), $this->content);
            },
            false,
            8,
        );
        if ($this->bottom) {
            $n->justify(Node::END);
            $s = $n->scroll;
            if ($s->y >= $s->maxY && !$s->moving()) {
                $n->scrollTargetY = INF;
            }
        }
        return $n;
    }

    /**
     * A scroll filling the room it is given, its content what $fn builds:
     * under the large title of a page that asks for one, pulled to refresh
     * when the environment has a refreshable. $env's color its background. @internal
     * @param \Closure(Env): void $fn
     */
    public static function scroller(
        Context $c,
        Env $env,
        \Closure $fn,
        bool $both = false,
        float $gap = 0,
        ?int $background = null,
    ): Node {
        $large = $env->stack?->largeTitle($c, $env);
        $inset = $c->takeBottomInset(); // a bar floating over the page's bottom: room after the content, which scrolls under it

        $n = $c->open(new Node(Node::CONTAINER, Node::COLUMN, 0, $gap, 0, 0, 1, null, $background));
        $scroll = $large
            ?? $c->runtime?->local($n->id, static fn() => new ScrollState(), ScrollState::class)
            ?? new ScrollState();
        $n->scroll($scroll, $both, true);
        if ($large !== null) {
            $c->largeTitle(Localized::string($env->title ?? '', $env));
        }
        $fn($env->with(['refresh' => null])); // what is inside does not refresh again
        if ($inset > 0) {
            $c->attach(new Node(Node::BOX, 0, 0, 0, 0, $inset))->shrink(0);
        }
        $c->end();
        View::scrollTraits($c, $env, $n);
        $n->alignSelf(Node::STRETCH);
        $n->grow = max($n->grow, 1);
        if ($background !== null) {
            $n->background($background);
        }
        if ($background !== null && $env->backdrop !== null) {
            $env->backdrop->color ??= $background;
        } // the page's: the bars around it over it
        if ($inset > 0 && $n->scroll !== null) {
            $c->insetScroll = $n->scroll;
        } // the tab bar follows it
        return $n;
    }
}
