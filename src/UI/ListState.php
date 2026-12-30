<?php

declare(strict_types=1);

namespace MyPHP\UI;

use Closure;
use WeakReference;

/**
 * A virtualized list's place among its rows, kept by the app: the anchor
 * row at the top of the view and how far the view's top is below the
 * anchor's top. Heights of rows seen so far are remembered; the rest are
 * taken as their average, so a million rows scroll by estimate until they
 * are measured. Only the rows in view (plus a margin) are built.
 *
 * With $selected set (-1 for none), a click chooses a row, and Up, Down,
 * Home and End move the choice while the list has the keyboard focus;
 * changed() reports a new choice and submitted() a double click or Enter.
 */
final class ListState implements Scrollable
{
    use ListStateCells;
    use PullToRefresh;

    public int $row = 0;
    public float $offset = 0;
    /** @var array<int, float> the measured heights that differ from the first one measured ($default), by row: a list of rows all one height stores none; forgetHeights() clears them */
    private array $heights = [];
    /** The first height measured, the height of every measured row not in $heights; the rows measured, a bit each (a million rows: 125 KB). */
    private ?float $default = null;
    private string $known = '';
    private int $measuredCount = 0;
    /** Average of measured heights, the estimate for the rest. */
    public float $estimate = 40;
    /** Set by Context::list and Layout each frame. */
    public int $count = 0;
    public int $first = 0;
    /** Exclusive end of the last contiguous build, excluding a pinned header or focus row. @internal */
    public int $builtEnd = 0;
    /** The gap between rows, which Layout sets from the list's. @internal */
    public float $rowGap = 0.0;
    /** The row holding the keyboard focus, which the list keeps building out of view. @internal */
    public ?int $focusRow = null;
    public float $viewport = 0;
    public float $gap = 0;
    /** How far rows wider than the list (Node::rowWidth) are scrolled sideways, how far they can go and the list's width: Layout sets the last two. */
    public float $x = 0, $maxX = 0, $viewportW = 0;
    /** Glides a list following its end there as rows come, as $followAnimation says, rather than show it at once: what is added comes up from below; none shows it at once. And how far below its place the end shows on the way. */
    public ?Animation $followAnimation = null;
    /** Rounds a table's chosen and hovered rows at the theme's radius. */
    public bool $roundRows = false;
    /** Gives a table's header a context menu, built as Node::contextMenu's: fn(Menu $m, int $col), $col the column clicked in the columns given, -1 past them. */
    public ?Closure $headerMenu = null;
    public float $lag = 0.0;
    /** Whether the end glides as it moves down (a FollowAnimation, motion allowed), and that it moved last frame; the first row Layout showed and where its top was, without the lag. @internal */
    public bool $glides = false, $grew = false;
    public int $shownRow = -1;
    public float $shownTop = 0.0;
    /** Rows went since last frame: the glide does not follow the end up, the rows showing in place. @internal */
    public bool $went = false;
    /** The chosen row, -1 for none; null leaves rows unchosen by clicks and keys. */
    public ?int $selected = null;
    /** Set, lets the user choose several rows, held by their keys: a click chooses one, Cmd-click adds or takes out, Shift-click and Shift with the keys extend, Cmd+A chooses all; $selected is then the row the keys move from. A right-click on a row not chosen chooses it before its context menu opens, as Finder does, so that the menu acts on it ($menuKeepsSelection keeps the choice). */
    public ?Selection $selection = null;
    /** Set, lets the user drag rows to another place: called with the rows dragged (those chosen, when the row dragged is one, else that row), in order, and the row they go before (the count for the end); move them there. The list shows where they would go and scrolls near its edges. */
    public ?Closure $reorder = null;
    /** The rows being dragged: rows, row (the one pressed), ox, oy (the press in it), dist (how far the pointer went), far (past 4 points: a drag, not a click). */
    public ?array $drag = null;
    /** An identity for row $i (Closure(int): int|string), for the selection to follow its items as rows come, go and move; the index without one. */
    public ?Closure $key = null;
    /** @internal That the app asked the list to scroll (scrollTo, scrollToOffset, scrollIntoView, scrollToEnd): a mouse wheel's notches on their way stop there (Runtime::glideWheels, the reference implementation's 9fd99c0). */
    public bool $scrolled = false;
    /** Keeps a list with a $key where it is scrolled as its rows move, rather than with the item at its top: for rows sorted again as they change, as a process monitor's, which the list would otherwise scroll along with the item at its top. The choice and the row Shift chooses from still follow their items. */
    public bool $keepOffset = false;
    /** A list showing its end keeps showing it as rows are appended (a chat, a log), until the user scrolls up. */
    public bool $followEnd = false;
    /** Set by Layout each frame: the last row's bottom is in view. */
    public bool $atEnd = false;
    /** The first and the last row the last frame showed, the last below the first for none; whether the view read them (visible(), atEnd()). */
    private int $visibleFirst = 0, $visibleLast = -1;
    private bool $read = false;
    private bool $didChange = false;
    /** How many times the choice changed, and how many of those the list built last saw: changed() of its node reports the others (Context::list). */
    private int $changes = 0, $changesBuilt = 0;
    /** The text of row $i (Closure(int): string, the reference implementation's Label): typing the first letters of a row's text while the list has the keyboard focus chooses it, and assistive technology reads it as the row's name. */
    public ?Closure $label = null;
    /** Whether row $i heads a section (Closure(int): bool, the reference implementation's Header): the header of the section at the top of the list stays there while the rows of its section scroll under it, until the next header pushes it away. Give headers a background. Headers are not chosen. */
    public ?Closure $header = null;
    /** What was typed to go to a row by its label, and when, in seconds. */
    public string $typed = '';
    public float $typedAt = 0.0;
    /** That an editable text (Context::editableText) was built in a row the last frame: Enter on the chosen row then edits it rather than submits; and that Enter or F2 asked the chosen row's to edit. @internal */
    public bool $editables = false, $editAsked = false;
    /** For a table: the order and the widths the user gave its columns by dragging their headers. */
    public TableLayout $columns;
    /** For a table: the column the rows are sorted by, chosen by a click on a sortable column's header, which reverses it on a second; null for none. The app sorts its rows by it. With $sortBy, the first of those. */
    public ?SortOrder $sort = null;
    /**
     * For a table, null or the columns the rows are sorted by, first to
     * last: a Cmd-click or a Shift-click on a sortable
     * column's header adds it after the others, a second makes it
     * descending, a third takes it out; a click sorts by it alone. A click
     * gives a new list, so one the app kept stays as it was.
     * @var ?list<SortOrder>
     */
    public ?array $sortBy = null;
    private bool $didSort = false;

    public function __construct()
    {
        $this->columns = new TableLayout();
        $this->cells = new ColumnRange();
    }

    // Only used for focus during this pass. History can keep the state
    // without retaining a detached list, its siblings or its build context.
    private ?WeakReference $owner = null;
    private ?WeakReference $ownerContext = null;
    private int $ownerPass = -1;

    /** Notes the list Context::list builds with this state in this pass of $c. @internal */
    public function own(Context $c, Node $n): void
    {
        if ($this->current($c) !== null) {
            throw new \LogicException('a ListState shown by two lists'); // the place, the heights and the choice are one list's
        }
        $this->owner = WeakReference::create($n);
        $this->ownerContext = WeakReference::create($c);
        $this->ownerPass = $c->runtime === null ? -1 : ($c->runtime->frameNumber * 8) + $c->runtime->pass;
    }

    /** The list built with this state in the current pass of $c, or null: one hidden, or not built yet, is none. */
    private function current(Context $c): ?Node
    {
        $rt = $c->runtime;
        return $rt !== null && $this->ownerPass === (($rt->frameNumber * 8) + $rt->pass) && $this->ownerContext?->get() === $c
            ? $this->owner?->get()
            : null;
    }

    /** Whether the list, table or outline using this state has the keyboard focus; false when it was not built in the current pass of $c, as when hidden. Call it after building the list, or while building its rows. */
    public function focused(Context $c): bool
    {
        $n = $this->current($c);
        return $n !== null && $c->focused($n);
    }

    /** Whether the list or one inside it has the keyboard focus, as focused(): row builders can ask it before the list returns. */
    public function focusWithin(Context $c): bool
    {
        $n = $this->current($c);
        return $n !== null && $c->focusWithin($n);
    }

    /** Gives the list the keyboard focus, and reports whether it was built in the current pass of $c: a focus asked for can wait while the list is hidden. */
    public function focus(Context $c): bool
    {
        $n = $this->current($c);
        if ($n === null) {
            return false;
        }
        $c->runtime->focusOn($n->id);
        return true;
    }

    /** Whether $key with $mods was pressed while the list or one inside it had the focus; a list not built in the current pass of $c takes none. */
    public function shortcut(Context $c, int|string $key, int $mods = 0): bool
    {
        $n = $this->current($c);
        return $n !== null && $c->focusWithin($n) && $c->shortcut($key, $mods);
    }

    /** Whether a table's sort changed since last asked. */
    public function sortChanged(): bool
    {
        $s = $this->didSort;
        $this->didSort = false;
        return $s;
    }

    /** The sort after a click on the header of column $id, a Cmd- or Shift-click when $add. @internal */
    public function sortClicked(string $id, bool $add): void
    {
        if ($this->sortBy === null) {
            $this->sort = new SortOrder(
                $id,
                $this->sort !== null && $this->sort->column === $id && !$this->sort->descending,
            );
        } else {
            $by = $this->sortBy;
            $i = array_find_key($by, static fn(SortOrder $o): bool => $o->column === $id);
            if (!$add) {
                $by = [new SortOrder($id, $i === 0 && !$by[0]->descending)];
            } elseif ($i === null) {
                $by[] = new SortOrder($id);
            } elseif (!$by[$i]->descending) {
                $by[$i] = new SortOrder($id, true);
            } else {
                array_splice($by, $i, 1);
            }
            $this->sortBy = $by;
            $this->syncSort();
        }
        $this->didSort = true;
    }

    /** Keeps $sort, with $sortBy, the first column $sortBy sorts by, or null when it sorts by none. @internal */
    public function syncSort(): void
    {
        if ($this->sortBy !== null) {
            $this->sort = $this->sortBy[0] ?? null;
        }
    }

    /** The place of column $id among those the rows are sorted by, from 0, and whether descending; null when they are not sorted by it. @return ?array{0: int, 1: bool} */
    public function sortPlace(string $id): ?array
    {
        foreach ($this->sortBy ?? ($this->sort !== null ? [$this->sort] : []) as $i => $o) {
            if ($o->column === $id) {
                return [$i, $o->descending];
            }
        }
        return null;
    }

    /** Gives column $col the width $w the user chose, within its bounds. @internal */
    public function setWidth(TableColumn $col, float $w): void
    {
        $this->columns->widths[$col->id()] = $col->clampWidth($w);
    }

    private bool $didSubmit = false;
    private ?int $target = null;
    /** A row to show aligned (Node::CENTER or END) once Layout has measured it: [row, align], or null. @internal */
    public ?array $aligning = null;

    /** How far from where it was a list looks for an item's key when its rows changed. */
    private const SEARCH = 1000;

    /** The key of the anchor row last frame, and the row chosen then with its key: rows coming or going above them move them with their items (the reference implementation's anchorKey, selRow, selKey). */
    private int|string|null $anchorKey = null;
    private int $anchorRow = 0;
    private int $selRow = -1;
    private int|string|null $selKey = null;

    /**
     * Follows what changed since the last frame, with $key:
     * rows came or went above the anchor, which moves with its item, as
     * the heights known do; the chosen row follows its item, and is gone
     * with it. The app choosing another row is not rows moving: with a
     * selection, the choice follows its item only while the selection
     * still holds it, as one the app took out of it, choosing others, may
     * land on the row the item had (a pasted file sorted there, an item
     * renamed in its place).
     */
    public function sync(int $count): void
    {
        if ($this->key === null || $count === 0) {
            return;
        }
        if (
            $this->anchorKey !== null
            && ($j = $this->find($this->anchorKey, $this->anchorRow, $count)) !== null
            && $j !== $this->anchorRow
        ) {
            // Rows came or went above it: the heights known move with the rows around it, and the place with its item, by as much as the wheel or the app moved it since.
            $this->shiftHeights($j - $this->anchorRow);
            $this->row = max(0, min($count - 1, $this->row + $j - $this->anchorRow));
        }
        if (
            $this->selected !== null
            && $this->selected === $this->selRow
            && $this->selKey !== null
            && ($this->selection === null || $this->selection->has($this->selKey))
        ) {
            $this->selected = $this->selRow = $this->find($this->selKey, $this->selected, $count) ?? -1;
        }
    }

    /** Notes the anchor and the choice of this frame, by their keys, for the next sync(). */
    public function remember(): void
    {
        $this->anchorRow = $this->row;
        $this->anchorKey =
            $this->key !== null && !$this->keepOffset && $this->row < $this->count ? $this->keyOf($this->row) : null;
        $this->selRow = $this->selected ?? -1;
        $this->selKey =
            $this->key !== null && $this->selRow >= 0 && $this->selRow < $this->count
                ? $this->keyOf($this->selRow)
                : null;
    }

    /** Keep the measured top row across frames, not the row estimated before layout.
     * Called once after wrapping and alignment; changing the anchor during layout would
     * make a second arrangement count the preceding rows twice. @internal */
    public function rememberTop(): void
    {
        if ($this->visibleLast < $this->visibleFirst || $this->row !== $this->first) {
            return;
        }
        while ($this->row < $this->visibleFirst) {
            $this->offset -= $this->step($this->row);
            $this->row++;
        }
        if ($this->anchorRow !== $this->row) {
            $this->remember();
        }
    }

    /** The row whose key is $k, looking around row $near. */
    private function find(int|string $k, int $near, int $count): ?int
    {
        for ($d = 0; $d <= self::SEARCH; $d++) {
            [$lo, $hi] = [$near - $d, $near + $d];
            if ($lo < 0 && $hi >= $count) {
                break;
            }
            if ($lo >= 0 && $lo < $count && $this->keyOf($lo) === $k) {
                return $lo;
            }
            if ($d > 0 && $hi >= 0 && $hi < $count && $this->keyOf($hi) === $k) {
                return $hi;
            }
        }
        return null;
    }

    /** Moves the heights known by $d rows, as $d rows came above them (or went, below 0). */
    private function shiftHeights(int $d): void
    {
        $heights = [];
        foreach ($this->heights as $row => $h) {
            if (($row + $d) >= 0) {
                $heights[$row + $d] = $h;
            }
        }
        $this->heights = $heights;
        $known = '';
        for ($byte = 0, $n = strlen($this->known); $byte < $n; $byte++) {
            if (($bits = ord($this->known[$byte])) === 0) {
                continue;
            }
            for ($b = 0; $b < 8; $b++) {
                if (($bits & (1 << $b)) === 0 || ($row = ($byte << 3) + $b + $d) < 0) {
                    continue;
                }
                $at = $row >> 3;
                if ($at >= strlen($known)) {
                    $known .= str_repeat("\0", $at + 1 - strlen($known));
                }
                $known[$at] = chr(ord($known[$at]) | (1 << ($row & 7)));
            }
        }
        $this->known = $known;
    }

    /** From the top of row $row to the next one's: its height and the gap between rows. */
    public function step(int $row): float
    {
        return $this->height($row) + $this->rowGap;
    }

    public function height(int $row): float
    {
        return $this->heights[$row] ?? ($this->isMeasured($row) ? $this->default : $this->estimate);
    }

    /** Row $row was laid out $h high: known from now on; the estimate for the rest is the average of what was measured. */
    public function measured(int $row, float $h): void
    {
        if (!$this->isMeasured($row)) {
            $this->estimate = (($this->estimate * $this->measuredCount) + $h) / ($this->measuredCount + 1);
            $this->measuredCount++;
            $byte = $row >> 3;
            if ($byte >= strlen($this->known)) {
                $this->known .= str_repeat("\0", $byte + 1 - strlen($this->known));
            }
            $this->known[$byte] = chr(ord($this->known[$byte]) | (1 << ($row & 7)));
        }
        $this->default ??= $h;
        if ($h === $this->default) {
            unset($this->heights[$row]);
        } else {
            $this->heights[$row] = $h;
        }
    }

    /** Forgets every height measured: the rows changed under the list (a log reopened). */
    public function forgetHeights(): void
    {
        $this->heights = [];
        $this->known = '';
        $this->default = null;
        $this->measuredCount = 0;
    }

    private function isMeasured(int $row): bool
    {
        $byte = $row >> 3;
        return $byte < strlen($this->known) && (ord($this->known[$byte]) & (1 << ($row & 7))) !== 0;
    }

    public function scrollBy(float $dy): void
    {
        if ($dy != 0) {
            $this->aligning = null;
            $this->atEnd = false;
        } // the user, or the app, took over: a list following its end follows it again once Layout finds it there
        $this->offset += $dy;
        while ($this->offset < 0 && $this->row > 0 && $this->isMeasured($this->row - 1)) {
            if ($this->key !== null && -$this->offset < $this->viewport) {
                break; // the anchor is still in view: count back with this frame's heights in Layout
            }
            $this->row--;
            $this->offset += $this->step($this->row);
        }
        // Rows above not measured yet: the place stays on the row it knows, the view's top above it, and the list builds the
        // rows there, which Layout measures and counts the place from, so that a step moves the rows by the step.
        while ($this->row < ($this->count - 1) && $this->offset >= $this->step($this->row)) {
            if ($this->key !== null && $this->row === $this->anchorRow && $this->offset < $this->viewport) {
                break; // the top row itself may have grown since its last measurement
            }
            $this->offset -= $this->step($this->row);
            $this->row++;
        }
        if ($this->row === 0 && $this->offset < 0) {
            $this->offset = 0;
        }
        // Do not leave empty room below the last row: pull back so that the
        // rows from the anchor fill the view, as far as their heights are known.
        $below = -$this->offset;
        for ($i = $this->row; $i < $this->count && $below < $this->viewport; $i++) {
            $below += $this->step($i);
        }
        if ($i === $this->count) {
            $below -= $this->rowGap;
        } // no gap after the last row
        if ($below < $this->viewport) {
            $this->scrollBack($this->viewport - $below);
        }
    }

    private function scrollBack(float $dy): void
    {
        $this->offset -= $dy;
        while ($this->offset < 0 && $this->row > 0) {
            $this->row--;
            $this->offset += $this->step($this->row);
        }
        if ($this->offset < 0) {
            $this->offset = 0;
        }
    }

    /**
     * Puts row $row at the top of the view, gliding there over the next
     * frames unless $smooth is false; with $align Node::CENTER or END, at
     * once in the middle or at the bottom of the view (the reference implementation's ScrollTo
     * and its Align), as far as the rows go.
     */
    public function scrollTo(int $row, bool $smooth = true, int $align = Node::START): void
    {
        $this->scrolled = true;
        $row = max(0, min($this->count - 1, $row));
        if ($smooth && $align === Node::START) {
            $this->target = $row;
            return;
        }
        $this->target = null;
        if ($align !== Node::END || $row !== $this->count - 1) {
            $this->atEnd = false; // an explicit jump takes precedence over following the previous frame's tail
        }
        $this->row = $row;
        $room = $this->viewport - $this->height($row);
        $this->offset = match ($align) {
            Node::CENTER => -$room / 2,
            Node::END => -$room,
            default => 0.0,
        };
        $under =
            $align === Node::START && $this->header !== null && !$this->isHeader($row) && $this->headerAbove($row) >= 0; // at the top, under its section's header, which stays there
        $this->aligning = $align === Node::START && !$under ? null : [$row, $align]; // where the estimates put it; Layout aligns it as measured
        $this->scrollBy(0);
    }

    /** Scrolls to $y points through the rows as extent() counts them: the thumb of the scroll bar dragged there. */
    public function scrollToOffset(float $y): void
    {
        $this->target = null;
        $this->aligning = null;
        $this->scrolled = true;
        $this->atEnd = false;
        $est = max(1.0, $this->estimate);
        $this->row = max(0, min($this->count - 1, (int) floor($y / $est)));
        $this->offset = $y - ($this->row * $est);
        $this->scrollBy(0);
    }

    /** Shows the end: the last rows fill the view. */
    public function scrollToEnd(): void
    {
        $this->scrollTo($this->count - 1, false, Node::END);
    }

    /**
     * The first and the last row the list showed in the last frame, the
     * last below the first when it showed none: a list
     * nearing the end of what was loaded, say, loads more. A frame that
     * changes them builds another, for what read them.
     * @return array{0: int, 1: int}
     */
    public function visible(): array
    {
        $this->read = true;
        return [$this->visibleFirst, $this->visibleLast];
    }

    /** Whether the list showed its end in the last frame, as visible() does its rows. */
    public function atEnd(): bool
    {
        $this->read = true;
        return $this->atEnd;
    }

    /** @internal Layout: the rows this frame shows; whether they changed for a view that read them. */
    public function showed(int $first, int $last): bool
    {
        $changed = [$first, $last] !== [$this->visibleFirst, $this->visibleLast];
        [$this->visibleFirst, $this->visibleLast] = [$first, $last];
        return $changed && $this->read;
    }

    /** Scrolls as little as needed to bring row $row into view. */
    public function scrollIntoView(int $row): void
    {
        $this->target = null;
        $this->scrolled = true;
        $row = max(0, min($this->count - 1, $row));
        if ($row < $this->row || $row === $this->row && $this->offset > 0) {
            $this->scrollTo($row, false); // at the top, under its section's header
            return;
        }
        if ($this->viewport > 0 && (($row - $this->row) * $this->estimate) > (50 * $this->viewport)) {
            $this->scrollTo($row, false, Node::END); // far below: do not walk every row in between
            return;
        }
        $bottom = -$this->offset; // of row $row, from the view's top
        for ($i = $this->row; $i <= $row; $i++) {
            $bottom += $this->step($i);
        }
        if ($bottom > $this->viewport) {
            $this->scrollTo($row, false, Node::END); // at the bottom, as Layout measures it
        }
    }

    /** Whether row $row heads a section ($header). */
    public function isHeader(int $row): bool
    {
        return $this->header !== null && $row >= 0 && $row < $this->count && ($this->header)($row);
    }

    /** The header at or above row $row, -1 for none. */
    public function headerAbove(int $row): int
    {
        for ($j = min($row, $this->count - 1); $j >= 0; $j--) {
            if (($this->header)($j)) {
                return $j;
            }
        }
        return -1;
    }

    /** $row, or past a header the nearest row that is not one, going $dir (1 down, -1 up), else the other way; -1 for none. */
    private function rowOff(int $row, int $dir): int
    {
        if ($this->header === null || $row < 0) {
            return $row;
        }
        foreach ([$dir, -$dir] as $d) {
            for ($j = $row; $j >= 0 && $j < $this->count; $j += $d) {
                if (!($this->header)($j)) {
                    return $j;
                }
            }
        }
        return -1;
    }

    /** Chooses row $row (clamped to the rows the list had when last built; -1 for none) and brings it into view; with a selection, alone. A header is passed over, toward where the choice moves. Rows the list was not built with yet: set $selected. */
    public function choose(int $row): void
    {
        $row = max(-1, min($this->count - 1, $row));
        $row = $this->rowOff($row, $row >= ($this->selected ?? -1) ? 1 : -1);
        if ($this->selection !== null && $row >= 0 && $this->selection->choose($row, $this->keyOf(...))) {
            $this->noteChange();
        }
        if ($row !== $this->selected) {
            $this->selected = $row;
            $this->noteChange();
        }
        if ($row >= 0) {
            $this->scrollIntoView($row);
        }
    }

    /** Chooses row $row as a click with $mods (Key::SHIFT, Key::COMMAND) does: choose() without a selection. */
    public function click(int $row, int $mods): void
    {
        if ($this->selection === null) {
            $this->choose($row);
            return;
        }
        $row = max(0, min($this->count - 1, $row));
        if ($this->selection->click($row, $mods, $this->count, $this->keyOf(...), $this->selected)) {
            $this->noteChange();
        }
        $this->scrollIntoView($row);
    }

    /** Extends the choice from the pivot to $row with Shift and the keys; choose() without a selection. */
    public function extendTo(int $row): void
    {
        if ($this->selection === null) {
            $this->choose($row);
            return;
        }
        $row = $this->rowOff(max(0, min($this->count - 1, $row)), $row >= ($this->selected ?? -1) ? 1 : -1);
        if ($row < 0) {
            return;
        }
        if ($this->selection->extend($row, $this->count, $this->keyOf(...))) {
            $this->noteChange();
        }
        $this->selected = $row;
        $this->scrollIntoView($row);
    }

    /** Chooses every row (Cmd+A), with a selection. */
    public function selectAll(): void
    {
        if ($this->selection === null) {
            return;
        }
        $changed = false;
        for ($j = 0; $j < $this->count; $j++) {
            if (!$this->isHeader($j)) {
                $changed = $this->selection->set($this->keyOf($j), true) || $changed;
            } // headers are not chosen
        }
        if ($changed) {
            $this->noteChange();
        }
    }

    /** The rows a drag from row $i moves: those chosen when it is one of them, else row $i. @return list<int> */
    public function draggedRows(int $i): array
    {
        if ($this->selection === null || !$this->chosen($i)) {
            return [$i];
        }
        $rows = [];
        for ($j = 0; $j < $this->count; $j++) {
            if ($this->chosen($j)) {
                $rows[] = $j;
            }
        }
        return $rows;
    }

    /** Whether row $row is chosen: in the selection, or the one selected. */
    public function chosen(int $row): bool
    {
        return $this->selection !== null ? $this->selection->has($this->keyOf($row)) : $row === $this->selected;
    }

    /** The key of row $row: $key's, or the index. */
    public function keyOf(int $row): int|string
    {
        return $this->key === null ? $row : ($this->key)($row);
    }

    /** The choice changed: changed() reports it, and the list's node as it is built next. */
    private function noteChange(): void
    {
        $this->didChange = true;
        $this->changes++;
    }

    /** @internal Whether the choice changed since the list was last built, which its node's changed() reports, once. */
    public function changedSinceBuilt(): bool
    {
        $c = $this->changes !== $this->changesBuilt;
        $this->changesBuilt = $this->changes;
        return $c;
    }

    /** Whether the choice changed since last asked. */
    public function changed(): bool
    {
        $c = $this->didChange;
        $this->didChange = false;
        return $c;
    }

    /** Whether a row was double-clicked or Enter pressed since last asked. */
    public function submitted(): bool
    {
        $s = $this->didSubmit;
        $this->didSubmit = false;
        return $s;
    }

    public function submit(): void
    {
        $this->didSubmit = true;
    }

    /** Scrolls rows wider than the list sideways by $dx points. */
    public function scrollByX(float $dx): void
    {
        $this->x = max(0.0, min($this->maxX, $this->x + $dx));
    }

    /** How far it is scrolled right, how far it can go and the view's width. @return array{0: float, 1: float, 2: float} */
    public function extentX(): array
    {
        return [$this->x, $this->maxX, $this->viewportW];
    }

    public function extent(): array
    {
        $content = $this->count * $this->estimate;
        return [($this->row * $this->estimate) + $this->offset, max(0.0, $content - $this->viewport), $this->viewport];
    }

    public function glide(float $dt, int $now): bool
    {
        if ($this->target === null) {
            return false;
        }
        $to = min($this->target, $this->count - 1);
        if ($this->viewport > 0 && (abs($to - $this->row) * $this->estimate) > (4 * $this->viewport)) {
            // Far away: jump to three views short of the target and glide the rest.
            $views = (int) ((3 * $this->viewport) / max(1.0, $this->estimate));
            $this->row = $to > $this->row ? $to - $views : $to + $views;
            $this->offset = 0;
        }
        $d = -$this->offset;
        for ($i = min($this->row, $to); $i < max($this->row, $to); $i++) {
            $d += $this->step($i) * ($to > $this->row ? 1 : -1);
        }
        if (abs($d) < 0.5) {
            $this->scrollTo($to, false);
            return false;
        }
        [$row, $offset] = [$this->row, $this->offset];
        $this->scrollBy($d * Glide::step($dt));
        if ($row === $this->row && $offset === $this->offset) {
            $this->target = null; // the end pulled back: as far as it goes
            return false;
        }
        return true;
    }

    public function moving(): bool
    {
        return $this->target !== null;
    }

    public function stop(): void
    {
        $this->target = null;
    }
}
