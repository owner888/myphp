<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\{I18n, L10n};
use MyPHP\UI\Context;

/** A sheet, an alert or a confirmation dialog a view presents while its binding is true (View::sheet, alert, confirmationDialog). @internal */
final class Presentation
{
    public bool $shown;
    public ?Closure $content = null;
    public string $title = '', $message = '';
    /** @var list<Button> */
    public array $actions = [];
    /** @var list<TextField> */
    public array $fields = [];

    public function __construct(
        public readonly string $kind,
        bool &$shown,
    ) {
        $this->shown = &$shown;
    }

    public function render(Context $c, Env $env): void
    {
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
                $sheetEnv = $env->with([
                    'stack' => null,
                    'route' => null,
                    'title' => null,
                    'titleMode' => null,
                    'toolbar' => null,
                    'toolbarTaken' => false,
                    'backdrop' => null,
                ])->along(\MyPHP\UI\Node::COLUMN);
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
                $choices = array_values(array_filter(
                    $this->actions,
                    static fn(Button $b): bool => $b->role !== \ButtonRole::cancel,
                )); // a cancel role's is the sheet's own Cancel button, apart below, as UIKit's
                $cancel = array_find($this->actions, static fn(Button $b): bool => $b->role === \ButtonRole::cancel);
                $cancelLabel = $cancel === null ? '' : Localized::string($cancel->title, $env);
                $chosen = $c->actionSheet(
                    $this->shown,
                    Localized::string($this->title, $env),
                    array_map(
                        fn(Button $b) => (
                            ($b->role === \ButtonRole::destructive ? '!' : '') . Localized::string($b->title, $env)
                        ),
                        $choices,
                    ),
                    $cancelLabel !== '' ? $cancelLabel : L10n::in($env->locale ?? I18n::locale())->get('cancel'),
                );
                if ($chosen >= 0) {
                    $choices[$chosen]->run();
                } elseif ($chosen === \MyPHP\UI\Context::SHEET_DISMISSED) {
                    $cancel?->run();
                }
                break;
        }
    }
}
