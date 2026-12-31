<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\UI\{Context, Image};

/**
 * A closed set of lazy row descriptions whose structure can be reused
 * across items. Compare the static parts by value, not a hash or a count.
 * Only the current build needs the payload; the memo keeps just the shape.
 * No child keys, bindings, custom builders, gestures or lifecycle hooks.
 *
 * @internal Context::reactiveMemo
 */
final class RowTemplate
{
    public array $shape = [];
    /** @var list<Image|array{string, ?ColorValue}> depth-first, as built */
    public array $values = [];

    public static function of(View $row, Context $c, Env $env): ?self
    {
        if (
            $env->animation !== null || Transaction::current($c) !== null || $env->disabled
            || $env->redacted !== null || $env->foregroundGradient !== null
            || $env->lineLimit !== null && $env->lineLimit !== 1
        ) {
            return null;
        }
        $template = new self();
        $template->shape = [$c->windowSafeArea, $c->keyboard, (array) $env->theme, $c->metrics()];
        return $template->append($row) ? $template : null;
    }

    private function append(View $v): bool
    {
        // As in ViewKey, read declared fields without invoking user code.
        if (count($this->shape) >= self::MAX_NODES) {
            return false;
        }
        $type = $v::class;
        if ($type !== Stack::class && $type !== ZStack::class && $type !== Button::class
            && $type !== Text::class && $type !== ImageView::class && $type !== Shape::class) {
            return false;
        }
        $p = (array) $v;
        $view = "\0" . View::class . "\0";
        if (
            $v->identity !== null || $p["\0*\0events"] !== [] || $p["\0*\0wraps"] !== []
            || $p["\0*\0presentations"] !== [] || $p["\0*\0swipe"] !== null
            || $p[$view . 'animated'] !== null || $p[$view . 'moves'] !== null || $p[$view . 'zIndex'] !== null
        ) {
            return false;
        }
        $sets = $p["\0*\0sets"];
        $mods = $p["\0*\0mods"];
        foreach ($mods as $i => [$name, $args]) {
            if ($name === 'clip') {
                $s = $args[0];
                $mods[$i] = [$name, $s->kind, $s->cornerRadius, $s->corners];
            } elseif ($name === 'background' || $name === 'shadow') {
                $mods[$i][1][0] = (array) $args[0];
            } elseif ($name === 'overlay') {
                // An overlay can change paint order. Only a leaf shape
                // contributes no text/image binding of its own.
                if ($v instanceof Shape || !$args[0] instanceof Shape || !$this->append($args[0])) {
                    return false;
                }
                $mods[$i] = [$name, $args[1], $args[2] ?? false];
            } elseif ($name !== 'padding' && $name !== 'frame') {
                return false;
            }
        }
        $prefix = "\0$type\0";
        if ($v instanceof Text) {
            if (!$v->verbatim || $v->parts !== [] || ($sets['foregroundGradient'] ?? null) !== null
                || isset($sets['lineLimit']) && $sets['lineLimit'] !== 1
                || array_diff_key($sets, self::TEXT_SETTINGS) !== []) {
                return false;
            }
            $color = $sets['color'] ?? null;
            if ($color !== null && $color->system === null) {
                $sets['color'] = true;
            } else {
                // System colors can depend on the inherited accent.
                $sets['color'] = (array) $color;
                $color = null;
            }
            $sets['font'] = (array) ($sets['font'] ?? null);
            $this->shape[] = [$type, $mods, $sets];
            $this->values[] = [$v->text, $color];
            return true;
        }
        if ($v instanceof Button) {
            // Plain label buttons poll clicked() during a build. Their
            // action belongs to the new view, never to the recycled node.
            if ($sets !== ['buttonStyle' => \ButtonStyle::plain] || $v->label === null) {
                return false;
            }
            $this->shape[] = [$type, $mods, $v->role];
            return $this->append($v->label);
        }
        if ($sets !== []) {
            return false;
        }
        if ($v instanceof ImageView) {
            if (
                !$v->image instanceof Image || $v->image->canvas !== null || $v->systemName !== null
                || !$p[$prefix . 'resizable'] || $p[$prefix . 'fit'] || $p[$prefix . 'fill']
                || $p[$prefix . 'resizingMode'] !== \ImageResizingMode::stretch
            ) {
                return false;
            }
            $this->shape[] = [$type, $mods];
            $this->values[] = $v->image;
            return true;
        }
        if ($v instanceof Shape) {
            if (!$p[$prefix . 'fill'] instanceof ColorValue || $p[$prefix . 'stroke'] !== null) {
                return false;
            }
            $this->shape[] = [$type, $mods, $v->kind, $v->cornerRadius, $v->corners, (array) $p[$prefix . 'fill']];
            return true;
        }
        $kids = $p[$prefix . 'content'];
        $this->shape[] = [$type, $mods, count($kids), $v instanceof Stack
            ? [$v->axis, $v->align, $v->spacing] : $v->alignment];
        foreach ($kids as $kid) {
            if ($kid === null) {
                $this->shape[] = null; // preserve the parent of the next binding
            } elseif (!$kid instanceof View || !$this->append($kid)) {
                return false;
            }
        }
        return true;
    }

    // One spare tree, bounded even for a row containing a whole page.
    public const MAX_NODES = 128;

    private const TEXT_SETTINGS = [
        'color' => true, 'foregroundGradient' => true, 'font' => true, 'weight' => true,
        'lineLimit' => true, 'linesReserved' => true,
    ];
}