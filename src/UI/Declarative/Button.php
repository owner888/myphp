<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\UI\{Context, Font, Node, Role, Theme};

/**
 * Button, as SwiftUI's: a title, or a label view (Label, Image…), and the
 * action a click or tap runs — or Return, Space, its keyboardShortcut —
 * in the environment's buttonStyle: automatic (bordered on the desktop, a
 * capsule on a phone, its title in the tint in a phone's form row), borderedProminent (filled with the tint), bordered,
 * borderless and plain (its label alone). A destructive role is red.
 */
final class Button extends View
{
    public readonly ?View $label;

    /** $systemImage, an SF Symbol's name: the label a Label of the title and it, as SwiftUI's Button(_:systemImage:action:), and in a menu the item's icon. */
    public function __construct(
        public readonly string $title,
        public readonly ?Closure $action = null,
        public readonly ?\ButtonRole $role = null,
        ?View $label = null,
        public readonly ?string $systemImage = null,
    ) {
        $this->label = $label ?? ($systemImage !== null ? new Label($title, $systemImage) : null);
    }

    protected function build(Context $c, Env $env): ?Node
    {
        if ($env->buttonStyle instanceof Closure) {
            $button = $this->buildStyled($c, $env, $env->buttonStyle);
            $this->reserveTarget($button, $env);
            return $button;
        }
        $style = $env->buttonStyle ?? \ButtonStyle::automatic;
        if ($style === \ButtonStyle::automatic && $env->formRow && ($c->runtime?->touch ?? false)) {
            $style = \ButtonStyle::borderless;
        } // in a phone's form row, as SwiftUI's on iOS: its title in the tint, no face
        // Filled with the tint: a prominent button, but on a desktop only while its window has the focus, as AppKit's, which draws it as a bordered one in a window that is not key.
        $filled =
            $style === \ButtonStyle::borderedProminent
            && (($c->runtime?->touch ?? false) || ($c->runtime?->windowFocus ?? true));
        if ($this->label !== null) {
            $t = $env->theme;
            $scale = $env->controlScale();
            $prominent = $filled;
            $n = $c
                ->open(new Node(Node::CONTAINER, Node::ROW))
                ->center()
                ->focusable()
                ->shrink(0)
                ->role(Role::BUTTON)
                ->alignItems(Node::CENTER);
            if ($style !== \ButtonStyle::borderless && $style !== \ButtonStyle::plain) { // the face of a button() around the label: same outer height as makeButtonNode
                $edge = 2.0;
                $py = $t->space(1.5) * $scale;
                $px = $t->space(3.5) * $scale;
                $textH = $c->metrics()->measure('X', $t->fontSize * $scale)[1];
                $minH = $t->controlHeight > 0 ? $t->controlHeight : $textH + (2 * $py) + $edge;
                $n
                    ->padding($py, ($t->controlHeight > 0 ? 20.0 * $scale : $px) + ($edge / 2))
                    ->minHeight($minH)
                    ->radius($t->controlHeight > 0 ? $minH / 2 : $t->radius);
                $n->bordered = !$prominent;
            } elseif ($env->labelStyle === \LabelStyle::iconOnly) { // an icon of a toolbar: room around it to click, a face while hovered, as AppKit's toolbar items
                $n->padding($t->space(1.5) * $scale, $t->space(2) * $scale)->radius($t->radius);
                if (!$env->disabled && $c->hovered($n)) {
                    $n->color = $t->surfaceHover;
                }
            }
            if ($style === \ButtonStyle::plain) {
                $this->reserveTarget($n, $env);
            }
            $labelEnv = $env->controlLabel()->along(Node::ROW);
            if ($prominent) {
                $labelEnv = $labelEnv->with(['color' => new ColorValue(null, $t->accentText)]);
            }
            $kid = $this->label->render($c, $labelEnv);
            $c->end();
            $flex = View::flexOfKids($n);
            if ($flex & View::FLEX_X && $kid !== null) {
                $kid->grow = max($kid->grow, 1);
                if (count($kid->kids) === 1 && $kid->dir === Node::COLUMN) {
                    $kid->kids[0]->alignSelf(Node::STRETCH);
                }
            }
            View::takeRoom($n, $env->axis, $flex); // a label with frame(maxWidth: INF) stretches the button too
        } else {
            $title = Localized::string($this->title, $env);
            $n = self::makeButtonNode($c, $env, $title, $filled);
            // Its title in the environment's weight, slant and lines, as a SwiftUI button's Text: Button('B')->bold()
            if ($env->weight !== null && $env->weight !== \Weight::regular) {
                $n->fontWeight($env->weight->value);
            }
            if ($env->italic) {
                $n->italic();
            }
            if ($env->underline) {
                $n->underline();
            }
            if ($env->strikethrough) {
                $n->strikethrough();
            }
        }
        if ($style === \ButtonStyle::borderless || $style === \ButtonStyle::plain) {
            $n->bordered = false;
            if (
                $env->disabled
                || !($this->label !== null && $env->labelStyle === \LabelStyle::iconOnly && $c->hovered($n))
            ) {
                $n->color = null;
            }
            $n->fg = $style === \ButtonStyle::plain
                ? $env->color?->rgb($env) ?? $env->theme->text
                : $env->tint?->rgb($env) ?? $env->theme->accent;
        } elseif (!(!$env->disabled && $this->label === null && ($c->runtime?->isTouchFlashing($n->id) ?? false))) { // a title's flash under a finger is makeButtonNode's
            $t = $env->theme;
            $prominent = $filled;
            $tinted = $this->role === \ButtonRole::destructive ? $t->danger : $env->tint?->rgb($env) ?? $t->accent;
            $over = !$env->disabled && $c->hovered($n);
            $down =
                !$env->disabled
                && (
                    $over
                    && ($c->runtime?->input->mouseDown ?? false)
                    || ($c->runtime?->isTouchFlashing($n->id) ?? false)
                );
            if ($c->runtime?->touch ?? false) { // under a finger: the shades the theme has, of the tint or the destructive red where they color it
                $base = $prominent ? $tinted : $t->surface;
                [$hover, $pressed] = !$prominent
                    ? [$t->surfaceHover, $t->surfacePressed]
                    : ($base === $t->accent ? [$t->accentHover, $t->accentPressed] : $t->shades($base));
                $n->color = $down ? $pressed : ($over ? $hover : $base);
            } elseif ($prominent) { // a desktop's, as AppKit's push button (Theme::pressed): no change under the pointer, its press a shade of its face
                $n->color = $down ? $t->pressed($tinted) : $tinted;
            } else { // and a bordered one a veil of the text's color over what is behind it, deeper while pressed
                $n->color = $t->dark ? 0xffffff : 0x000000;
                $n->bgAlpha = $down ? Theme::BUTTON_PRESSED_VEIL : Theme::BUTTON_VEIL;
            }
        }
        if ($this->role === \ButtonRole::destructive) {
            $n->fg = $filled ? 0xffffff : $env->theme->danger;
        }
        if ($c->toolbarActions !== null) {
            $c->toolbarActions[$n->id] = $this;
        }
        $n->keepFocus(); // a click leaves the keyboard focus where it is, as a macOS button's: the field or editor typed in keeps it
        if ($env->disabled) {
            $n->disabled();
        }
        if ($this->label === null) {
            $n->label(Localized::string($this->title, $env));
        }
        if (!$env->disabled && $c->clicked($n) && $this->action !== null) {
            $this->run();
        }
        return $n;
    }

    /** Reserve room around custom artwork, without enlarging its fill or press animation. */
    private function reserveTarget(Node $button, Env $env): void
    {
        // Only this control opts in. Do not resize descendants or its popover.
        if (($this->sets['controlSize'] ?? null) === \ControlSize::regular && $env->theme->controlHeight > 0) {
            $side = $env->theme->controlHeight;
            $button->minWidth($side)->minHeight($side)->center();
        }
    }

    /**
     * A button its style's closure draws (buttonStyle(Closure)), as a custom ButtonStyle's makeBody(configuration:):
     * the view it makes of the label and whether the button is pressed, which is the button: focused, clicked and
     * pressed by Enter or Space as any.
     * @param Closure(\ButtonStyleConfiguration): View $style
     */
    private function buildStyled(Context $c, Env $env, Closure $style): Node
    {
        $n = $c
            ->open(new Node(Node::CONTAINER, Node::ROW))
            ->focusable()
            ->shrink(0)
            ->role(Role::BUTTON)
            ->alignItems(Node::CENTER);
        $pressed =
            !$env->disabled
            && (
                $c->hovered($n)
                && ($c->runtime?->input->mouseDown ?? false)
                || ($c->runtime?->isTouchFlashing($n->id) ?? false)
            );
        $label = $this->label ?? \Text($this->title);
        $style(new \ButtonStyleConfiguration($label, $pressed, $this->role))
            ->render($c, $env->controlLabel()->along(Node::ROW)->with(['buttonStyle' => null]));
        $c->end();
        $n->keepFocus();
        if ($env->disabled) {
            $n->disabled();
        }
        $n->label(Localized::string($this->title, $env));
        if (!$env->disabled && $c->clicked($n) && $this->action !== null) {
            $this->run();
        }
        return $n;
    }

    private static function makeButtonNode(Context $c, Env $env, string $s, bool $primary): Node
    {
        $t = $env->theme;
        $scale = $env->controlScale();
        $font = $scale !== 1.0 ? $env->controlLabel()->font : null;
        $size =
            $font?->size
            ?? (
                $font?->style !== null
                    ? Font::preferred($font->style, $c->runtime?->touch ?? false, $t->textScale())[0]
                    : $t->fontSize * $scale
            );
        $metrics = $c->metrics();
        [$w, $h] = $metrics->measure($s, $size);
        $h = max($h, $metrics->measure('X', $size)[1]);
        [$base, $fg] = $primary ? [$t->accent, $t->accentText] : [$t->surface, $t->text];
        $bordered = !$primary;
        $edge = 2.0; // SwiftUI bordered & borderedProminent share identical outer dimensions
        [$py, $px] = [$t->space(1.5) * $scale, $t->space(3.5) * $scale];
        if ($t->controlHeight > 0) {
            $py = max($py, ($t->controlHeight - $h - $edge) / 2);
            $px = 20.0 * $scale;
        }
        $n = $c->attach(
            new Node(Node::BUTTON, 0, 0, 0, $w + (2 * $px) + $edge, $h + (2 * $py) + $edge, 0, $s, $base, $size, $fg),
        );
        if ($t->controlHeight > 0) {
            $n->radius($n->fh / 2);
        }
        $font?->apply($n);
        $n->madePad = [[$py, $px, $py, $px], [$n->fw, $n->fh]];
        $n->bordered = $bordered;
        $n->metrics = $metrics;
        $n->focused = $c->runtime?->focused($n->id) ?? false;
        if (!$env->disabled && ($c->runtime?->isTouchFlashing($n->id) ?? false)) {
            $n->color = $primary ? 0x1d4ed8 : $t->accent;
            $n->fg = $t->accentText;
            $n->bordered = true;
            $n->borderColor = $t->focus;
        }
        return $n;
    }

    /** @internal A dialog action is not built into the window's ordinary shortcut table. */
    public function requestsReturn(): bool
    {
        foreach ($this->events as [$kind, $value]) {
            if ($kind === 'shortcut' && $value === [\MyPHP\UI\Key::RETURN, 0]) {
                return true;
            }
        }
        return false;
    }

    protected function shortcut(): void
    {
        $this->run();
    }

    /** Runs the button's action, as a click does. @internal */
    public function run(): void
    {
        if ($this->action === null) {
            return;
        }
        \MyPHP\App::go($this->action);
    }
}
