<?php

declare(strict_types=1);

namespace MyPHP\UI;

/**
 * Where a text area laid out the lines of its text, kept in the app's
 * state with Node::trackLines, for an app that paints beside them: line
 * numbers by the first row of each line where the text wraps, or marks on
 * a line. The lines are the text's, between newlines;
 * a line the area wraps takes several rows. Between a frame's build and
 * its paint they are the last frame's, at the area's last width; before
 * the area is first painted, each line is LINE_HEIGHT high, and a line it
 * has not wrapped yet (out of view) is one row.
 */
final class TextLines
{
    /** The area's text and its layout, set by trackLines. */
    public ?TextState $state = null;

    /** How many lines the text has. */
    public function count(): int
    {
        return $this->state === null ? 0 : substr_count($this->state->text, "\n") + 1;
    }

    /** The height of a line not laid out yet, as the reference implementation's: lines before the area's first layout are placed this far apart. */
    public const LINE_HEIGHT = 18.0;

    /** The top of line $i in the area's content, from the top of its first line: below the padding, before the area scrolls; before the area laid it out, LINE_HEIGHT a line. */
    public function top(int $i): float
    {
        $l = $this->state?->lastLayout();
        if ($l === null) {
            return $i * self::LINE_HEIGHT;
        }
        return $l->firstLineOf($i) * $l->lineHeight;
    }

    /** The height of the text: the top of the line after the last. */
    public function height(): float
    {
        return $this->top($this->count());
    }

    /** The line at $y in the content, as top() measures it: the first above it, the last past the end. */
    public function at(float $y): int
    {
        $l = $this->state?->lastLayout();
        if ($l === null) {
            return 0;
        }
        return $l->paragraphAt((int) floor(max($y, 0.0) / $l->lineHeight));
    }

    /** Where the rows of line $i start, in runes from the start of the line: [0] for a line on one row. @return list<int> */
    public function rows(int $i): array
    {
        $l = $this->state?->lastLayout();
        if ($l === null || $i < 0 || $i >= $this->count()) {
            return [0];
        }
        $rows = $l->lines($i);
        $start = $rows[0][0];
        return array_map(static fn(array $r): int => mb_strlen(substr($l->text, $start, $r[0] - $start)), $rows);
    }
}
