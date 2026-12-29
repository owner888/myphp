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
                $scope->lazyBody = null;
                $scope->lazyRows = false;
                // A scroll must still lay out the list at its new anchor. A
                // stable builder need not recreate every offscreen View.
                $reuse = $last !== null && $c->runtime->wheeled && $c->runtime->pass === 0
                    && $last[0]->get() === $this->body && $last[1] === $scope->version
                    && $last[2] === [$c->width, $c->height, $c->scale, $c->safeArea, $c->theme, $env->memoKey()];
                if ($reuse) {
                    $res = $last[3];
                    if (($counts = $c->runtime->frameCounters) !== null) {
                        $counts->lazyBodiesReused++;
                    }
                } else {
                    $res = $trace !== null ? $trace->call('Computed', $this->body) : ($this->body)();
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
                            [$c->width, $c->height, $c->scale, $c->safeArea, $c->theme, $env->memoKey()], $res,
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
