<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\UI\{Context, Node};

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
        $content = $this->content;
        $proxy = new GeometryProxy($size, $c->titleBar());
        $source = new \ReflectionFunction($content);
        // Observe properties normally; replace the memo when a new closure
        // captures a different row, scalar value or bound model.
        $captures = [];
        foreach ($source->getClosureUsedVariables() as $name => $value) {
            $captures[$name] = is_object($value) ? spl_object_id($value) : $value;
        }
        $owner = $source->getClosureThis();
        $c->reactiveMemo('geometry', $env, static function () use ($content, $proxy, $c, $env): void {
            $c->column(0, 0, 1)->alignSelf(Node::STRETCH);
            View::renderAll($c, $env->along(Node::COLUMN), $content($proxy));
            $c->end();
        }, $content, [$size, $source->getFileName(), $source->getStartLine(), $source->getEndLine(),
            $owner === null ? null : spl_object_id($owner), $captures]);
        $c->end();
        View::takeRoom($n, $env->axis, View::FLEX_X | View::FLEX_Y);
        return $n;
    }
}
