<?php

declare(strict_types=1);

namespace MyPHP\Media;

/** The current item's selections, keyed by media characteristic. */
final readonly class AVMediaSelection
{
    /** @internal */
    public function __construct(private array $selected = []) {}

    public function selectedMediaOption(AVMediaSelectionGroup $in): ?AVMediaSelectionOption
    {
        $entry = $this->selected[$in->characteristic->name] ?? null;
        return $entry && $entry[0] === $in ? $entry[1] : null;
    }

    /** @internal */
    public function selecting(AVMediaSelectionGroup $group, ?AVMediaSelectionOption $option): self
    {
        return new self([$group->characteristic->name => [$group, $option]] + $this->selected);
    }
}
