<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\UI\{Painter, Path};

/**
 * What a Canvas draws in, as SwiftUI's GraphicsContext, its origin the
 * canvas's top left: paths filled and stroked with a color, at the
 * context's opacity; withPainter() hands myphp's Painter over for what it
 * has more of (images, text, gradients, shaders), in the canvas's box, as
 * SwiftUI's withCGContext hands over Core Graphics.
 */
final class GraphicsContext
{
    /** How opaque what it draws is, as SwiftUI's opacity. */
    public float $opacity = 1.0;

    public readonly float $width, $height;

    /** @internal Canvas makes it, of its box $r in the window @param array{0: float, 1: float, 2: float, 3: float} $r */
    public function __construct(
        private readonly Painter $painter,
        private readonly Env $env,
        private readonly array $r,
    ) {
        [$this->width, $this->height] = [$r[2], $r[3]];
    }

    /** Runs $draw with the painter's origin at the canvas's top left. */
    private function local(\Closure $draw): void
    {
        $this->painter->transform(\MyPHP\UI\Transform::translation($this->r[0], $this->r[1]), 0, 0, $draw);
    }

    public function fill(
        Path $path,
        \Color|ColorValue|LinearGradientView|RadialGradientView|AngularGradientView $with,
    ): void {
        $this->paintPath($path, $with, 0.0);
    }

    /** A StrokeStyle affects only this stroke, not another use of the same path. */
    public function stroke(
        Path $path,
        \Color|ColorValue|LinearGradientView|RadialGradientView|AngularGradientView $with,
        float $lineWidth = 1,
        ?StrokeStyle $style = null,
    ): void {
        $lineWidth = $style?->lineWidth ?? $lineWidth;
        if ($lineWidth <= 0) {
            return;
        }
        if ($style !== null) {
            $path = clone $path;
            $path->cap(match ($style->lineCap) {
                \CGLineCap::butt => Path::CAP_BUTT,
                \CGLineCap::round => Path::CAP_ROUND,
                \CGLineCap::square => Path::CAP_SQUARE,
            })->join(match ($style->lineJoin) {
                \CGLineJoin::miter => Path::JOIN_MITER,
                \CGLineJoin::round => Path::JOIN_ROUND,
                \CGLineJoin::bevel => Path::JOIN_BEVEL,
            })->miterLimit($style->miterLimit)->dash($style->dashPhase, ...$style->dash);
        }
        $this->paintPath($path, $with, $lineWidth);
    }

    private function paintPath(
        Path $path,
        \Color|ColorValue|LinearGradientView|RadialGradientView|AngularGradientView $with,
        float $width,
    ): void {
        $this->local(function () use ($path, $with, $width): void {
            if ($with instanceof \Color || $with instanceof ColorValue) {
                $c = ColorValue::of($with);
                $alpha = $c->alphaIn($this->env) * $this->opacity;
                if ($width > 0) {
                    $this->painter->strokePath($path, $width, $c->rgb($this->env), $alpha);
                } else {
                    $this->painter->fillPath($path, $c->rgb($this->env), $alpha);
                }
            } else {
                $this->painter->pathPaint($path, $width, $with->toGradient($this->env), $this->opacity);
            }
        });
    }

    /** Draws what $draw(Painter $p, array $box) paints, $box the canvas's in the window, as the engine's draw functions get theirs. */
    public function withPainter(Closure $draw): void
    {
        $draw($this->painter, $this->r);
    }
}
