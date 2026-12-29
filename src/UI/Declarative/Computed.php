<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\UI\{Context, Node};
use MyPHP\UI\Reactive\Observer;

/**
 * A fine-grained reactive view scope: runs $body inside Observer::run(),
 * automatically tracking every PHP 8.4 Property Hook or State<T> read, and
 * retains the resulting Node subtree across frames until a tracked reactive
 * dependency changes.
 */
final class Computed extends View
{
    public function __construct(
        private readonly Closure $body,
        private readonly string|int|null $key = null,
    ) {
        if (($trace = \MyPHP\MemoryTrace::$active) !== null) {
            $trace->track($this);
            $trace->track($body);
        }
    }

    protected function build(Context $c, Env $env): ?Node
    {
        $rt = $c->runtime;
        if ($rt === null) {
            $res = ($this->body)();
            if ($res instanceof View) {
                return $res->render($c, $env);
            }
            View::renderAll($c, $env, $res);
            return null;
        }
        $memoKey = $this->key ?? $this->identity ?? '__computed_' . $c->upcomingId();
        return $c->reactiveMemo(
            $memoKey,
            $env,
            function () use ($c, $env): void {
                $trace = $c->runtime->viewTrace;
                $scope = Observer::current();
                $last = $scope->lazyBody;
                $returning = $scope->parked;
                $scope->parked = false;
                $scope->lazyBody = null;
                $scope->lazyRows = false;
                // A moving page still renders the list at its current anchor.
                // Retain its description, not its layout or hit targets.
                // A back tap belongs to the page above. The remount may be
                // on pass two and has no old controls to receive that input.
                $reuse = $last !== null && ($returning || ($c->runtime->allowsLazyReuse && $c->runtime->pass === 0))
                    && Observer::isTracking() && !$scope->capturesReference
                    && $last[0]->get() === $this->body && $last[1] === $scope->version
                    && $last[2] === [$c->width, $c->height, $c->scale, $c->safeArea, $c->theme, $env->memoKey()];
                if ($reuse) {
                    $res = $last[3];
                    if (($counts = $c->runtime->frameCounters) !== null) {
                        $counts->lazyBodiesReused++;
                    }
                } else {
                    // Estimate the description alone, before mounting any
                    // nodes. A large offscreen list should not stay in history.
                    $before = memory_get_usage();
                    $res = $trace !== null ? $trace->call('Computed', $this->body) : ($this->body)();
                    $growth = memory_get_usage() - $before;
                }
                if (
                    $res instanceof View
                    && !$res instanceof Group
                    && !$res instanceof Each
                    && $res->identity === null
                ) {
                    $scope->buildingBody = Observer::isTracking() && !$scope->capturesReference;
                    try {
                        $n = $res->render($c, $env);
                    } finally {
                        $scope->buildingBody = false;
                    }
                    if ($scope->lazyRows && $n !== null && !$scope->dirty) {
                        $scope->lazyBody = $reuse ? $last : [
                            \WeakReference::create($this->body), $scope->version,
                            [$c->width, $c->height, $c->scale, $c->safeArea, $c->theme, $env->memoKey()], $res, $growth,
                        ];
                    }
                    if ($n !== null) {
                        return;
                    }
                }
                $box = $c->open(new Node(Node::CONTAINER, $env->axis));
                if ($res === null || $res === false || $res === []) {
                    $box->hidden();
                } else {
                    View::renderAll($c, $env, $res);
                    View::takeRoom($box, $env->axis, View::flexOfKids($box));
                }
                $c->end();
            },
            $this->body,
        );
    }
}
