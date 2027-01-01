<?php

declare(strict_types=1);

namespace MyPHP\UI\Reactive;

use Closure;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionProperty;
use WeakMap;
use WeakReference;

/**
 * Fine-grained reactive dependency tracker for MyPHP.
 *
 * Supports both:
 * 1. Zero-boilerplate plain PHP properties (`public int $count = 0;`) via
 *    cached closure token inspection + fine-grained property diffing.
 * 2. Explicit PHP 8.4+ Property Hooks (`Observer::get` / `Observer::set`)
 *    and `State<T>` values.
 *
 * Uses WeakMap<object, ...> and WeakReference<Scope> so neither state
 * objects nor view scopes ever form reference cycles (gc_collect_cycles() === 0).
 */
final class Observer
{
    /** @var ?WeakMap<object, array<string|int, array<int, WeakReference<Scope>>>> */
    private static ?WeakMap $deps = null;
    /** @var ?WeakMap<object, array<string, mixed>> plain objects watched for async/event mutations */
    private static ?WeakMap $plainObjects = null;
    private static ?Scope $active = null;
    /** @var list<?Scope> */
    private static array $stack = [];
    private static bool $untracked = false;
    private static int $batchDepth = 0;
    /** @var array<int, Scope> */
    private static array $batched = [];

    /** @var array<string, list<array{props: list<array{0: string, 1: string}>, methods: list<array{0: string, 1: string}>, bare: array<string, true>}>> */
    private static array $closureCache = [];
    /** @var array<string, int> cursor for disambiguating multiple closures on the same line */
    private static array $lineCursor = [];
    /** @var array<string, list<string>> cached property names read by Class::method */
    private static array $methodCache = [];
    /** @var array<string, int> how many times a file was loaded again (forgetFile): part of a scope's closure key, so its targets are found anew */
    private static array $fileGen = [];

    private const EVENT_MODIFIERS = [
        'onTapGesture' => true,
        'onAppear' => true,
        'onBack' => true,
        'onDisappear' => true,
        'task' => true,
        'onChange' => true,
        'onHover' => true,
        'onSubmit' => true,
        'onKeyPress' => true,
        'refreshable' => true,
        'onMove' => true,
        'onChanged' => true,
        'onEnded' => true,
    ];

    /** Runs $fn within reactive $scope, recording both hooked and plain property dependencies. */
    public static function run(Scope $scope, Closure $fn, ?Closure $userClosure = null): mixed
    {
        $scope->setParent(self::$active);
        self::$stack[] = self::$active;
        self::$active = $scope;
        $scope->begin();
        if (!self::$untracked && $userClosure !== null) {
            self::bindClosure($scope, $userClosure);
        }
        try {
            return $fn();
        } finally {
            if (!self::$untracked) {
                $scope->snapshotPlain();
            }
            self::$active = array_pop(self::$stack);
        }
    }

    /** Binds a window's root view closure and optional state object to its root reactive scope. @internal */
    public static function bindRoot(Scope $scope, Closure $view, ?object $state = null): void
    {
        if (self::$untracked) {
            return;
        }
        if ($state === null || self::isEngineObject($state)) {
            self::bindClosure($scope, $view);
            return;
        }
        // Content::file keeps its root closure. Its subscriptions survive
        // begin(); only the values need fresh snapshots after this build.
        $binding = $scope->rootBinding;
        if ($binding !== null && $binding[0]->get() === $view && $binding[1]->get() === $state
            && $binding[2] === array_keys(get_object_vars($state)) && $binding[3] === self::$fileGen) {
            return;
        }
        self::bindClosure($scope, $view);
        $targets = $scope->targets();
        $seen = [];
        foreach ($targets as [$ref, $prop]) {
            if (($o = $ref->get()) !== null) {
                $seen[spl_object_id($o) . ':' . $prop] = true;
            }
        }
        $props = array_keys(get_object_vars($state));
        foreach ($props as $prop) {
            self::addTarget($scope, $targets, $seen, $state, (string) $prop);
        }
        $scope->setTargets('root:' . spl_object_id($state), $targets);
        $visited = [];
        if (!method_exists($state, '__isset') && self::stateOnly($view, $state, $visited)) {
            $scope->rootBinding = [WeakReference::create($view), WeakReference::create($state), $props, self::$fileGen];
        }
    }

    /** A captured reference can change its target; other objects have their own changing property sets. */
    private static function stateOnly(Closure $fn, object $state, array &$visited): bool
    {
        $id = spl_object_id($fn);
        if (isset($visited[$id])) {
            return true;
        }
        $visited[$id] = true;
        $rf = new ReflectionFunction($fn);
        if (($rf->getClosureThis() ?? $state) !== $state) {
            return false;
        }
        $used = $rf->getClosureUsedVariables();
        foreach ($used as $key => $value) {
            if (\ReflectionReference::fromArrayElement($used, $key) !== null
                || is_object($value) && $value !== $state
                    && (!$value instanceof Closure || !self::stateOnly($value, $state, $visited))) {
                return false;
            }
        }
        return true;
    }

    /** Runs $fn without recording any reactive dependencies. */
    public static function untrack(Closure $fn): mixed
    {
        $was = self::$untracked;
        self::$untracked = true;
        try {
            return $fn();
        } finally {
            self::$untracked = $was;
        }
    }

    /** Batches multiple state mutations inside $fn and invalidates affected scopes once at the end. */
    public static function batch(Closure $fn): mixed
    {
        self::$batchDepth++;
        try {
            return $fn();
        } finally {
            if (--self::$batchDepth === 0 && self::$batched !== []) {
                $pending = self::$batched;
                self::$batched = [];
                foreach ($pending as $scope) {
                    $scope->invalidate();
                }
            }
        }
    }

    /** Records that the currently building Scope depends on $target::$property. */
    public static function track(object $target, string|int $property): void
    {
        if (self::$active === null || self::$untracked) {
            return;
        }
        self::subscribe(self::$active, $target, $property);
    }

    private static function subscribe(Scope $scope, object $target, string|int $property): void
    {
        self::$deps ??= new WeakMap();
        $id = spl_object_id($scope);
        if ((self::$deps[$target][$property][$id] ?? null)?->get() !== $scope) {
            // Write in place: a local copy would separate the entire property
            // table for each new field and the subscriber list for each row.
            self::$deps[$target] ??= [];
            self::$deps[$target][$property][$id] = WeakReference::create($scope);
        }
    }

    /** Notifies all scopes subscribed to $target::$property that its value changed. */
    public static function trigger(object $target, string|int $property): void
    {
        if (self::$deps === null || !isset(self::$deps[$target])) {
            return;
        }
        $map = self::$deps[$target];
        if (!isset($map[$property])) {
            return;
        }
        $pruned = false;
        foreach ($map[$property] as $id => $ref) {
            $scope = $ref->get();
            if ($scope === null) {
                unset($map[$property][$id]);
                $pruned = true;
                continue;
            }
            $scope->changed($property);
            if (self::$batchDepth > 0) {
                self::$batched[$id] = $scope;
            } else {
                $scope->invalidate();
            }
        }
        if ($pruned) {
            if ($map[$property] === []) {
                unset($map[$property]);
            }
            self::$deps[$target] = $map;
        }
    }

    /**
     * PHP 8.4 Property Hook helper for `get`:
     * `public int $count = 0 { get => Observer::get($this, 'count', $this->count); }`
     */
    public static function get(object $target, string|int $property, mixed $value): mixed
    {
        self::track($target, $property);
        return $value;
    }

    /**
     * PHP 8.4 Property Hook helper for `set`:
     * `public int $count = 0 { set => Observer::set($this, 'count', $this->count, $value); }`
     */
    public static function set(object $target, string|int $property, mixed $old, mixed $value): mixed
    {
        if ($old !== $value) {
            self::trigger($target, $property);
        }
        return $value;
    }

    /** Whether a reactive scope is currently active. */
    public static function isTracking(): bool
    {
        return self::$active !== null && !self::$untracked;
    }

    /** The currently active reactive scope, or null outside a reactive build. */
    public static function current(): ?Scope
    {
        return self::$active;
    }

    /**
     * Value snapshot that also captures one level of an object's properties: an object property's value
     * (`$this->doc`, whose `title` the view reads) and the objects inside an array (list<Message>), so a
     * change inside one is seen; deeper objects by identity. @internal
     */
    public static function snapshot(mixed $val): mixed
    {
        if (is_array($val)) {
            $out = [];
            foreach ($val as $k => $v) {
                $out[$k] = is_object($v) ? self::objectSnapshot($v) : $v;
            }
            return $out;
        }
        return is_object($val) ? self::objectSnapshot($val) : $val;
    }

    /** An object's identity and public properties, objects among them by identity (the snapshot holds none, so it keeps nothing alive); an engine object (State, a closure) by identity alone: a State tracks itself. */
    private static function objectSnapshot(object $o): array
    {
        if (self::isEngineObject($o)) {
            return [spl_object_id($o)];
        }
        // get_object_vars preserves references held by controls. Never write identities through them.
        $vars = [];
        foreach (get_object_vars($o) as $k => $v) {
            $vars[$k] = is_object($v) ? spl_object_id($v) : $v;
        }
        return [spl_object_id($o), $vars];
    }

    /**
     * Forgets what was parsed of $file, loaded again (a view file's hot reload): the closures in it are parsed from
     * its new source, and scopes find their targets anew. @internal
     */
    public static function forgetFile(string $file): void
    {
        ClosureSource::forget($file);
        $prefix = "$file:";
        foreach ([&self::$closureCache, &self::$lineCursor] as &$cache) {
            foreach (array_keys($cache) as $key) {
                if (str_starts_with($key, $prefix)) {
                    unset($cache[$key]);
                }
            }
        }
        unset($cache);
        self::$fileGen[$file] = (self::$fileGen[$file] ?? 0) + 1;
    }

    /** Registers a plain property snapshot for async/event diffing in sync(). @internal */
    public static function watchPlain(object $target, string $property, mixed $snapshot): void
    {
        self::$plainObjects ??= new WeakMap();
        // Writing back a local copy separates the entire property table
        // for every visited field on large observed page models.
        self::$plainObjects[$target] ??= [];
        self::$plainObjects[$target][$property] = $snapshot;
    }

    /**
     * Diffs watched plain properties after async timers, Fibers, process or
     * menu callbacks and triggers only the specific properties that mutated.
     */
    public static function sync(): void
    {
        if (self::$plainObjects === null) {
            return;
        }
        foreach (self::$plainObjects as $obj => $props) {
            $changed = false;
            foreach ($props as $prop => $was) {
                $now = self::snapshot($obj->$prop ?? null);
                if ($now !== $was) {
                    $props[$prop] = $now;
                    $changed = true;
                    self::trigger($obj, $prop);
                }
            }
            if ($changed) {
                self::$plainObjects[$obj] = $props;
            }
        }
    }

    private static function bindClosure(Scope $scope, Closure $fn): void
    {
        $rf = new ReflectionFunction($fn);
        $file = (string) $rf->getFileName();
        $start = (int) $rf->getStartLine();
        $end = (int) $rf->getEndLine();
        // The objects it captured are part of the key: the same closure made again over another object (a row's
        // item) targets that object's properties, not those of the one it was first made over.
        $key = "$file:$start:$end:" . (self::$fileGen[$file] ?? 0);
        if (($bound = $rf->getClosureThis()) !== null) {
            $key .= ':' . spl_object_id($bound);
        }
        foreach ($rf->getClosureUsedVariables() as $v) {
            if (is_object($v) && !$v instanceof Closure) {
                $key .= ':' . spl_object_id($v);
            }
        }
        if ($scope->hasClosureKey($key)) {
            // begin() keeps subscriptions. trigger() prunes only dead scopes;
            // snapshotPlain() still reads every live target after this build.
            return;
        }
        // A reference capture can change without notifying the scope. Do not
        // retain a lazy list description across input for such builders.
        $scope->capturesReference = false;
        $targets = [];
        $seen = [];
        $visitedClosures = [];
        self::collectClosureTargets($scope, $fn, $targets, $seen, $visitedClosures);
        $scope->setTargets($key, $targets);
    }

    /**
     * @param list<array{0: WeakReference<object>, 1: string}> $targets
     * @param array<string, true> $seen
     * @param array<int, true> $visitedClosures
     */
    private static function collectClosureTargets(
        Scope $scope,
        Closure $fn,
        array &$targets,
        array &$seen,
        array &$visitedClosures,
    ): void {
        $cid = spl_object_id($fn);
        if (isset($visitedClosures[$cid])) {
            return;
        }
        $visitedClosures[$cid] = true;
        $rf = new ReflectionFunction($fn);
        $file = (string) $rf->getFileName();
        $start = (int) $rf->getStartLine();
        $end = (int) $rf->getEndLine();
        $thisObj = $rf->getClosureThis();
        $used = $rf->getClosureUsedVariables();
        foreach ($used as $name => $_) {
            if (\ReflectionReference::fromArrayElement($used, $name) !== null) {
                $scope->capturesReference = true;
                break;
            }
        }
        $vars = $used;
        if ($thisObj !== null) {
            $vars['this'] = $thisObj;
        }
        $accesses = self::parseClosureAt($file, $start, $end);
        if ($accesses !== null) {
            foreach ($accesses['props'] as [$varName, $prop]) {
                $v = substr($varName, 1);
                $obj = $vars[$v] ?? null;
                if (is_object($obj) && !self::isEngineObject($obj)) {
                    self::addTarget($scope, $targets, $seen, $obj, $prop);
                }
            }
            foreach ($accesses['methods'] as [$varName, $method]) {
                $v = substr($varName, 1);
                $obj = $vars[$v] ?? null;
                if (is_object($obj) && !self::isEngineObject($obj) && method_exists($obj, $method)) {
                    foreach (self::parseMethodProps($obj, $method) as $prop) {
                        self::addTarget($scope, $targets, $seen, $obj, $prop);
                    }
                }
            }
            // A variable read other than as $var->name — passed to a function (fmt($this)), read by a name in a
            // variable ($this->$key, $this->{…}) — may reach any property: all of them, beside the ones named.
            foreach ($accesses['bare'] as $varName => $_) {
                $v = substr($varName, 1);
                $val = $vars[$v] ?? null;
                if ($val instanceof Closure) {
                    self::collectClosureTargets($scope, $val, $targets, $seen, $visitedClosures);
                } elseif (is_object($val) && !self::isEngineObject($val)) {
                    foreach (array_keys(get_object_vars($val)) as $prop) {
                        self::addTarget($scope, $targets, $seen, $val, (string) $prop);
                    }
                }
            }
        } else {
            foreach ($vars as $obj) {
                if ($obj instanceof Closure) {
                    self::collectClosureTargets($scope, $obj, $targets, $seen, $visitedClosures);
                } elseif (is_object($obj) && !self::isEngineObject($obj)) {
                    foreach (array_keys(get_object_vars($obj)) as $prop) {
                        self::addTarget($scope, $targets, $seen, $obj, (string) $prop);
                    }
                }
            }
        }
    }

    /**
     * @param list<array{0: WeakReference<object>, 1: string}> $targets
     * @param array<string, true> $seen
     */
    private static function addTarget(Scope $scope, array &$targets, array &$seen, object $obj, string $prop): void
    {
        $id = spl_object_id($obj) . ':' . $prop;
        if (isset($seen[$id])) {
            return;
        }
        if (!property_exists($obj, $prop) && !isset($obj->$prop)) {
            return;
        }
        if (property_exists($obj, $prop)) {
            $rp = new ReflectionProperty($obj, $prop);
            if (!$rp->isPublic()) {
                return;
            }
        }
        $seen[$id] = true;
        $targets[] = [WeakReference::create($obj), $prop];
        self::subscribe($scope, $obj, $prop);
    }

    private static function isEngineObject(object $obj): bool
    {
        if ($obj instanceof Closure || $obj instanceof State || $obj instanceof Scope) {
            return true;
        }
        $cls = $obj::class;
        return (
            str_starts_with($cls, 'MyPHP\\UI\\')
            || str_starts_with($cls, 'MyPHP\\Platform\\')
            || $cls === 'MyPHP\\Window'
        );
    }

    /** @return ?array{props: list<array{0: string, 1: string}>, methods: list<array{0: string, 1: string}>, bare: array<string, true>} */
    private static function parseClosureAt(string $file, int $start, int $end): ?array
    {
        $key = "$file:$start:$end";
        if (!isset(self::$closureCache[$key])) {
            $found = ClosureSource::at($file, $start, $end);
            $tokens = $found === [] ? [] : ClosureSource::tokens($file);
            self::$closureCache[$key] = array_map(static fn(array $c) => self::scanRange(
                $tokens,
                $c[1],
                $c[2],
            ), $found);
        }
        $list = self::$closureCache[$key];
        if ($list === []) {
            return null;
        }
        if (count($list) === 1) {
            return $list[0];
        }
        $idx = (self::$lineCursor[$key] ?? 0) % count($list);
        self::$lineCursor[$key] = $idx + 1;
        return $list[$idx];
    }

    /** @return list<string> */
    private static function parseMethodProps(object $obj, string $method, array &$visited = []): array
    {
        $key = $obj::class . '::' . $method;
        if (isset($visited[$key])) {
            return [];
        }
        $visited[$key] = true;
        if (isset(self::$methodCache[$key])) {
            return self::$methodCache[$key];
        }
        $rm = new ReflectionMethod($obj, $method);
        $file = (string) $rm->getFileName();
        if ($file === '' || !is_file($file)) {
            return self::$methodCache[$key] = [];
        }
        $start = (int) $rm->getStartLine();
        $end = (int) $rm->getEndLine();
        $tokens = ClosureSource::tokens($file);
        $props = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if ($t->line < $start) {
                continue;
            }
            if ($t->line > $end) {
                break;
            }
            if (
                $t->is(T_VARIABLE)
                && $t->text === '$this'
                && isset($tokens[$i + 2])
                && $tokens[$i + 1]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
                && $tokens[$i + 2]->is(T_STRING)
            ) {
                $name = $tokens[$i + 2]->text;
                if (($tokens[$i + 3] ?? null)?->text === '(') {
                    if (($tokens[$i + 4] ?? null)?->is(T_ELLIPSIS) && ($tokens[$i + 5] ?? null)?->text === ')') {
                        continue;
                    }
                    if (method_exists($obj, $name)) {
                        foreach (self::parseMethodProps($obj, $name, $visited) as $mp) {
                            $props[$mp] = true;
                        }
                    }
                } else {
                    $props[$name] = true;
                }
            } elseif (
                $t->is(T_VARIABLE)
                && $t->text === '$this'
                && !(
                    ($tokens[$i + 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
                    && ($tokens[$i + 2] ?? null)?->is(T_STRING)
                )
            ) {
                foreach (get_object_vars($obj) as $p => $_) {
                    $props[$p] = true;
                } // passed on, or read by a name in a variable: any property
            }
        }
        return self::$methodCache[$key] = array_keys($props);
    }

    /**
     * Scans tokens[$from..$to], skipping nested 0-arg closures and event handler closures.
     * @param list<\PhpToken> $tokens
     * @return array{props: list<array{0: string, 1: string}>, methods: list<array{0: string, 1: string}>, bare: array<string, true>}
     */
    private static function scanRange(array $tokens, int $from, int $to): array
    {
        $props = [];
        $methods = [];
        $bare = [];
        for ($i = $from; $i <= $to; $i++) {
            $t = $tokens[$i];
            if ($t->is(T_FN) || $t->is(T_FUNCTION) && ClosureSource::isAnonymousFunction($tokens, $i)) {
                [, $nestedEnd] = ClosureSource::bounds($tokens, $i);
                if (self::shouldSkipNestedClosure($tokens, $i)) {
                    $i = $nestedEnd;
                    continue;
                }
            }
            if ($t->is(T_VARIABLE)) {
                $var = $t->text;
                $op = $tokens[$i + 1] ?? null;
                $mem = $tokens[$i + 2] ?? null;
                if (
                    $op !== null
                    && $op->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
                    && $mem !== null
                    && $mem->is(T_STRING)
                ) {
                    $after = $tokens[$i + 3] ?? null;
                    if ($after?->text === '(') {
                        if (($tokens[$i + 4] ?? null)?->is(T_ELLIPSIS) && ($tokens[$i + 5] ?? null)?->text === ')') {
                            $i += 5;
                            continue;
                        }
                        $methods[] = [$var, $mem->text];
                    } else {
                        $props[] = [$var, $mem->text];
                    }
                    $i += 2;
                } else {
                    $bare[$var] = true;
                }
            }
        }
        return ['props' => $props, 'methods' => $methods, 'bare' => $bare];
    }

    /**
     * Whether nested closure at $i is a 0-arg child Computed closure or an event handler
     * (and therefore should not pollute the enclosing scope's direct dependencies).
     * @param list<\PhpToken> $tokens
     */
    private static function shouldSkipNestedClosure(array $tokens, int $i): bool
    {
        $j = $i + 1;
        if (($tokens[$j] ?? null)?->text === '&') {
            $j++;
        }
        if (($tokens[$j] ?? null)?->text === '(' && ($tokens[$j + 1] ?? null)?->text === ')') {
            return true; // 0-arg closure: either a child Computed scope, an action callback, or a sheet/task
        }
        $prev1 = $tokens[$i - 1] ?? null;
        $prev2 = $tokens[$i - 2] ?? null;
        if (
            $prev1?->text === ':'
            && $prev2 !== null
            && in_array($prev2->text, ['action', 'onEditingChanged', 'onRelease', 'destination'], true)
        ) {
            return true;
        }
        if ($prev1?->text === '(' && $prev2 !== null && isset(self::EVENT_MODIFIERS[$prev2->text])) {
            return true;
        }
        return false;
    }
}
