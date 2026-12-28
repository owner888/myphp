<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\UI\{Context, Node};

/**
 * ScrollViewReader, as SwiftUI's: the view $content(ScrollViewProxy) makes,
 * whose proxy scrolls to a keyed view or a list row — a Top button
 * beside a list: $proxy->scrollTo(0).
 */
final class ScrollViewReader extends View
{
    /** @param Closure(ScrollViewProxy): (View|array|null) $content */
    public function __construct(
        public readonly Closure $content,
    ) {}

    protected function build(Context $c, Env $env): ?Node
    {
        $id = $c->upcomingId();
        $proxy = $c->runtime?->local($id, static fn() => new ScrollViewProxy()) ?? new ScrollViewProxy();
        $proxy->list = null;
        $n = $c->open(new Node(Node::CONTAINER, Node::COLUMN));
        $trace = $c->runtime?->viewTrace;
        $views = $trace !== null ? $trace->call('ScrollViewReader', $this->content, $proxy) : ($this->content)($proxy);
        View::renderAll($c, $env->along(Node::COLUMN)->with(['scrollProxy' => $proxy]), $views);
        $c->end();
        View::takeRoom($n, $env->axis, View::flexOfKids($n));
        if ($proxy->pending !== null) {
            [$target, $anchor] = $proxy->pending;
            $proxy->pending = null;
            if ($proxy->list !== null) { // a button before the list in this build
                ($proxy->list)($target, $anchor);
            } elseif ($anchor !== null) {
                throw new \LogicException('scrollTo() with an explicit anchor requires a ListView.');
            } else {
                self::target($n, $target)?->scrollIntoView();
            }
        }
        return $n;
    }

    /** Resolve against this build, including inserted views. Only walk on request;
     * a button beside the scroll view can itself have the requested id. */
    private static function target(Node $node, int|string $id, bool $inside = false): ?Node
    {
        $inside = $inside || $node->scroll instanceof \MyPHP\UI\ScrollState;
        foreach ($node->kids as $child) {
            if ($inside && $child->key === $id) {
                return $child;
            }
            if ($child->kids !== [] && ($match = self::target($child, $id, $inside)) !== null) {
                return $match;
            }
        }
        return null;
    }
}
