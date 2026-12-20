<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\UI\Context;
use MyPHP\UI\Node;
use MyPHP\UI\Painter;

/**
 * GeometryReader, as SwiftUI's: takes the room it is given and builds the
 * view $content(GeometryProxy) makes of it — its size as the frame lays it
 * out (a pass that built it for another size builds it again before the
 * frame shows), and, as myphp tells, the
 * room the window's controls take in a window with a hidden title bar.
 */
final class GeometryReader extends View
{
    /** @param Closure(GeometryProxy): (View|array|null) $content */
    public function __construct(
        public readonly Closure $content,
    ) {}

    protected function build(Context $c, Env $env): ?Node
    {
        $id = $c->upcomingId();
        $rt = $c->runtime;
        $rect = $rt?->rectOf($id);
        $size = $rt?->geometrySizes[$id] ?? ($rect === null ? $c->size() : [$rect[2], $rect[3]]); // laid out in this frame's pass before, else the last frame's
        $n = $c->open(new Node(Node::CONTAINER, Node::COLUMN));
        if ($rt !== null) {
            $rt->geometryReaders[] = [$n, $id, $size];
        } // checked once the pass is laid out: another size, built again
        View::renderAll($c, $env->along(Node::COLUMN), ($this->content)(new GeometryProxy($size, $c->titleBar())));
        $c->end();
        // Built with the size of the frame before: laid out to another (the window resized), it builds again with it.
        $n->draw(static function (Painter $p, array $r) use ($size): void {
            if (abs($r[2] - $size[0]) > 0.5 || abs($r[3] - $size[1]) > 0.5) {
                $p->invalidate();
            }
        });
        View::takeRoom($n, $env->axis, View::FLEX_X | View::FLEX_Y);
        return $n;
    }
}
