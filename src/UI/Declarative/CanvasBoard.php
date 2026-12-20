<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use CGSize;
use Color;
use GraphicsContext;
use MyPHP\UI\Context;
use MyPHP\UI\Node;
use MyPHP\UI\Path;

/**
 * GPU-drawn vector canvas board (dot grid, freehand strokes, arrows, and rounded boxes).
 */
final class CanvasBoard extends View
{
    /** @param list<array{points:list<array{0:float,1:float}>,color:int,width:float}> $strokes
     * @param list<array{kind:string,color:int,x1:float,y1:float,x2:float,y2:float}> $shapes
     * @param list<array{0:float,1:float}> $liveStroke
     * @param ?array{kind:string,color:int,x1:float,y1:float,x2:float,y2:float} $liveShape */
    public function __construct(
        public readonly array $strokes = [],
        public readonly array $shapes = [],
        public readonly array $liveStroke = [],
        public readonly ?array $liveShape = null,
        public readonly int $liveColor = 0x2563eb,
        public readonly float $liveWidth = 3.0,
        private bool $grid = true,
    ) {}

    public function showGrid(bool $visible = true): static
    {
        $this->grid = $visible;
        return $this;
    }

    protected function build(Context $c, Env $env): ?Node
    {
        $strokes = $this->strokes;
        $shapes = $this->shapes;
        $liveStroke = $this->liveStroke;
        $liveShape = $this->liveShape;
        $liveColor = $this->liveColor;
        $liveWidth = $this->liveWidth;
        $showGrid = $this->grid;
        $view = \Canvas(static function (GraphicsContext $g, CGSize $sz) use (
            $strokes,
            $shapes,
            $liveStroke,
            $liveShape,
            $liveColor,
            $liveWidth,
            $showGrid,
        ): void {
            if ($showGrid) {
                $grid = new Path();
                for ($y = 20.0; $y < $sz->height; $y += 24.0) {
                    for ($x = 20.0; $x < $sz->width; $x += 24.0) {
                        $grid->circle($x, $y, 0.9);
                    }
                }
                $g->fill($grid, with: Color::primary->opacity(0.08));
            }
            $drawShape = static function (array $sh) use ($g): void {
                $col = Color::rgb((int) $sh['color']);
                [$x1, $y1, $x2, $y2] = [$sh['x1'], $sh['y1'], $sh['x2'], $sh['y2']];
                if (($sh['kind'] ?? '') === 'arrow') {
                    $p = new Path();
                    $p->moveTo($x1, $y1);
                    $p->lineTo($x2, $y2);
                    $ang = atan2($y2 - $y1, $x2 - $x1);
                    $head = 12.0;
                    $p->moveTo($x2, $y2);
                    $p->lineTo($x2 - ($head * cos($ang - 0.45)), $y2 - ($head * sin($ang - 0.45)));
                    $p->moveTo($x2, $y2);
                    $p->lineTo($x2 - ($head * cos($ang + 0.45)), $y2 - ($head * sin($ang + 0.45)));
                    $g->stroke($p, with: $col, lineWidth: 2.5);
                } else {
                    $rx = min($x1, $x2);
                    $ry = min($y1, $y2);
                    $rw = max(4.0, abs($x2 - $x1));
                    $rh = max(4.0, abs($y2 - $y1));
                    $box = Path::rect($rx, $ry, $rw, $rh, 10.0);
                    $g->fill($box, with: $col->opacity(0.08));
                    $g->stroke($box, with: $col, lineWidth: 2.0);
                }
            };
            foreach ($shapes as $sh) {
                $drawShape($sh);
            }
            if ($liveShape !== null) {
                $drawShape($liveShape);
            }

            $drawStroke = static function (array $pts, int $rgb, float $w) use ($g): void {
                if (count($pts) < 2) {
                    return;
                }
                $p = new Path();
                $p->moveTo($pts[0][0], $pts[0][1]);
                for ($i = 1, $n = count($pts); $i < $n; ++$i) {
                    $p->lineTo($pts[$i][0], $pts[$i][1]);
                }
                $g->stroke($p, with: Color::rgb($rgb), lineWidth: $w);
            };
            foreach ($strokes as $st) {
                $drawStroke($st['points'], $st['color'], $st['width']);
            }
            if (count($liveStroke) >= 2) {
                $drawStroke($liveStroke, $liveColor, $liveWidth);
            }
        })->frame(maxWidth: INF, maxHeight: INF);
        return $view->render($c, $env);
    }
}
