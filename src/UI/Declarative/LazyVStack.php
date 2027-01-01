<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\UI\{Animation, Context, ListState, Node};

/**
 * LazyVStack, as SwiftUI's: its views one under another, $spacing apart,
 * only those in view built — in a ScrollView, which it scrolls itself
 * (ScrollView()( LazyVStack()( Each($this->messages, id: 'id')( … ) ) )),
 * a chat's thousands of messages costing the dozen that show. With the
 * ScrollView's defaultScrollAnchor(.bottom) it starts at its end and
 * follows it as it grows: at once, or gliding with the animation in effect
 * (withAnimation, animation(_:value:)), as SwiftUI's.
 */
final class LazyVStack extends View
{
    /** @var list<mixed> */
    private array $content = [];

    public function __construct(
        public readonly \HorizontalAlignment $alignment = \HorizontalAlignment::center,
        public readonly float $spacing = 8,
    ) {}

    public function __invoke(View|Closure|array|null ...$content): static
    {
        $this->content = $content;
        return $this;
    }

    protected function build(Context $c, Env $env): ?Node
    {
        return $this->scrolled($c, $env, false);
    }

    /** It, scrolling, its end followed when $bottom (ScrollView's defaultScrollAnchor). @internal */
    public function scrolled(Context $c, Env $env, bool $bottom, ?float $target = null): Node
    {
        $rt = $c->runtime;
        $state = $rt === null
            ? new ListState()
            : $rt->local($c->upcomingId(), static fn() => new ListState(), ListState::class);
        $state->followEnd = $bottom;
        $state->followAnimation = $bottom ? $env->animation ?? Transaction::current($c) : null;
        $views = ListView::flat($this->content);
        $rowEnv = $env->along(Node::COLUMN);
        if ($env->refresh !== null) {
            $rowEnv = $rowEnv->with(['refresh' => null]);
        }
        $align = match ($this->alignment) {
            \HorizontalAlignment::leading => Node::START,
            \HorizontalAlignment::trailing => Node::END,
            default => Node::CENTER,
        };
        $inset = $c->takeBottomInset();
        if ($inset > 0) {
            $c->insetScroll = $state;
        }
        $scope = \MyPHP\UI\Reactive\Observer::current();
        $keep = $scope?->buildingBody === true ? $scope->version : null;
        if ($keep !== null) {
            $scope->lazyRows = true;
        }
        $count = count($views);
        $n = $c->list($state, $count + (int) ($inset > 0), function (int $i) use ($c, $rowEnv, $views, $align, $count, $inset, $keep): void {
            if ($i === $count) {
                $c->box(0, $inset, 0)->color = null;
                return;
            }
            $v = $views[$i];
            // Identity matters: fresh values can contain different actions
            // even at the same position. Keyed and custom rows render normally.
            if ($keep !== null && $v->identity === null
                && ($v instanceof Stack || $v instanceof ZStack || $v instanceof Button || $v instanceof Text)) {
                $row = $c->reactiveMemo(
                    '__lazy_' . $c->upcomingId(), $rowEnv,
                    static function () use ($v, $c, $rowEnv): void {
                        \MyPHP\UI\Reactive\Observer::current()->tapOnly = $c->runtime->touch;
                        $v->render($c, $rowEnv);
                    }, static fn() => null, [$keep, $v], $v,
                );
            } else {
                $row = $v->render($c, $rowEnv);
            }
            if ($row !== null && $row->self !== Node::STRETCH) {
                $row->alignSelf($align);
            } // one that takes the width (frame(maxWidth: .infinity)) keeps it: the alignment is of those narrower
        }, scrollToY: $target)->gap($this->spacing);
        if ($bottom) {
            $n->justify(Node::END);
        } // shorter than its room, it sits at its end, as SwiftUI's anchored at the bottom
        View::takeRoom($n, $env->axis, View::FLEX_X | View::FLEX_Y);
        return View::scrollTraits($c, $env, $n);
    }
}
