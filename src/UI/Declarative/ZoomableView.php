<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\UI\{Context, Node};

/**
 * MyPHP zoom container: pinch around the initial center, double-tap to
 * toggle zoom, or drag with one finger while enlarged.
 */
final class ZoomableView extends View
{
    /** @var list<mixed> */
    private array $content = [];

    public function __construct(
        public readonly float $minScale = 1.0,
        public readonly float $maxScale = 4.0,
    ) {
        if (!is_finite($minScale) || $minScale <= 0 || !is_finite($maxScale) || $maxScale < $minScale) {
            throw new \InvalidArgumentException('ZoomableView requires 0 < minScale <= maxScale with finite limits.');
        }
    }

    public function __invoke(View|Closure|array|null ...$content): static
    {
        $this->content = $content;
        return $this;
    }

    protected function build(Context $c, Env $env): ?Node
    {
        $id = $c->upcomingId();
        $make = fn() => new class ($this->minScale) {
            public float $x = 0.0, $y = 0.0, $baseX = 0.0, $baseY = 0.0;
            public function __construct(public float $scale) {}
        };
        $rt = $c->runtime;
        $kept = $rt?->local($id, $make, null, 'scale') ?? $make();
        $samples = $env->disabled ? [] : ($rt?->pinchSamples($id) ?? []);
        foreach ($samples as [$phase, $factor, , , $x, $y]) {
            if (($phase & 16) || $factor === 1.0) {
                continue;
            }
            $scale = max($this->minScale, min($this->maxScale, $kept->scale * $factor));
            $ratio = $scale / $kept->scale;
            [, , $w, $h] = $rt->rectOf($id);
            // Keep the point under the fingers in place as the content scales about its center.
            $kept->x = $scale <= $this->minScale ? 0.0 : $kept->x * $ratio + ($x - $w / 2) * (1 - $ratio);
            $kept->y = $scale <= $this->minScale ? 0.0 : $kept->y * $ratio + ($y - $h / 2) * (1 - $ratio);
            $kept->scale = $scale;
            $kept->baseX = $kept->x;
            $kept->baseY = $kept->y;
        }

        $inner = VStack()(...$this->content)
            ->scaleEffect($kept->scale)
            ->offset($kept->x, $kept->y);
        if (!$env->disabled) {
            $inner->onTapGesture(function () use ($kept): void {
                if ($kept->scale > $this->minScale) {
                    $kept->scale = $this->minScale;
                    $kept->x = $kept->y = $kept->baseX = $kept->baseY = 0.0;
                } else {
                    $kept->scale = min($this->maxScale, 2 * $this->minScale);
                }
            }, count: 2);
            // At minimum scale a swipe belongs to the enclosing pager or scroll view.
            if ($kept->scale > $this->minScale) {
                $inner->gesture(new DragGesture(minimumDistance: 4)
                    ->onChanged(static function (DragGestureValue $v) use ($kept): void {
                        $kept->x = $kept->baseX + $v->translation->width;
                        $kept->y = $kept->baseY + $v->translation->height;
                    })
                    ->onEnded(static function () use ($kept): void {
                        $kept->baseX = $kept->x;
                        $kept->baseY = $kept->y;
                    }));
            }
        }

        $n = $c->open(new Node(Node::CONTAINER, Node::COLUMN))->alignItems(Node::CENTER)->justify(Node::CENTER)->clip();
        $inner->render($c, $env->along(Node::COLUMN));
        $c->end();
        View::takeRoom($n, $env->axis, View::FLEX_X | View::FLEX_Y);
        return $n;
    }
}
