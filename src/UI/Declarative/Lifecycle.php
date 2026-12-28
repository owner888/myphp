<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\Native\ViewTask;
use MyPHP\UI\{Context, Node, Theme};
use MyPHP\UI\Reactive\Observer;

/**
 * A view's onAppear, onDisappear and task: kept by the runtime with its
 * node (Runtime::$lifecycles), made the first frame the node is built —
 * when it appears, running onAppear and starting the task — and let go the
 * first frame it is not, when it disappears, running onDisappear.
 */
final class Lifecycle
{
    /** @var list<Closure> */
    private array $gone = [];
    private bool $noted = false;
    /** @internal Painted for a transition or swipe preview, not the active route. */
    public bool $leaving = false;
    /** @var array<int, ViewTask> by modifier position */
    private array $tasks = [];
    private array $receivers = [];
    public ?VideoPresentation $video = null;
    public ?PopoverKept $popover = null;
    private ?Theme $tintSource = null, $tinted = null;
    /** @var array<int, mixed> the values onChange() saw last, by its place among the view's */
    private array $seen = [];
    private bool $targeted = false;
    /** @var array<int, bool> whether the pointer was over the view as each onHover saw it last, by its place among the view's */
    private array $hovered = [];
    /** @var array<int, array{0: float, 1: float}> where each onContinuousHover saw the pointer last, by its place among the view's; none while the pointer is not over the view */
    private array $hoverAt = [];
    /** @var array{0: float, 1: float}|null where a DragGesture's press started, in the window; its last velocity; whether it moved far enough */
    public ?array $dragStart = null, $dragVelocity = null;
    public ?DragGestureValue $dragLast = null;
    public bool $dragActive = false, $magnifying = false;
    private bool $editing = false;

    /** @internal A new press ends any prior hold. The final state also reflects touch cancellation and loss of focus. */
    public function sliderEditing(int $presses, bool $held, Closure $changed): void
    {
        while ($presses-- > 0) {
            if ($this->editing) {
                $changed(false);
            }
            $this->editing = true;
            $changed(true);
        }
        if ($this->editing !== $held) {
            $this->editing = $held;
            $changed($held);
        }
    }

    /** What focused() bound last frame, null before. */
    private ?bool $focusWas = null;

    /** The lifecycle of $node, made the first frame it is built; null without a runtime (a test's single build). @internal */
    public static function of(Context $c, Node $node): ?self
    {
        $rt = $c->runtime;
        return $rt === null ? null : ($rt->lifecycles[$node->id] ??= new self());
    }

    /** The lifecycle of the node to be built with id $id (Context::upcomingId), before it is: what a view keeps of itself without taking the node's local state. @internal */
    public static function ofId(Context $c, int $id): ?self
    {
        $rt = $c->runtime;
        return $rt === null ? null : ($rt->lifecycles[$id] ??= new self());
    }

    /** One derived theme per mounted TabView. The source can be edited in place. @internal */
    public function tabTheme(Theme $source, int $accent): Theme
    {
        if ($this->tinted?->accent !== $accent || $this->tintSource != $source) {
            $this->tintSource = clone $source;
            $t = clone $source;
            $t->accent = $accent;
            [$t->accentHover, $t->accentPressed] = $source->shades($accent);
            $this->tinted = $t;
        }
        return $this->tinted;
    }

    private bool $animatedSeen = false;
    private mixed $animatedValue = null;

    /** Whether the value of animation(_:value:) differs from the frame before's (not on the first). @internal */
    public function animatedChanged(mixed $value): bool
    {
        $changed = $this->animatedSeen && $value !== $this->animatedValue;
        [$this->animatedSeen, $this->animatedValue] = [true, $value];
        return $changed;
    }

    /** Compare the plain UI dependencies before the build takes its final snapshot.
     * State and hooked properties already signal their own writes. @internal */
    public static function perform(Context $c, Closure $action, mixed ...$args): void
    {
        $scope = Observer::current();
        $root = $c->runtime?->rootScope();
        $targets = $scope?->targets() ?? [];
        if ($scope !== $root && $root !== null) {
            array_push($targets, ...$root->targets());
        }
        // Nested closures can share the same source range. If it yielded no
        // targets, compare the captured state rather than assuming a write.
        if ($targets === []) {
            $fn = new \ReflectionFunction($action);
            $before = Observer::snapshot([$fn->getClosureThis(), ...$fn->getClosureUsedVariables()]);
            $action(...$args);
            if ($before !== Observer::snapshot([$fn->getClosureThis(), ...$fn->getClosureUsedVariables()])) {
                $scope?->invalidate();
            }
            return;
        }
        $before = [];
        foreach ($targets as [$ref, $prop]) {
            $before[] = Observer::snapshot($ref->get()?->$prop ?? null);
        }
        $action(...$args);
        foreach ($targets as $i => [$ref, $prop]) {
            if (Observer::snapshot($ref->get()?->$prop ?? null) !== $before[$i]) {
                $scope?->invalidate();
                break;
            }
        }
    }

    /** Appear/disappear once per node; a task also restarts when its id changes. @internal */
    public static function note(Context $c, Node $node, array $events): void
    {
        if ($c->isInert()) {
            if (isset($c->runtime->lifecycles[$node->id])) {
                $c->runtime->lifecycles[$node->id]->leaving = true;
            }
            return;
        }
        $self = self::of($c, $node);
        if ($self === null) {
            return;
        }
        $self->leaving = false;
        $first = !$self->noted;
        $self->noted = true;
        foreach ($events as $index => [$kind, $action]) {
            if ($kind === 'task') {
                [$id, $fn] = $action;
                $previous = $self->tasks[$index] ?? null;
                if ($previous === null || $previous->id !== $id) {
                    $previous?->cancel();
                    $task = $self->tasks[$index] = new ViewTask($id);
                    $task->start($fn);
                    if (!$first) {
                        $c->runtime?->invalidate();
                    }
                }
            } elseif ($kind === 'receive') {
                [$publisher, $perform] = $action;
                $prior = $self->receivers[$index] ?? null;
                if (!$prior || $prior[0]->center !== $publisher->center || $prior[0]->name !== $publisher->name
                    || $prior[0]->object !== $publisher->object) {
                    if ($prior) {
                        $prior[0]->center->removeObserver($prior[1]);
                    }
                    $weak = \WeakReference::create($self);
                    $token = $publisher->center->addObserver($publisher->name, $publisher->object,
                        using: static function ($note) use ($weak, $index): void {
                            $life = $weak->get();
                            if ($life && !$life->leaving && isset($life->receivers[$index])) {
                                ($life->receivers[$index][2])($note);
                            }
                        });
                    $self->receivers[$index] = [$publisher, $token, $perform];
                } else {
                    $self->receivers[$index][2] = $perform;
                }
            } elseif ($first && $kind === 'appear') {
                self::perform($c, $action);
            } elseif ($first) {
                $self->gone[] = $action;
            }
        }
        if ($self->receivers) {
            $self->cancelReceivers($events);
        }
        foreach ($self->tasks as $index => $task) {
            if (($events[$index][0] ?? null) !== 'task') {
                $task->cancel();
                unset($self->tasks[$index]);
            }
        }
    }

    public function cancelReceivers(array $events = []): void
    {
        foreach ($this->receivers as $index => [$publisher, $token]) {
            if (($events[$index][0] ?? null) !== 'receive') {
                $publisher->center->removeObserver($token);
                unset($this->receivers[$index]);
            }
        }
    }

    public function cancelTasks(): void
    {
        foreach ($this->tasks as $task) {
            $task->cancel();
        }
        $this->tasks = [];
    }

    /** Whether $value, the $i-th onChange's, differs from what it was the frame before (not the first frame), as SwiftUI's onChange; the old value in $old. @internal */
    public function changed(int $i, mixed $value, mixed &$old): bool
    {
        $known = array_key_exists($i, $this->seen);
        $old = $this->seen[$i] ?? null;
        $this->seen[$i] = $value;
        return $known && $old !== $value;
    }

    /** Whether the pointer's being over the view changed to $now since the frame before, as the view's onHover number $i saw it. @internal */
    public function hoverChanged(int $i, bool $now): bool
    {
        $was = $this->hovered[$i] ?? false;
        $this->hovered[$i] = $now;
        return $was !== $now;
    }

    /** The phase the view's onContinuousHover number $i reports for the pointer at $at, null as it is not over the view: active as it came or moved, ended as it left, null when nothing changed since the frame before. @param array{0: float, 1: float}|null $at @internal */
    public function hoverMoved(int $i, ?array $at): ?HoverPhase
    {
        $was = $this->hoverAt[$i] ?? null;
        if ($at === null) {
            unset($this->hoverAt[$i]);
        } else {
            $this->hoverAt[$i] = $at;
        }
        if ($at === $was) {
            return null;
        }
        return $at === null ? HoverPhase::ended() : HoverPhase::active(new CGPoint($at[0], $at[1]));
    }

    /** Whether the view has the keyboard focus, $wanted the binding: the app's change of it moves the focus, the user's writes it back. @internal */
    public function focus(bool $wanted, bool $has, ?\Closure $change): bool
    {
        if ($wanted !== $this->focusWas) { // the app set it (or the first frame): the focus follows
            if ($wanted || $has) {
                $change?->__invoke($wanted);
            }
            $now = $wanted;
        } else {
            $now = $has; // the user moved it
        }
        $this->focusWas = $now;
        return $now;
    }

    /** Whether a drag's being over the view, of what it takes, changed to $now since the frame before. @internal */
    public function targetChanged(bool $now): bool
    {
        $was = $this->targeted;
        $this->targeted = $now;
        return $was !== $now;
    }

    public function __destruct()
    {
        $this->cancelReceivers();
        $this->cancelTasks();
        foreach ($this->gone as $fn) {
            $fn();
        }
    }
}
