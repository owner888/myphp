<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\UI\{Animation, Context, DragTrack, Motion, MotionChannel, Node, Runtime};

/** @internal Position in pages. The spring's target is the bound selection, even during a drag. */
final class PageTurn
{
    private ?MotionChannel $position = null;
    private ?DragTrack $drag = null;
    private float $from = 0.0;
    private int $last = -1;

    public function update(Runtime $rt, Node $view, float $width, int &$index, int $last): float
    {
        $ch = $this->position;
        if ($ch === null || $ch->target != $index || $last !== $this->last) {
            // A programmatic selection (or removal of a page) supersedes any pending turn.
            $this->last = $last;
            $ch = $this->position = new MotionChannel($index, $rt->now);
            $this->drag = null;
        }
        $ch->advance($rt->now);
        $press = $rt->pressOf($view->id);
        $track = $press['track'] ?? null;
        $velocity = 0.0;
        if ($width > 0 && $track?->far && ($press['down'] || $press['released'])) {
            [$dx, $dy] = $rt->alongAxes($view->id, [$track->wx, $track->wy]);
            if ($track === $this->drag || abs($dx) > abs($dy)) {
                if ($track !== $this->drag) {
                    $this->drag = $track;
                    $this->from = $ch->value;
                }
                $span = $view->rtl ? $width : -$width;
                $p = max($index - 1, min($index + 1, $this->from + $dx / $span));
                $ch->value = Motion::rubberband($p, 0, $last, 1);
                $ch->moving = false;
                $ch->at = $rt->now;
                if ($press['down']) {
                    return $ch->value;
                }
                // A reversal can cancel the turn, not jump to an unseen page on the other side.
                $velocity = Context::fling($rt->alongAxes($view->id, $press['v']))[0] / $span;
                $step = $ch->value <=> $index;
                if (($step * Motion::project($ch->value - $index, $velocity)) >= 0.5) {
                    $index = max(0, min($last, $index + $step));
                }
            }
        }
        if ($this->drag !== null) {
            // Cancellation has no release sample: return to the original page.
            $this->drag = null;
            if ($ch->target != $index) {
                $rt->changed();
            }
            $ch->retarget($index, Animation::smooth());
            // A critically damped spring crosses its goal if launched faster
            // than the remaining distance times its natural frequency.
            $limit = ($index - $ch->value) * sqrt($ch->k / $ch->m);
            $ch->velocity = max(min(0, $limit), min(max(0, $limit), $velocity));
        }
        if ($ch->moving) {
            if ($rt->reduceMotion || $rt->instant() || $ch->value == $index) {
                $ch->value = $index;
                $ch->moving = false;
            } else {
                $rt->animate();
            }
        }
        return $ch->value;
    }
}
