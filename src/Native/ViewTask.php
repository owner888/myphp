<?php

declare(strict_types=1);

namespace MyPHP\Native;

use Closure;
use Fiber;
use MyPHP\RunLoop;
use MyPHP\UI\Reactive\Observer;

/** @internal A view owns this cancellation state, not a strong reference to a suspended Fiber. */
final class ViewTask
{
    /** @var ?\WeakMap<Fiber, self> */
    private static ?\WeakMap $tasks = null;
    public ?int $sleep = null;
    public bool $cancelled = false;

    public function __construct(public readonly mixed $id) {}

    public function start(Closure $action): void
    {
        $fiber = new Fiber($action);
        self::$tasks ??= new \WeakMap();
        self::$tasks[$fiber] = $this;
        $fiber->start();
        Observer::sync();
    }

    public static function current(): ?self
    {
        $fiber = Fiber::getCurrent();
        return $fiber === null ? null : (self::$tasks[$fiber] ?? null);
    }

    public function cancel(): void
    {
        $this->cancelled = true;
        if ($this->sleep !== null) {
            RunLoop::cancel($this->sleep);
            $this->sleep = null;
        }
    }
}
