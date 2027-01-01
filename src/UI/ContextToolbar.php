<?php

declare(strict_types=1);

namespace MyPHP\UI;

use Closure;
use MyPHP\UI\Declarative\Button;

/** @internal Shared by standalone toolbars, split columns and navigation capsules. */
trait ContextToolbar
{
    /** Only during a menu request or reply. Never retain menu builders across frames.
     * @internal @var ?array<int, Button|Closure> */
    public ?array $toolbarActions = null;

    public function toolbar(Closure $fn, ?float $padding = null, ?float $gap = null): Node
    {
        $padding ??= $this->theme->space(1);
        $gap ??= $this->theme->space(1);
        $row = $this->row($padding, $gap)->alignItems(Node::CENTER)->focusGroup(Node::HORIZONTAL)->role(Role::TOOLBAR);
        if ($this->runtime?->touch) {
            $row->paddingY(0);
        }
        $natural = $this->fitToolbar($row, $fn, $this->toolbarWidth($row) - 2 * $padding);
        $this->end();
        if ($natural > 0 && $this->currentParent()->dir === Node::ROW) {
            // Keep the intrinsic width in the flex calculation even when only More remains.
            $row->basis($natural + 2 * $padding)
                ->minWidth(min($natural, $this->runtime?->touch ? 44.0 : 32.0) + 2 * $padding);
        }
        return $row;
    }

    /** Reconcile with the allocated width within this frame, including the first show and resize. */
    private function toolbarWidth(Node $row): float
    {
        $rt = $this->runtime;
        if ($rt === null) {
            return $this->width;
        }
        $rect = $rt->rectOf($row->id);
        $size = $rt->geometrySizes[$row->id] ?? ($rect === null ? [$this->width, 0.0] : [$rect[2], $rect[3]]);
        $rt->geometryReaders[] = [$row, $row->id, $size];
        return $size[0];
    }

    /** Build even the hidden controls: an overflow choice presses the original control on the next pass. */
    private function fitToolbar(Node $row, Closure $build, float $room, bool $capsule = false): float
    {
        $rt = $this->runtime;
        $outer = $this->toolbarActions;
        $this->toolbarActions = $rt?->buildingButtonMenu() ? [] : null;
        $this->toolbars++;
        try {
            $build();
            $actions = $this->toolbarActions;
        } finally {
            $this->toolbars--;
            $this->toolbarActions = $outer;
        }
        $items = $row->kids;
        if ($items === []) {
            return 0.0;
        }
        $touch = $rt?->touch ?? false;
        $target = $touch ? 44.0 : 32.0;
        $gap = $row->gap;
        $total = 0.0;
        $fits = 0;
        $tooTall = false;
        foreach ($items as $i => $item) {
            if ($touch && ($item->focusable || $item->kind === Node::BUTTON)) {
                $item->minHeight(max($item->minH, $target));
                if ($capsule) {
                    $item->minWidth(max($item->minW, $target));
                }
            }
            Layout::measure($item);
            $total += $item->mw + $item->marW + ($i > 0 ? $gap : 0);
            // A large text action belongs in the menu, not over the status bar or the next row.
            $tooTall = $tooTall || $touch && $item->mh + $item->marH > $target + 0.5;
            if (!$tooTall && $total + $gap + $target <= $room + 0.5) {
                $fits = $i + 1;
            }
        }
        if (!$tooTall && $total <= $room + 0.5) {
            return $total;
        }
        $row->kids = array_slice($items, 0, $fits);
        $title = $this->texts()->get('more');
        $more = $this->key('toolbar-overflow')->column(0, 0)
            ->size($target, $touch || $capsule ? $target : $this->theme->space(6))
            ->shrink(0)->radius($this->theme->radius)->center()
            ->focusable()->role(Role::MENU_BUTTON)->label($title)->tooltip($title);
        $size = min($target / 2, $this->theme->fontSize);
        $this->image(Image::symbol('ellipsis', $size, $this->theme->text), $size, $size)->role(Role::NONE);
        if ($this->hovered($more) && !$more->isDisabled()) {
            $more->color = $this->theme->surfaceHover;
        }
        $this->end();
        if ($actions === null) {
            // No menu is being built or answered. Record the button without capturing a discarded tree.
            $more->menuButton = true;
            return $total;
        }
        $more->menu(static function (Menu $menu) use ($items, $fits, $actions, $rt): void {
            $separator = false;
            self::overflowItems($menu, array_slice($items, $fits), $actions, $rt, $separator);
        });
        return $total;
    }

    /** Flatten wrappers and control groups, not a button's decorative children. */
    private static function overflowItems(Menu $menu, array $items, array $actions, Runtime $rt, bool &$separator): void
    {
        foreach ($items as $item) {
            if ($item->hidden || $item->invisible) {
                continue;
            }
            $action = $actions[$item->id] ?? null;
            if (!$item->focusable && $item->kind !== Node::BUTTON && $action === null) {
                if ($item->kids !== []) {
                    self::overflowItems($menu, $item->kids, $actions, $rt, $separator);
                } elseif ($item->kind === Node::BOX && $menu->run->seq > 0) {
                    $separator = true;
                }
                continue;
            }
            $title = self::toolbarTitle($item);
            if ($title === '') {
                continue;
            }
            if ($separator) {
                $menu->separator();
                $separator = false;
            }
            $disabled = $item->isDisabled();
            if ($action instanceof Closure) {
                $menu->submenu($title, $action)->disabled($disabled);
                continue;
            }
            $it = $menu->item($title)->disabled($disabled);
            if ($action instanceof Button) {
                $name = $action->systemImage;
                if ($name !== null && \MyPHP\App::backend()->symbols()->exists($name)) {
                    $it->systemImage($name);
                }
                $it->destructive($action->role === \ButtonRole::destructive);
            }
            if (in_array($item->role, [Role::TOGGLE_BUTTON, Role::CHECK_BOX, Role::SWITCH], true)) {
                $it->checked($item->checked === 2);
            } elseif ($item->role === Role::RADIO) {
                $it->radio($item->checked === 2);
            }
            if ($it->chosen()) {
                $rt->press($item->id);
            }
        }
    }

    private static function toolbarTitle(Node $node): string
    {
        if ($node->label !== '') {
            return $node->label;
        }
        if (($node->text ?? '') !== '') {
            return $node->text;
        }
        foreach ($node->kids as $child) {
            $title = self::toolbarTitle($child);
            if ($title !== '') {
                return $title;
            }
        }
        return $node->tooltip ?? '';
    }
}
