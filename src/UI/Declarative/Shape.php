<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\UI\Context;
use MyPHP\UI\Node;

/**
 * A shape, as SwiftUI's: a view that fills the room it is given with its
 * foreground color, or ->fill(), ->stroke(); and what clipShape() clips to.
 */
final class Shape extends View
{
    public const RECTANGLE = 0, ROUNDED = 1, CIRCLE = 2, CAPSULE = 3, ELLIPSE = 4;

    private ColorValue|LinearGradientView|\MyPHP\UI\LinearGradient|null $fill = null;
    private ?array $stroke = null;

    public function __construct(
        public readonly int $kind,
        public readonly float $cornerRadius = 0,
    ) {}

    public function fill(\Color|ColorValue|LinearGradientView|\MyPHP\UI\LinearGradient $color): static
    {
        $this->fill =
            $color instanceof LinearGradientView || $color instanceof \MyPHP\UI\LinearGradient
                ? $color
                : ColorValue::of($color);
        return $this;
    }

    /** Outlines it $lineWidth wide, or as $style says: dashed, with dashes. */
    public function stroke(
        \Color|ColorValue|LinearGradientView|\MyPHP\UI\LinearGradient|\MyPHP\UI\ConicGradient $color,
        float $lineWidth = 1,
        ?StrokeStyle $style = null,
    ): static {
        $g =
            $color instanceof LinearGradientView
            || $color instanceof \MyPHP\UI\LinearGradient
            || $color instanceof \MyPHP\UI\ConicGradient
                ? $color
                : ColorValue::of($color);
        $this->stroke = [$g, $style?->lineWidth ?? $lineWidth, $style?->dash ?? []];
        return $this;
    }

    protected function hitTestable(): bool
    {
        return $this->stroke === null || $this->fill !== null;
    } // filled; one only stroked lets taps through

    protected function build(Context $c, Env $env): ?Node
    {
        $color = $this->fill ?? ($this->stroke === null ? $env->color ?? new ColorValue(\Color::primary) : null);
        $n = $c->attach(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))->alignSelf(Node::STRETCH);
        if ($color instanceof LinearGradientView || $color instanceof \MyPHP\UI\LinearGradient) { // its colors animate, as a gradient view's
            $n->linearGradient(self::movingGradient(
                $c,
                $n,
                $color instanceof LinearGradientView ? $color->toGradient($env) : $color,
                $env->animation ?? Transaction::current($c),
            ));
        } elseif ($color !== null) {
            $n->background(...self::movingColor(
                $c,
                $n,
                'fill',
                $color->rgb($env),
                $color->alphaIn($env),
                $env->animation ?? Transaction::current($c),
            ));
        } // a solid fill's color too
        if ($this->stroke !== null && $this->stroke[0] instanceof \MyPHP\UI\ConicGradient) {
            $n->border($this->stroke[1])->borderConicGradient($this->stroke[0]);
        } elseif (
            $this->stroke !== null
            && ($this->stroke[0] instanceof LinearGradientView || $this->stroke[0] instanceof \MyPHP\UI\LinearGradient)
        ) {
            $g = $this->stroke[0] instanceof LinearGradientView ? $this->stroke[0]->toGradient($env) : $this->stroke[0];
            $n->border($this->stroke[1])->borderLinearGradient($g);
        } elseif ($this->stroke !== null && $this->stroke[0]->alphaIn($env) > 0) {
            $n->border($this->stroke[1], $this->stroke[0]->rgb($env), $this->stroke[0]->alphaIn($env));
            if ($this->stroke[2] !== []) {
                $n->borderStyle(\MyPHP\UI\BorderStyle::Dashed, $this->stroke[2]);
            }
        }
        $this->clip($n);
        return $n;
    }

    /** Rounds $n's corners as this shape is. @internal */
    public function clip(Node $n): void
    {
        match ($this->kind) {
            self::ROUNDED => $n->radius($this->cornerRadius),
            self::CIRCLE, self::CAPSULE, self::ELLIPSE => $n->radius(100_000),
            default => null,
        };
        $n->clip();
    }
}
