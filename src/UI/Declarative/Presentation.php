<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\{I18n, L10n};
use MyPHP\UI\{Context, Font, Image, Key, Layout, Node, Role, ScrollState};

/** A sheet, an alert or a confirmation dialog a view presents while its binding is true (View::sheet, alert, confirmationDialog). @internal */
final class Presentation
{
    public bool $shown;
    public ?Closure $content = null;
    private ?Env $sheetEnv = null;
    public string $title = '', $message = '';
    /** @var list<Button> */
    public array $actions = [];
    /** @var list<TextField> */
    public array $fields = [];
    public ?string $locale = null;
    public ?int $anchor = null;
    public ?\Edge $arrowEdge = null;
    public ?array $preferredSize = null;

    public function __construct(
        public readonly string $kind,
        bool &$shown,
    ) {
        $this->shown = &$shown;
    }

    /** View objects change on rebuild. The caller's bool reference survives. */
    public function sameBinding(self $other): bool
    {
        $refs = [&$this->shown, &$other->shown];
        return \ReflectionReference::fromArrayElement($refs, 0)->getId()
            === \ReflectionReference::fromArrayElement($refs, 1)->getId();
    }

    /** A different presentation style needs a fresh controller, even for the same binding. */
    public function sameController(self $other): bool
    {
        return $this->kind === $other->kind && $this->sameBinding($other);
    }

    /** Retiring a controller must not clear a replacement that reused the same Boolean. */
    public function endController(?self $next): void
    {
        if (!$next || $next->kind === $this->kind || !$this->sameBinding($next)) {
            $this->shown = false;
        }
    }

    private static function sheetEnvironment(Env $env): Env
    {
        return $env->with([
            'stack' => null,
            'route' => null,
            'title' => null,
            'titleMode' => null,
            'toolbar' => null,
            'toolbarTaken' => false,
            'backdrop' => null,
        ])->along(Node::COLUMN);
    }

    /** Build the sheet in its own runtime, inheriting the presenting view's environment. */
    public function renderSheet(Context $c): ?View
    {
        \MyPHP\UI\Reactive\Observer::bindRoot($c->runtime->rootScope(), $this->content);
        $c->runtime->declarative = true;
        Transaction::frame($c);
        $c->root->alignItems(Node::CENTER)->justify(Node::CENTER);
        $views = ($this->content)();
        $env = $this->sheetEnv;
        if ($c->runtime->touch) {
            $env = $env->with([
                'horizontalSizeClass' => $c->compactWidth() ? \UserInterfaceSizeClass::compact : \UserInterfaceSizeClass::regular,
                'verticalSizeClass' => $c->compactHeight() ? \UserInterfaceSizeClass::compact : \UserInterfaceSizeClass::regular,
            ]);
        }
        if ($this->kind === 'popover') {
            $panel = $c->column(0, 0)->shrink(0)->alignSelf(Node::CENTER);
            View::renderAll($c, $env, $views);
            $c->end();
            [$w, $h] = Layout::fit($c, $panel);
            $z = $c->runtime->frameZoom;
            $this->preferredSize = [max(1, (int) ceil($w * $z)), max(1, (int) ceil($h * $z))];
        } else {
            \MyPHP\UI\Content::renderRoot($c, $views, $env, $c->runtime->touch);
        }
        $first = is_array($views) ? $views[0] ?? null : $views;
        return $first instanceof View ? $first : null;
    }

    /** A desktop flyout inherits the source environment but owns its input and observation. */
    public function renderPopover(Context $c): void
    {
        \MyPHP\UI\Reactive\Observer::bindRoot($c->runtime->rootScope(), $this->content);
        $c->runtime->declarative = true;
        Transaction::frame($c);
        View::renderAll($c, $this->sheetEnv, ($this->content)());
    }

    public function render(Context $c, Env $env, ?Node $source = null): void
    {
        if ($this->kind === 'popover' && !$c->runtime->touch) {
            if ($this->shown && $c->runtime->popover === null) {
                $this->sheetEnv = self::sheetEnvironment($env);
                $this->anchor = $source?->id;
                $c->runtime->popover = $this;
            }
            return;
        }
        if (!$this->fields && ($this->kind === 'alert' || $this->kind === 'confirm') && $c->runtime?->nativeDialogs) {
            if ($this->shown && $c->runtime->dialog === null) {
                $this->locale = $env->locale;
                $this->anchor = $source?->id ?? $c->currentParent()->id;
                $c->runtime->dialog = $this;
            }
            return;
        }

        if ($c->runtime?->nativeSheets && ($this->kind === 'sheet'
            || $c->runtime->touch && ($this->kind === 'fullScreen' || $this->kind === 'popover'))) {
            if ($this->shown && $c->runtime->sheet === null) {
                $this->sheetEnv = self::sheetEnvironment($env);
                if ($this->kind === 'popover') {
                    $this->anchor = $source?->id;
                }
                $c->runtime->sheet = $this;
            }
            return;
        }

        switch ($this->kind) {
            case 'sheet':
            case 'fullScreen':
                $views = ($this->content)(); // closed too: what goes down as it closes
                $first = is_array($views) ? $views[0] ?? null : $views;
                $cover = $this->kind === 'fullScreen';
                $detents = !$cover && $first instanceof View ? $first->sheetDetents ?? [] : [];
                $disabled = $cover || $first instanceof View && $first->dismissDisabled;
                $large = $c->height - $c->windowSafeArea[0] - 10;
                $flush =
                    $this->kind === 'sheet'
                    && ($c->runtime?->touch ?? false)
                    && ($first instanceof NavigationStack || $first instanceof ListView); // a stack or a list fills the sheet, on the sheet's own gray
                if ($flush) {
                    $first->scrollContentBackground(\Visibility::hidden);
                } // the list paints no page of its own: the sheet's gray, rounded at its corners, shows
                $sheetEnv = self::sheetEnvironment($env);
                $c->sheet(
                    $this->shown,
                    function () use ($c, $sheetEnv, $views, $flush): void {
                        if (!$flush) {
                            View::renderAll($c, $sheetEnv, $views);
                            return;
                        }
                        // UIKit's elevated colors: over the sheet the grouped page is the sheet's gray, its sections a step lighter
                        $saved = $c->theme;
                        $up = clone $saved;
                        [$up->groupBackground, $up->groupSurface] = $saved->dark
                            ? [0x1c1c1e, 0x2c2c2e]
                            : [0xf2f2f7, 0xffffff];
                        $c->theme = $up;
                        try {
                            View::renderAll($c, $sheetEnv->with(['theme' => $up]), $views);
                        } finally {
                            $c->theme = $saved;
                        }
                    },
                    array_map(fn(\PresentationDetent $d) => $d->points($large), $detents),
                    $disabled,
                    $first instanceof View ? $first->sheetCornerRadius : null,
                    $first instanceof View ? $first->sheetGrabber : null,
                    $flush,
                    cover: $cover,
                    inset: false,
                ); // the content's presentationCornerRadius and presentationDragIndicator
                break;
            case 'alert':
                // An alert with no actions has the system's OK, in MyPHP's words for it ("好", "OK"), as SwiftUI's says the system's.
                $labels = $this->actions === []
                    ? [L10n::in($env->locale ?? I18n::locale())->get('ok')]
                    : array_map(fn(Button $b) => Localized::string($b->title, $env), $this->actions);
                $fields = null;
                $primary = count($labels) - 1;
                if ($this->fields !== [] && $this->shown) {
                    foreach ($this->actions as $i => $button) {
                        if ($button->role !== \ButtonRole::cancel) {
                            $primary = $i;
                        }
                    }
                    $fields = function () use ($c, $env): array {
                        $column = $env->inBox()->with(['directFormRow' => false, 'formRow' => false]);
                        $nodes = [];
                        foreach ($this->fields as $field) {
                            $node = $field->render($c, $column);
                            $nodes[] = $node->focusTo ?? $node;
                        }
                        return $nodes;
                    };
                }
                $chosen = $c->alertPanel(
                    $this->shown,
                    Localized::string($this->title, $env),
                    Localized::string($this->message, $env),
                    $labels,
                    $primary,
                    $fields,
                );
                if ($chosen >= 0) {
                    ($this->actions[$chosen] ?? null)?->run();
                } elseif ($chosen === \MyPHP\UI\Context::ALERT_DISMISSED) {
                    array_find($this->actions, static fn(Button $b): bool => $b->role === \ButtonRole::cancel)?->run();
                } // Escape: its cancel button's action, as SwiftUI's
                break;
            case 'confirm':
                if (!$this->shown) {
                    break;
                }
                $choices = array_values(array_filter(
                    $this->actions,
                    static fn(Button $b): bool => $b->role !== \ButtonRole::cancel,
                )); // Cancel has its own placement, independent of the action order.
                $cancel = array_find($this->actions, static fn(Button $b): bool => $b->role === \ButtonRole::cancel);
                $cancelLabel = $cancel === null ? '' : Localized::string($cancel->title, $env);
                if ($cancelLabel === '') {
                    $cancelLabel = L10n::in($env->locale ?? I18n::locale())->get('cancel');
                }
                $title = Localized::string($this->title, $env);
                $message = Localized::string($this->message, $env);
                $labels = array_map(fn(Button $b) => Localized::string($b->title, $env), $choices);
                $danger = array_map(static fn(Button $b) => $b->role === \ButtonRole::destructive, $choices);
                if ($c->runtime?->touch) {
                    foreach ($labels as $i => $label) {
                        if ($danger[$i]) {
                            $labels[$i] = '!' . $label;
                        }
                    }
                    $heading = $message === '' ? $title : ($title === '' ? $message : "$title\n$message");
                    $chosen = $c->actionSheet($this->shown, $heading, $labels, $cancelLabel);
                } else {
                    $chosen = $this->desktopConfirmation($c, $title, $message, $labels, $danger, $cancelLabel);
                }
                if ($chosen >= 0) {
                    $choices[$chosen]->run();
                } elseif ($chosen === \MyPHP\UI\Context::SHEET_DISMISSED) {
                    $cancel?->run();
                }
                break;
        }
    }

    /**
     * @param list<string> $labels
     * @param list<bool> $danger
     */
    private function desktopConfirmation(
        Context $c,
        string $title,
        string $message,
        array $labels,
        array $danger,
        string $cancel,
    ): int {
        $chosen = -1;
        $c->overlay(static function () use ($c, $title, $message, $labels, $danger, $cancel, &$chosen): void {
            $t = $c->theme;
            $back = $c
                ->key('confirmationDialog')
                ->column(0, 0, 0, 0x000000)
                ->at(0, 0)
                ->size($c->width, $c->height)
                ->center()
                ->block();
            $back->alpha = 0.25;
            $pad = $t->space(5);
            $gap = $t->space(2);
            $available = max(1, $c->width - (2 * $gap));
            $width = min($t->space(75), $available);
            $panel = $c
                ->column($pad, $t->space(4), 0, $t->background)
                ->radius($t->space(4))
                ->shadow(0, 10, 30, 0, 0x000000, 0.3)
                ->role(Role::ALERT_DIALOG)
                ->label($title);
            $panel->description = $message;
            $destructive = in_array(true, $danger, true);
            if ($destructive) {
                $icon = Image::symbol('exclamationmark.triangle', $t->space(10), $t->warning, scale: $c->scale);
                $c->image($icon, $icon->w / $c->scale, $icon->h / $c->scale)->alignSelf(Node::CENTER);
            }
            if ($title !== '' || $message !== '') {
                $c->column(0, $gap)->alignSelf(Node::STRETCH);
                if ($title !== '') {
                    $c
                        ->text($title, $t->fontSize + 1, $t->text, Font::BOLD)
                        ->alignSelf(Node::STRETCH)
                        ->textAlign(Node::CENTER);
                }

                if ($message !== '') {
                    $c->text($message, $t->fontSize, $t->text)->alignSelf(Node::STRETCH)->textAlign(Node::CENTER);
                }
                $c->end();
            }

            $default = $destructive || !$labels ? Context::SHEET_DISMISSED : 0;
            $group = $c->column(0, $gap)->alignSelf(Node::STRETCH)->alignItems(Node::STRETCH);
            foreach ($labels + [Context::SHEET_DISMISSED => $cancel] as $i => $label) {
                $button = $i === $default ? $c->primaryButton($label) : $c->button($label);
                $width = min($available, max($width, $button->fw + (2 * $pad)));
                if ($danger[$i] ?? false) {
                    $button->fg = $t->danger;
                }
                if ($i === $default && $c->runtime?->rectOf($back->id) === null) {
                    $c->runtime?->focusOn($button->id);
                }
                if ($c->clicked($button)) {
                    $chosen = $i;
                }
            }
            // Use the measured desktop controls, not a character count. Cancel is leading in a pair, last in a stack.
            if (
                count($group->kids) === 2
                && ((max($group->kids[0]->fw, $group->kids[1]->fw) * 2) + $gap) <= ($width - (2 * $pad))
            ) {
                $group->dir = Node::ROW;
                $group->reverse();
                foreach ($group->kids as $button) {
                    $button->size(($width - (2 * $pad) - $gap) / 2);
                }
            }
            $c->end();
            $c->end();
            $c->end();
            $panel->size($width);
            $height = max(1, $c->height - (2 * $gap));
            if (Layout::fit($c, $panel)[1] > $height) {
                $scroll = $c->runtime?->local($panel->id, static fn() => new ScrollState(), ScrollState::class);
                $panel->size($width, $height)->scroll($scroll ?? new ScrollState());
            }
            if ($chosen === -1 && $c->overlayShortcut($back, Key::ESCAPE)) {
                $chosen = Context::SHEET_DISMISSED;
            }
        });
        if ($chosen !== -1) {
            $this->shown = false;
        }
        return $chosen;
    }
}
