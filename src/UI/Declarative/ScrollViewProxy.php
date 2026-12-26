<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;

/** What a ScrollViewReader gives its content, as SwiftUI's ScrollViewProxy: scrollTo($id) reveals a keyed view in a ScrollView or a row in a ListView. */
final class ScrollViewProxy
{
    /** @var (Closure(int|string, ?\UnitPoint): void)|null the ListView inside, as its last frame built it @internal */
    public ?Closure $list = null;

    /** @var array{int|string, ?\UnitPoint}|null a request for this build, never a retained view tree @internal */
    public ?array $pending = null;

    /** Shows the view of $id with minimal scrolling. A ListView also accepts $anchor (top, center, bottom). */
    public function scrollTo(int|string $id, ?\UnitPoint $anchor = null): void
    {
        if ($this->list !== null) {
            ($this->list)($id, $anchor);
        } else {
            $this->pending = [$id, $anchor];
        }
    }
}
