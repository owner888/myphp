<?php

declare(strict_types=1);

namespace MyPHP\UI;

/**
 * Subtrees kept from frame to frame (Context::memo): a memo built once is
 * placed again, its nodes as they were laid out, while what it was built
 * from is the same, nothing the pointer or the keys did this frame could
 * have reached it, and its build asked for no frame of its own. What its
 * build registered with the runtime and the context (clicks it takes,
 * steppers, local state…) is noted as it is built and given back each frame
 * it is placed again; a build that changed anything else there is not kept.
 * Not the reference implementation's, whose nodes are compared one by one: in PHP that costs about
 * as much as laying them out (docs/upstream-deviations.md).
 */
trait RuntimeMemo
{
    /**
     * The memos of the frames before, by the id of their node: what they were built from, the context they were built
     * in, the node, what the build registered, the ids recorded under it (last frame) and where they showed, the states
     * inside it and how they were, the frame it was last placed in, whether its build read the keys; what it added to
     * the context (ctxAdds), what recording it added (rec, memoRecordEnd) and its quads (paint, memoPaintEnd).
     * @var array<int, array{deps: array, ctx: array, style: TextStyle, node: Node, adds: array, ids: array<int, true>, area: ?array{0: float, 1: float, 2: float, 3: float}, states: list<array{0: object, 1: array}>, frame: int, keys: bool, scrollInput?: bool, ctxAdds?: array, rec?: array, paint?: array, tape?: RowTape|false, rowShape?: array}>
     */
    private array $memos = [];
    // A second spare covers a quick reversal. More did not improve reuse.
    private const SPARE_ROWS = 2;
    /** @var array<int, array{shape: array, ctx: array, style: TextStyle, node: Node, adds: array, count: int}> */
    private array $spareRows = [];
    /** @var list<array{0: float, 1: float}> where the pointer was, went, pressed or scrolled since the frame before: a memo there is built again */
    private array $memoPoints = [];
    /** @var list<array{0: float, 1: float}> Actual pointer input for reactive scopes, excluding touch scroll routing. */
    private array $reactivePoints = [];
    /** Whether a key, a command or text came this frame: what reads keys (shortcut()) or holds the focus is built again. */
    private bool $memoKeyed = false;
    private bool $tapNeutral = false;
    /** Whether the state the build reads outside the nodes (the focus, a press, a tip, a menu, a drag…) changed since the frame before: every memo is built again. */
    private bool $memoStale = true;
    /** That state last frame, and the pointer then (null outside the window). */
    private ?array $memoSeen = null;
    /** For Computed memos: whether what every node may read changed since the frame before (memoStale, but for the focus and the press), and the ids the focus or the press left or went to, whose memos alone are built again. */
    private bool $reactiveStale = true;
    /** @var array<int, bool> Whether a touch also invalidates descendants of this node. */
    private array $reactiveTouched = [];
    private ?array $memoPointer = null;
    /** Whether what is being built read the keys of the frame (shortcut(), takeKeys(), submitMods()). */
    private bool $readsKeys = false;
    /** Whether what is being built queried rectOf() for a node not yet laid out. */
    private bool $unmeasuredRect = false;
    /** The runtime's state that a memo's build changes, as it was before it, while one is built: [values, its own flags]. */
    private array $memoMarks = [];
    /** The window's root reactive scope, tracking State and PHP 8.4 Property Hook reads outside Computed subtrees. */
    private ?Reactive\Scope $rootScope = null;
    /** @var array<int, Reactive\Scope> persistent reactive scopes by Computed node id */
    private array $scopes = [];

    /** The window's root reactive scope. @internal */
    public function rootScope(): Reactive\Scope
    {
        return $this->rootScope ??= new Reactive\Scope($this);
    }

    /** The reactive scope of Computed subtree $id. @internal */
    public function reactiveScope(int $id): Reactive\Scope
    {
        return $this->scopes[$id] ??= new Reactive\Scope($this);
    }

    /** The context the nodes memos keep are in from the frame they were built on (memoKeeper). */
    private ?Context $keeper = null;

    /** @internal Context::memo: the context of no tree, but the runtime, that kept nodes are in; $make makes it the first time. @param \Closure(): Context $make */
    public function memoKeeper(\Closure $make): Context
    {
        return $this->keeper ??= $make();
    }

    /** @internal Input permits retaining a lazy view description. Rows still handle their own input. */
    public bool $allowsLazyReuse = false;

    /**
     * A cancelled touch press can hand off to momentum within a single frame:
     * final finger deltas, one scrollEnd, and/or the first fling delta.
     * No press, release, wheel or other interaction may share this exception.
     */
    private function flingHandoff(array $events): bool
    {
        if ($this->input->mouseInside || $this->input->mouseDown || $this->pointerPress !== null) {
            return false;
        }
        $last = count($events) - 1;
        $end = $events[$last][0] === 'scrollEnd' ? $last : $last - 1;
        if (($events[$end][0] ?? null) !== 'scrollEnd') {
            return false;
        }
        foreach ($events as $i => $e) {
            if ($i === $end) {
                continue;
            }
            if ($e[0] !== 'scroll' || !($e[5] ?? false) || ($e[6] ?? false) !== ($i > $end)) {
                return false;
            }
        }
        return true;
    }

    /** Notes, once the frame's input is in, what reaches memos this frame: the points the pointer touched, the keys, the state they read. */
    private function memoFrame(array $events): void
    {
        if ($this->spareRows !== [] && (
            !$this->wheeled && $this->heldTouchScroll === null || \MyPHP\App::memoryPressure() !== \MyPHP\MemoryPressure::Normal
        )) {
            $this->spareRows = [];
        }
        $this->allowsLazyReuse = true;
        $this->memoPoints = [];
        $this->reactivePoints = [];
        $this->memoKeyed = false;
        $this->tapNeutral = false;
        foreach ($events as $e) {
            // A lone primary down or a scroll after press cancellation
            // cannot activate a tap. Never extend this to a release.
            if ($this->touch && $this->touchMode && count($events) === 1) {
                $this->tapNeutral = ($e[0] === 'down' && $e[3] === 0 && $e[4] === 1)
                    || ($e[0] === 'scroll' && !$this->input->mouseInside && ($e[5] ?? true));
            }
            // A quiet animation or a scroll-only batch can keep the description.
            // A lift paired with the last finger or first inertial delta is still scroll-only.
            if ($this->touch && $this->touchMode && ($e[0] === 'scrollEnd' || $e[0] === 'down' && $e[3] === 0)) {
                $this->allowsLazyReuse = count($events) === 1
                    || $e[0] === 'scrollEnd' && $this->flingHandoff($events);
                if ($this->frameCounters !== null) {
                    if ($e[0] === 'down') {
                        $this->frameCounters->touchDowns++;
                    } else {
                        $this->frameCounters->scrollEnds++;
                    }
                }
            } elseif ($e[0] !== 'scroll') {
                $this->allowsLazyReuse = false;
            }
            if (in_array($e[0], ['down', 'up', 'drag', 'scroll', 'magnify', 'pressure'], true)) {
                $pt = [(float) $e[1], (float) $e[2]];
                $this->memoPoints[] = $pt;
                // After cancelTouchPress the phone keeps sending the gesture's
                // origin for scroll routing. It is no longer a press or hover.
                if ($e[0] !== 'scroll' || !$this->touch || $this->input->mouseInside || !($e[5] ?? true)) {
                    $this->reactivePoints[] = $pt;
                }
            } elseif (in_array($e[0], ['key', 'edit', 'command', 'insert', 'access', 'accessOn'], true)) {
                $this->memoKeyed = true;
            }
        }
        $pointer = $this->input->mouseInside ? [$this->input->mouseX, $this->input->mouseY] : null;
        if ($pointer !== null) {
            $this->memoPoints[] = $pointer; // where it rests: what moves under it hovers
        }
        if ($this->memoPointer !== $pointer) {
            if ($this->memoPointer !== null) {
                $this->memoPoints[] = $this->memoPointer; // where it was: what it left hovers no longer
                $this->reactivePoints[] = $this->memoPointer;
            }
            if ($pointer !== null) {
                $this->reactivePoints[] = $pointer;
            }
        }
        $this->memoPointer = $pointer;
        // What only the nodes it names show (the focus and its ring, the press), apart from what every node may read.
        $press = $this->pointerPress['id'] ?? null;
        $local = [
            $this->focus,
            $this->focusVisible,
            $press,
            $this->pointerPress['down'] ?? null,
            // Remember the old target too: it may be inert by the next frame.
            $this->focus !== null && !$this->focusVisible && isset($this->targets[$this->focus]),
            // A gap between controls can hit the router's page itself.
            // Its descendants still see the real press and exit points.
            $this->touch && $this->touchMode && $press !== null && isset($this->targets[$press])
                && !isset($this->clickable[$press]) && !isset($this->inputs[$press]) && !isset($this->draggables[$press]),
        ];
        $global = [
            $this->tip,
            $this->tipAnchor,
            $this->tipByFocus,
            $this->sliding,
            $this->valueDrag !== null,
            $this->drag !== null,
            $this->dataOver,
            $this->fileOver,
            $this->menuAsked,
            $this->menuChosen,
            $this->modal,
            $this->windowFocus,
            $this->fullScreen,
            $this->captured,
            $this->reduceMotion,
            $this->rightToLeft,
            $this->dirOverride,
            $this->inspector?->open ?? false,
            $this->selection->scope,
            $this->selection->anchor,
            $this->selection->caret,
        ];
        $seen = [$local, $global];
        $last = $this->memoSeen;
        $this->memoStale = $seen !== $last;
        $this->reactiveStale = $last === null || $global !== $last[1];
        $this->reactiveTouched = [];
        if ($this->pinchSamples !== []) {
            // The gesture can end outside the original memo's bounds.
            $this->reactiveTouched[array_key_first($this->pinchSamples)] = true;
        }
        if (!$this->reactiveStale && $local !== $last[0]) { // the focus or the press moved: the nodes it left and the ones it went to
            foreach ([$last[0], $local] as [$focus, , $press, , $page, $pagePress]) {
                if ($focus) {
                    // A router parks focus on the page, not its rows. Memos
                    // containing the page must still see focusWithin change.
                    $this->reactiveTouched[$focus] = !$page || ($this->reactiveTouched[$focus] ?? false);
                }
                if ($press) {
                    $this->reactiveTouched[$press] = !$pagePress || ($this->reactiveTouched[$press] ?? false);
                }
            }
        }
        if ($last === null || $this->focus !== $last[0][0] || $this->focusVisible !== $last[0][1]) {
            $this->tapNeutral = false;
        }
        $this->memoSeen = $seen;
    }

    /** Nodes the frame's passes built anew, not kept (Context counts them as they are added). @internal Context */
    public int $builtNodes = 0;
    /** Whether the frame was built from a declarative view (Content::render), whose parts closure children keep: one the engine's builder builds (the framework's own windows) is not told of them. @internal Content */
    public bool $declarative = false;
    /** Frames in a row that built BUILT_MANY nodes or more anew, and whether that was told. */
    private int $builtRun = 0;
    private bool $builtTold = false;

    /** How many nodes built anew, over how many frames in a row, tell of a view that builds all of itself each frame. */
    public const BUILT_MANY = 1000, BUILT_FRAMES = 30;

    /**
     * Tells, once, of a view whose frames build BUILT_MANY nodes or more anew frame after frame: one whose parts are
     * not kept, as closure children or stacks told by value are (docs/ui/performance.md). A warning for the inspector,
     * logged in development.
     */
    private function noteBuilt(): void
    {
        $built = $this->builtNodes;
        if ($this->frameCounters !== null) {
            $this->frameCounters->nodesBuilt += $built;
        }
        $declarative = $this->declarative;
        $this->builtNodes = 0;
        $this->declarative = false;
        if ($this->builtTold || !$declarative) {
            $this->builtRun = 0;
            return;
        }
        $this->builtRun = $built >= self::BUILT_MANY ? $this->builtRun + 1 : 0;
        if ($this->builtRun < self::BUILT_FRAMES) {
            return;
        }
        $this->builtTold = true;
        $msg = sprintf(
            'ui: %d frames in a row each built %d nodes or more anew (%d the last): split the view into closure children'
            . ' (VStack()(fn() => …, fn() => …)) along the state each part reads, so that a change builds only its part (docs/ui/performance.md)',
            self::BUILT_FRAMES,
            self::BUILT_MANY,
            $built,
        );
        $this->warn($msg);
        if (\MyPHP\App::isDev()) {
            \MyPHP\Logger::warn($msg, 'ui');
        }
    }

    /** Whether Computed memo $id holds a node the focus or the press moved from or to, or sits inside one (a row of the list that took the focus). */
    private function touchedByFocus(int $id, array $ids): bool
    {
        $checkParents = false;
        foreach ($this->reactiveTouched as $t => $descendants) {
            if (isset($ids[$t])) {
                return true;
            }
            $checkParents = $checkParents || $descendants;
        }
        if (!$checkParents) {
            return false;
        }
        for ($a = $this->parents[$id] ?? 0, $n = 0; $a !== 0 && $n < 1024; $a = $this->parents[$a] ?? 0, $n++) {
            if ($this->reactiveTouched[$a] ?? false) {
                return true;
            }
        }
        return false;
    }

    /**
     * The node memo $id built last, placed again, or null when it is built again: in the first pass of a frame, from the
     * same $deps in the same context, none of the frame's input reaching it, the states inside it as they were.
     */
    public function memoHit(int $id, array $deps, array $ctx, TextStyle $style): ?Node
    {
        $m = $this->memos[$id] ?? null;
        if (
            $m === null
            || $this->pass !== 0
            || $this->memoStale
            || $m['deps'] !== $deps
            || $m['ctx'] !== $ctx
            || $m['style'] != $style
            || $m['area'] === null && $m['ids'] === []
        ) {
            return null;
        }
        if ($this->memoKeyed && ($m['keys'] || $this->focus !== null && isset($m['ids'][$this->focus]))) {
            return null;
        }
        if ($m['area'] !== null) {
            [$x0, $y0, $x1, $y1] = $m['area'];
            foreach ($this->memoPoints as [$x, $y]) {
                if ($x >= ($x0 - 2) && $x <= ($x1 + 2) && $y >= ($y0 - 2) && $y <= ($y1 + 2)) {
                    return null;
                }
            }
        }
        foreach ($m['states'] as [$state, $was]) {
            if (self::stateSeen($state) !== $was) {
                return null;
            }
        }
        foreach ($m['adds'] as $prop => [$list, $added]) { // what its build registered, again
            if ($list) {
                array_push($this->$prop, ...$added);
            } else {
                foreach ($added as $k => $v) {
                    $this->$prop[$k] = $v;
                }
            } // not +=, which copies a typed property's array whole
        }
        $this->memos[$id]['frame'] = $this->frameNumber;
        $n = $m['node'];
        $n->memo = 2;
        return $n;
    }

    /** Before memo $id is built: what the runtime holds, to tell what its build changes. */
    public function memoBegin(): void
    {
        $vars = get_object_vars($this);
        unset($vars['memos'], $vars['memoMarks'], $vars['scopes'], $vars['rootScope'], $vars['reactivePoints']);
        $this->memoMarks[] = [$vars, $this->readsKeys, $this->animating, $this->wakeAt, $this->unmeasuredRect];
        $this->readsKeys = false;
        $this->animating = false;
        $this->wakeAt = null;
        $this->unmeasuredRect = false;
    }

    /**
     * After memo $id is built into $n: kept for the frames after when its build registered nothing but what can be given
     * back and asked for no frame of its own, in the first pass ($clean: nor did it change the context's state but for
     * what Context::memo gives back). Returns whether it is kept.
     */
    public function memoEnd(int $id, array $deps, array $ctx, TextStyle $style, Node $n, bool $clean): bool
    {
        [$before, $keys, $animating, $wake, $unmeasured] = array_pop($this->memoMarks);
        $asked = $this->animating || $this->wakeAt !== null;
        $readKeys = $this->readsKeys;
        $this->readsKeys = $keys || $readKeys;
        $this->animating = $animating || $this->animating;
        $this->unmeasuredRect = $unmeasured || $this->unmeasuredRect;
        $this->wakeAt = $wake === null ? $this->wakeAt : ($this->wakeAt === null ? $wake : min($wake, $this->wakeAt));
        $adds =
            $clean && !$asked && $this->pass === 0
                ? self::memoAdds($before, get_object_vars($this), [
                    'memos',
                    'memoMarks',
                    'readsKeys',
                    'animating',
                    'wakeAt',
                    'unmeasuredRect',
                    'scopes',
                    'rootScope',
                    'reactivePoints',
                    'spareRows',
                    'builtNodes',
                    'declarative',
                ]) : null;
        $n->memo = 1;
        if ($adds === null) {
            if (
                ($old = $this->memos[$id]['node'] ?? null) !== null
                && $old !== $n
                && $old->placed === $this->frameNumber
            ) {
                self::detach($old, -1);
            }
            unset($this->memos[$id]);
            return false;
        }
        $old = $this->memos[$id] ?? null;
        if ($old !== null && $old['node'] !== $n && $old['node']->placed === $this->frameNumber) {
            self::detach($old['node'], -1); // placed in a pass before this one, which detach() passed over
        }
        $this->memos[$id] = [
            'deps' => $deps,
            'ctx' => $ctx,
            'style' => $style,
            'node' => $n,
            'adds' => $adds,
            'ids' => $old['ids'] ?? [],
            'area' => $old['area'] ?? null,
            'states' => [],
            'frame' => $this->frameNumber,
            'keys' => $readKeys,
        ];
        return true;
    }

    /**
     * Reactive subtree cache lookup for Computed: reuses the retained Node
     * subtree when its reactive Scope is clean, $deps (its scope's version,
     * and a stack's value: ViewKey) are as they were, and no targeted input
     * event reached an interactive node inside it. @internal Context::reactiveMemo
     */
    public function reactiveMemoHit(
        int $id,
        array $deps,
        array $ctx,
        TextStyle $style,
        bool $inert = false,
    ): ?Node {
        $m = $this->memos[$id] ?? null;
        if (
            $m === null
            || $m['deps'] !== $deps
            || $m['ctx'] !== $ctx
            || $m['style'] != $style
            || $m['area'] === null && $m['ids'] === []
        ) {
            return null;
        }
        if ($this->memoKeyed && ($m['keys'] || $this->focus !== null && isset($m['ids'][$this->focus]))) {
            return null;
        }
        $sameFrame = $m['frame'] === $this->frameNumber;
        if ($m['interactive'] ?? true) {
            $passive = $this->tapNeutral && ($this->scopes[$id]->tapOnly ?? false)
                && !($m['scrollInput'] ?? true) && $this->activated === null && $this->clicks === [];
            // A tap can push on a later pass of this very frame. Rows already
            // placed on the outgoing page no longer take input. Still refresh
            // the control whose focus Router::show cleared during this build.
            if (
                ($this->pass !== 0 && !($inert && $sameFrame))
                || ($inert && ($old = $this->memoSeen[0][0] ?? null) !== null && isset($m['ids'][$old]))
                || $this->reactiveStale
                || !$passive && $this->reactiveTouched !== [] && $this->touchedByFocus($id, $m['ids'])
            ) {
                return null;
            }
            if (!$passive && $m['area'] !== null) {
                [$x0, $y0, $x1, $y1] = $m['area'];
                // Scroll containers, editors and custom handlers still receive
                // the origin. With a live pointer keep the usual hover rules.
                $points = !$this->input->mouseInside && ($m['scrollInput'] ?? true)
                    ? $this->memoPoints : $this->reactivePoints;
                foreach ($points as [$x, $y]) {
                    if ($x >= ($x0 - 2) && $x <= ($x1 + 2) && $y >= ($y0 - 2) && $y <= ($y1 + 2)) {
                        return null;
                    }
                }
            }
        }
        foreach ($m['states'] as [$state, $was]) {
            if (self::stateSeen($state) !== $was) {
                return null;
            }
        }
        foreach ($m['adds'] as $prop => [$list, $added]) {
            if ($list) {
                if (!$sameFrame || in_array($prop, ['kept', 'routers', 'uses', 'actions'], true)) {
                    array_push($this->$prop, ...$added);
                }
            } elseif (!$sameFrame) {
                foreach ($added as $k => $v) {
                    $this->$prop[$k] = $v;
                }
            }
        }
        if (isset($this->scopes[$id])) {
            $this->scopes[$id]->setParent(Reactive\Observer::current());
        }
        $this->memos[$id]['frame'] = $this->frameNumber;
        $n = $m['node'];
        $n->memo = 2;
        return $n;
    }

    /** Stores the retained Node subtree built by a reactive Computed scope. */
    public function reactiveMemoEnd(int $id, array $deps, array $ctx, TextStyle $style, Node $n, bool $clean): bool
    {
        [$before, $keys, $animating, $wake, $unmeasured] = array_pop($this->memoMarks);
        $asked = $this->animating || $this->wakeAt !== null || $this->unmeasuredRect
            || count($this->geometryReaders) !== count($before['geometryReaders']);
        $readKeys = $this->readsKeys;
        $this->readsKeys = $keys || $readKeys;
        $this->animating = $animating || $this->animating;
        $this->unmeasuredRect = $unmeasured || $this->unmeasuredRect;
        $this->wakeAt = $wake === null ? $this->wakeAt : ($this->wakeAt === null ? $wake : min($wake, $this->wakeAt));
        $adds = $clean && !$asked && !$this->consumed
            ? self::memoAdds($before, get_object_vars($this), [
                'memos',
                'memoMarks',
                'readsKeys',
                'animating',
                'wakeAt',
                'unmeasuredRect',
                'scopes',
                'rootScope',
                'reactivePoints',
                'spareRows',
                'builtNodes',
                'declarative',
            ])
            : null;
        $n->memo = 1;
        if ($adds === null) {
            if (
                ($old = $this->memos[$id]['node'] ?? null) !== null
                && $old !== $n
                && $old->placed === $this->frameNumber
            ) {
                self::detach($old, -1);
            }
            unset($this->memos[$id]);
            return false;
        }
        $old = $this->memos[$id] ?? null;
        if ($old !== null && $old['node'] !== $n && $old['node']->placed === $this->frameNumber) {
            self::detach($old['node'], -1);
        }
        $interactive =
            isset($adds['clickable'])
            || isset($adds['focusables'])
            || isset($adds['scrolls'])
            || isset($adds['listRows'])
            || isset($adds['tips'])
            || isset($adds['sliders'])
            || isset($adds['steppers'])
            || isset($adds['fields'])
            || isset($adds['draggables'])
            || isset($adds['toggles']);
        $this->memos[$id] = [
            'deps' => $deps,
            'ctx' => $ctx,
            'style' => $style,
            'node' => $n,
            'adds' => $adds,
            'ids' => $old['ids'] ?? [],
            'area' => $old['area'] ?? null,
            'states' => [],
            'frame' => $this->frameNumber,
            'keys' => $readKeys,
            'interactive' => $interactive,
        ];
        return true;
    }

    /**
     * What a build added to an object's state, from its properties before and after it: by array, its entries added
     * (appended to a list), or null when it changed anything else (a value, an entry it had), but for those $skip names.
     * @return ?array<string, array{0: bool, 1: array}>
     */
    public static function memoAdds(array $before, array $after, array $skip): ?array
    {
        $skipMap = array_flip($skip);
        $adds = [];
        foreach ($after as $prop => $v) {
            if (isset($skipMap[$prop])) {
                continue;
            }
            $b = $before[$prop] ?? null;
            if ($v === $b) {
                continue;
            }
            if (!is_array($v) || !is_array($b) || ($lenB = count($b)) > count($v)) {
                return null;
            }
            if (array_is_list($b) && array_is_list($v)) {
                if ($lenB > 0 && array_slice($v, 0, $lenB) !== $b) {
                    return null;
                }
                $adds[$prop] = [true, array_slice($v, $lenB)];
                continue;
            }
            if ($lenB > 0 && array_slice($v, 0, $lenB, true) !== $b) {
                $added = array_diff_key($v, $b);
                if (($lenB + count($added)) !== count($v) || array_intersect_key($v, $b) !== $b) {
                    return null;
                }
                $adds[$prop] = [false, $added];
                continue;
            }
            $adds[$prop] = [false, array_slice($v, $lenB, null, true)];
        }
        return $adds;
    }

    /** Record membership, controls and visible area. A moved replay (null) only needs the new area. */
    private function memoRecorded(Node $n, ?int $from): void
    {
        if (!isset($this->memos[$n->id])) {
            return;
        }
        $m = &$this->memos[$n->id];
        $ids = [];
        $x0 = $y0 = INF;
        $x1 = $y1 = -INF;
        $states = [];
        $hasInput = false;
        $members = $from === null ? $m['ids'] : array_slice($this->order, $from, null, true);
        foreach ($members as $id => $_) {
            $v = $this->visible[$id];
            if ($v[2] > 0 && $v[3] > 0) {
                $x0 = min($x0, $v[0]);
                $y0 = min($y0, $v[1]);
                $x1 = max($x1, $v[0] + $v[2]);
                $y1 = max($y1, $v[1] + $v[3]);
            }
            if ($from === null) {
                continue;
            }
            $ids[$id] = true;
            // Later passes inherit earlier click registrations. They aren't
            // in the build delta but must be replayed on the next frame.
            if ($this->pass > 0 && isset($this->clickable[$id])) {
                $m['adds']['clickable'] ??= [false, []];
                $m['adds']['clickable'][1][$id] = true;
            }
            $hasInput = $hasInput || isset($this->inputs[$id]);
            if (isset($this->scrolls[$id])) {
                $states[] = $this->scrolls[$id];
            }
            if (isset($this->fields[$id])) {
                $states[] = $this->fields[$id][0];
            }
            if (isset($this->areas[$id])) {
                $states[] = $this->areas[$id];
            }
            if (
                !($m['interactive'] ?? false)
                && (
                    isset($this->clickable[$id])
                    || isset($this->draggables[$id])
                    || isset($this->menuNodes[$id])
                    || isset($this->lists[$id])
                    || isset($this->listRows[$id])
                    || isset($this->scrolls[$id])
                    || isset($this->fields[$id])
                    || isset($this->areas[$id])
                )
            ) {
                $m['interactive'] = true;
            }
        }
        $area = $x0 === INF ? null : [$x0, $y0, $x1, $y1];
        if (
            $n->memo === 2
            && $area !== null
            && $this->memoPointer !== null
            && ($m['area'] === null || !self::inArea($m['area'], $this->memoPointer))
            && self::inArea($area, $this->memoPointer)
        ) {
            unset($this->memos[$n->id]); // it moved under the pointer as it was placed again: built again in the next frame, hovered
            $this->needsFrame = true;
            return;
        }
        $m['area'] = $area;
        if ($from === null) {
            return;
        }
        $m['ids'] = $ids;
        $m['scrollInput'] = $hasInput || $states !== [];
        $m['states'] = array_map(fn(object $s): array => [$s, self::stateSeen($s)], $states);
        $m['frame'] = $this->frameNumber;
        unset($m);
    }

    private static function inArea(array $a, array $p): bool
    {
        return $p[0] >= ($a[0] - 2) && $p[0] <= ($a[2] + 2) && $p[1] >= ($a[1] - 2) && $p[1] <= ($a[3] + 2);
    }

    /** How a state inside a memo is: what of it the build and the layout read. */
    private static function stateSeen(object $s): array
    {
        return match (true) {
            $s instanceof ListState => [$s->offset, $s->row, $s->first, $s->x, $s->lag, $s->count, $s->aligning],
            $s instanceof ScrollState => [$s->x, $s->y],
            default => [
                $s->text ?? null,
                $s->cursor ?? null,
                $s->anchor ?? null,
                $s->marked ?? null,
                $s->submitted ?? false,
                $s->scrollY ?? null,
            ],
        };
    }

    /** Whether a node recorded inside the memo being recorded changes the runtime's state in place (a pose, a drag, a dialog…): it is not recorded from what it added. */
    private bool $recordTaint = false;

    /** Before memo node $n is recorded: what the runtime holds, to tell what its record adds. @return array{0: array, 1: bool} */
    private function memoRecordBegin(): array
    {
        $vars = get_object_vars($this);
        unset(
            $vars['memos'],
            $vars['memoMarks'],
            $vars['scopes'],
            $vars['rootScope'],
            $vars['reactivePoints'],
            $vars['recordTaint'],
        );
        $mark = [$vars, $this->recordTaint];
        $this->recordTaint = false;
        return $mark;
    }

    /**
     * After memo node $n is recorded with $args (its place, the clip, the transform around it, the focus): what the record
     * added, kept to be given again while it is placed and recorded with the same, unless it changed the runtime's state
     * other than adding to it. The order of the frame's nodes, and of its paragraphs, count from where it comes.
     */
    private function memoRecordEnd(Node $n, array $args, array $mark): void
    {
        [$before, $taint] = $mark;
        $tainted = $this->recordTaint;
        $this->recordTaint = $taint || $tainted;
        if (!isset($this->memos[$n->id])) {
            return;
        }
        if ($tainted) {
            unset($this->memos[$n->id]['rec']);
            return;
        }
        $adds = [];
        $cursor = null;
        $inner = [];
        foreach (get_object_vars($this) as $prop => $v) {
            if (
                $prop === 'memos'
                || $prop === 'memoMarks'
                || $prop === 'scopes'
                || $prop === 'rootScope'
                || $prop === 'reactivePoints'
                || $prop === 'recordTaint'
            ) {
                continue;
            }
            $b = $before[$prop];
            if ($v === $b) {
                continue;
            }
            if ($prop === 'counter') {
                continue;
            }
            if ($prop === 'cursor') {
                $cursor = $v;
                continue;
            }
            if (!is_array($v) || !is_array($b) || count($v) <= count($b)) {
                unset($this->memos[$n->id]['rec']);
                return;
            } // changed, not added to
            $adds[$prop] = array_slice($v, count($b), null, !array_is_list($v)); // what came after: these arrays were empty of its ids
        }
        foreach ($this->memos[$n->id]['ids'] as $id => $_) {
            if ($id !== $n->id && isset($this->memos[$id])) {
                $inner[] = $id;
            } // memos inside it, kept with it
        }
        $this->memos[$n->id]['rec'] = [
            'args' => $args,
            'x' => $n->x,
            'y' => $n->y,
            'adds' => $adds,
            'cursor' => $cursor,
            'counter' => $before['counter'],
            'nodes' => $this->counter - $before['counter'],
            'texts' => count($before['texts']),
            'inner' => $inner,
        ];
    }

    // Everything except the three boxes is independent of the row's position.
    // Unknown registrations, transforms, editors and nested clips from scroll
    // views must take the full path. Nested areas follow their own member ids.
    private const MOVABLE_ADDS = [
        'rects' => true, 'visible' => true, 'shown' => true, 'parents' => true,
        'hitTestables' => true, 'order' => true, 'clippedBy' => true, 'clipAxes' => true,
        'focusables' => true, 'keepers' => true, 'passing' => true, 'menuNodes' => true,
    ];

    /** Replay an unchanged record, or just its registrations during a touch scroll. */
    private function memoReplay(Node $n, array $args, ?array $clip, ?Node $parent): bool
    {
        $r = $this->memos[$n->id]['rec'] ?? null;
        if ($r === null || $r['args'] !== $args) {
            return false;
        }
        $moved = $n->x !== $r['x'] || $n->y !== $r['y'];
        if ($moved || isset($r['moving'])) {
            // A held list has not moved, but its rows still have only the
            // structural record. Refresh their hit boxes as during the pan.
            $reuse = $moved ? $this->wheeled
                : $this->heldTouchScroll !== null && $parent?->id === $this->heldTouchScroll
                    && $parent->scroll instanceof ListState;
            if (
                !$this->touch || !$reuse || $this->memoPointer !== null || $this->input->mouseInside
                || $this->touchMenu !== null || $this->pass !== 0 || $clip === null
                || $r['cursor'] !== null
                || $this->uses !== [] || $this->trans !== []
            ) {
                return false;
            }
            if (!isset($r['moving'])) {
                if (array_diff_key($r['adds'], self::MOVABLE_ADDS) !== []) {
                    return false;
                }
                // Do not snapshot fresh screen-space arrays and quads on every
                // delta. Capture them once again when the row comes to rest.
                unset($r['adds']['rects'], $r['adds']['visible'], $r['adds']['shown']);
                unset($this->memos[$n->id]['paint']);
                // A retained parent owns the whole move. Its children may
                // later be reused on their own, but never at the old clip.
                foreach ($r['inner'] as $id) {
                    unset($this->memos[$id]['rec'], $this->memos[$id]['paint']);
                }
                $r['moving'] = true;
            }
            if ($moved) {
                $r['x'] = $n->x;
                $r['y'] = $n->y;
                $this->memos[$n->id]['rec'] = $r;
                if ($this->frameCounters !== null) {
                    $this->frameCounters->movedNodes += $r['nodes'];
                }
            }
            $this->setInk($n, $clip);
            $this->memoRecorded($n, null);
        }
        $dOrder = $this->counter - $r['counter'];
        $dText = count($this->texts) - $r['texts'];
        foreach ($r['adds'] as $prop => $added) {
            if (($prop === 'order' || $prop === 'overlays') && $dOrder === 0 || $prop === 'textIndex' && $dText === 0) {
                if ($prop === 'overlays') {
                    array_push($this->overlays, ...$added);
                } else {
                    foreach ($added as $k => $v) {
                        $this->$prop[$k] = $v;
                    }
                } // where it was in the frame's order: as it was
            } elseif ($prop === 'order') {
                foreach ($added as $id => $o) {
                    $this->order[$id] = $o + $dOrder;
                }
            } elseif ($prop === 'textIndex') {
                foreach ($added as $id => $i) {
                    $this->textIndex[$id] = $i + $dText;
                }
            } elseif ($prop === 'overlays') {
                foreach ($added as $o) {
                    $o[0] += $dOrder;
                    $this->overlays[] = $o;
                }
            } elseif (array_is_list($added)) {
                array_push($this->$prop, ...$added);
            } else {
                foreach ($added as $k => $v) {
                    $this->$prop[$k] = $v;
                } // not +=, which copies a typed property's array whole
            }
        }
        $this->counter += $r['nodes'];
        if ($r['cursor'] !== null) {
            $this->cursor = $r['cursor'];
        }
        $this->memos[$n->id]['frame'] = $this->frameNumber;
        foreach ($r['inner'] as $id) {
            if (isset($this->memos[$id])) {
                $this->memos[$id]['frame'] = $this->frameNumber;
                if ($moved) {
                    $this->memoRecorded($this->memos[$id]['node'], null);
                }
            }
        }
        return true;
    }

    /**
     * What memo node $n is painted with, to be painted again as it was: its place, the clip, the opacity, the theme;
     * null when it is not kept (recorded otherwise than as it was kept, holding the focus, or drawn through a transform or a mask).
     */
    public function memoPaintArgs(Node $n, DisplayList $list, Theme $t): ?array
    {
        $m = $this->memos[$n->id] ?? null;
        if (
            $m === null
            || !isset($m['rec']) || isset($m['rec']['moving'])
            || $this->focus !== null && isset($m['ids'][$this->focus])
            || $list->world()->set
            || $list->mask() !== null
        ) {
            return null;
        }
        return [$n->x, $n->y, $n->w, $n->h, $list->clip(), $list->opacity(), $t];
    }

    /** Paints memo node $n, placed again, as it was painted with $args: whether it was (what it drew from the atlases is there as it was). */
    public function memoRepaint(Node $n, array $args, DisplayList $list, TextPainter $text): bool
    {
        $p = $this->memos[$n->id]['paint'] ?? null;
        if ($p === null || $p['args'] !== $args || !$text->drawnAgain($p['drawn'])) {
            return false;
        }
        $before = $list->n;
        $list->copyIn($p['quads']);
        if ($this->frameCounters !== null) {
            $this->frameCounters->quadsReplayed += $list->n - $before;
        }
        return true;
    }

    /** Before memo node $n is painted: where the display list and the painter are, to tell what painting it drew. @return array{0: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: array{0: ?float, 1: ?float}, 7: bool} */
    public function memoPaintBegin(DisplayList $list, TextPainter $text): array
    {
        return [
            $list->n,
            $list->throughs + $list->transforms,
            self::specials($list),
            $text->drawnMark(),
            $this->places(),
            $this->frameAsks,
            [$this->wakeAt, $this->repaintAt],
            $this->needsFrame,
        ];
    }

    /** After memo node $n is painted with $args: its quads kept, when they drew through nothing else, asked for no frame, and drew nothing the window places. */
    public function memoPaintEnd(Node $n, array $args, array $mark, DisplayList $list, TextPainter $text): void
    {
        unset($this->memos[$n->id]['paint']);
        if (
            !isset($this->memos[$n->id])
            || ($list->throughs + $list->transforms) !== $mark[1] // drawn through a map or a mask, whose entry is this frame's
            || !$this->memoPaintWhole($mark, $list, $text)
        ) {
            return;
        }
        $this->memos[$n->id]['paint'] = [
            'args' => $args,
            'quads' => $list->copyOut($mark[0], $list->n),
            'drawn' => $text->drawnSince($mark[3]),
        ];
    }

    /** The window scrolls lists by whole pixels, as Android's does: their rows are drawn again from tapes. By parts of one, each move would take a new tape. @internal */
    public bool $wholePixels = false;

    /** The tape of memo node $n, which its list scrolls: null for one to be made, false for a row to be painted as any other. */
    public function memoTape(Node $n, DisplayList $list): RowTape|false|null
    {
        $m = $this->memos[$n->id] ?? null;
        if (
            !$this->wholePixels || !isset($m['rec']['moving'])
            || $this->focus !== null && isset($m['ids'][$this->focus])
            || $list->noTapes || !$list->cull || $list->pixels <= 0 || $list->outOfClip($n->ink)
            || $list->world()->set || $list->mask() !== null
        ) {
            return false;
        }
        return $m['tape'] ?? null;
    }

    /** After memo node $n is painted in the clip $open, which cuts nothing of it above or below: kept as a tape when it can be, and cut by the view. */
    public function memoTapeEnd(Node $n, array $open, int $map, array $mark, DisplayList $list, TextPainter $text, Theme $t): void
    {
        $from = $mark[0];
        $tape = $this->memoPaintWhole($mark, $list, $text)
            ? RowTape::of($n, $from, $map, $open, $text->drawnSince($mark[3]), $list, $t)
            : null;
        if (!$text instanceof Text || !$text->repaint) { // else the atlas started over: what it drew is gone, not the row's fault
            $this->memos[$n->id]['tape'] = $tape ?? false;
        }
        if ($tape !== null) {
            $list->rewind($from, $map);
            if ($tape->draw($n, $list, $text, $t)) {
                return;
            }
            throw new \LogicException('a row that cannot be drawn where it was painted');
        }
        $list->cut($from);
    }

    /** Whether what was painted since $mark (memoPaintBegin) is all in the list: it asked for no frame, and drew nothing the window places or the renderer reads apart. */
    private function memoPaintWhole(array $mark, DisplayList $list, TextPainter $text): bool
    {
        [, , $specials, , $places, $asks, $wake, $needs] = $mark;
        return self::specials($list) === $specials
            && $this->places() === $places
            && $this->frameAsks === $asks
            && [$this->wakeAt, $this->repaintAt] === $wake
            && !($this->needsFrame && !$needs)
            && !($text instanceof Text && $text->repaint);
    }

    /** The quads of the list the renderer reads apart (glass, holes, wide colors, shaders), which it counts by their index. */
    private static function specials(DisplayList $list): int
    {
        return count($list->glass) + count($list->holes) + count($list->wide) + count($list->shaderRuns);
    }

    /** The places of native views and of what is painted under the materials, which the window reads. */
    private function places(): int
    {
        return (
            count($this->webPlaces)
            + count($this->videoPlaces)
            + count($this->materialPlaces)
            + count($this->underPaints)
        );
    }

    /** What memo $id's build added to the context's state (Context::memo), given back as it is placed again. @return array<string, array{0: bool, 1: array}> */
    public function memoContextAdds(int $id): array
    {
        return $this->memos[$id]['ctxAdds'] ?? [];
    }

    /** @param array<string, array{0: bool, 1: array}> $adds */
    public function memoKeepContext(int $id, array $adds): void
    {
        $this->memos[$id]['ctxAdds'] = $adds;
    }

    /** Forgets memo $id: built again (its node placed at another size, say). */
    public function memoForget(int $id): void
    {
        unset($this->memos[$id]);
    }

    // Budget one standard Zend heap chunk per window across all previous
    // pages. Builder growth is an estimate, not a limit on native resources.
    private const HISTORY_DESCRIPTION_BYTES = 2 * 1024 * 1024;

    /** @internal Remember the shape on first mount. Only a scroll without activation may rebind it. */
    public function canPrepareRow(int $list, int $id): bool
    {
        return $this->touch && (!$this->wheeled || $this->movedTouchScroll === $list)
            && ($this->heldTouchScroll === null || $this->heldTouchScroll === $list)
            && $this->pass === 0 && $this->allowsLazyReuse && !$this->input->mouseInside
            && $this->touchMenu === null && $this->activated === null && $this->clicks === []
            && $this->uses === [] && $this->trans === [] && !$this->inspector?->open
            && !isset($this->rects[$id]) && !isset($this->memos[$id]);
    }

    /** @internal Store only the description's static part after the row was successfully memoized. */
    public function keepRowShape(int $id, array $shape): void
    {
        $this->memos[$id]['rowShape'] = $shape;
    }

    /** @internal The memo context includes the list instance, theme, environment, scale and window size. */
    public function takeRow(array $shape, array $ctx, TextStyle $style): ?array
    {
        if (!$this->touchMode || !$this->wheeled && $this->heldTouchScroll === null) {
            return null;
        }
        foreach ($this->spareRows as $i => $row) {
            if ($row['shape'] === $shape && $row['ctx'] === $ctx && $row['style'] == $style
                && $row['node']->context === null) {
                unset($this->spareRows[$i]);
                return $row;
            }
        }
        return null;
    }

    /** Lets the memos no frame placed go, after the frame is recorded. */
    private function memoSweep(): void
    {
        foreach ($this->memos as $id => $m) {
            if ($m['frame'] < $this->frameNumber) {
                // Only offer simple rows to a later frame, after Runtime::detach.
                if (
                    $this->wheeled && isset($m['rowShape'], $m['rec'])
                    && array_diff_key($m['rec']['adds'], self::MOVABLE_ADDS) === []
                    && $m['rec']['inner'] === [] && $m['states'] === [] && ($this->scopes[$id]->tapOnly ?? false)
                    && array_diff_key($m['adds'], ['given' => true, 'clickable' => true]) === []
                    && array_diff_key($m['ctxAdds'], ['@bars' => true]) === []
                    && !isset($this->rects[$id]) && $this->uses === [] && $this->trans === []
                    && $m['rec']['nodes'] <= Declarative\RowTemplate::MAX_NODES
                    && \MyPHP\App::memoryPressure() === \MyPHP\MemoryPressure::Normal
                ) {
                    if (count($this->spareRows) >= self::SPARE_ROWS) {
                        array_shift($this->spareRows);
                    }
                    $this->spareRows[] = [
                        'shape' => $m['rowShape'], 'ctx' => $m['ctx'], 'style' => $m['style'],
                        'node' => $m['node'], 'adds' => $m['adds'], 'count' => $m['rec']['nodes'],
                    ];
                }
                unset($this->memos[$id]);
            }
        }
        // A slide back can reuse a lazy description, never the old nodes,
        // hit targets or tasks. Discard it once the page is no longer next.
        $remaining = self::HISTORY_DESCRIPTION_BYTES;
        foreach ($this->scopes as $id => $scope) {
            if (isset($this->rects[$id]) || isset($this->memos[$id])) {
                continue;
            }
            if ($scope->lazyBody !== null && !$scope->dirty
                && $this->keptAlive($id, previous: true)
                && $scope->lazyBody[0]->get() !== null
                && $scope->lazyBody[4] > 0 && $scope->lazyBody[4] <= $remaining
                && \MyPHP\App::memoryPressure() === \MyPHP\MemoryPressure::Normal) {
                $remaining -= $scope->lazyBody[4];
                $scope->park();
            } else {
                unset($this->scopes[$id]);
            }
        }
        $this->noteBuilt();
    }
}
