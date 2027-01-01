<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\{I18n, L10n};

/** A native dialog keeps the binding and actions it displayed, not those of a later build. @internal */
class DialogSession
{
    /** @var list<string> */
    public array $labels = [];
    /** @var list<int> */
    public array $destructive = [];
    public int $default = -1, $cancel = -1;
    /** @var list<Button|null> Action response order, not visual order */
    private array $buttons = [];
    private bool $finished = false;

    public function __construct(public readonly Presentation $request)
    {
        $locale = $request->locale ?? I18n::locale();
        $cancel = null;
        foreach ($request->actions as $button) {
            if ($button->role === \ButtonRole::cancel) {
                $cancel ??= $button;
                continue;
            }
            $i = count($this->buttons);
            if ($button->role === \ButtonRole::destructive) {
                $this->destructive[] = $i;
            } elseif ($this->default < 0 && $button->requestsReturn()) {
                $this->default = $i;
            }
            $this->buttons[] = $button;
            $this->labels[] = Localized::say($button->title, $locale);
        }
        $confirm = $request->kind === 'confirm';
        if (!$confirm && !$request->actions) {
            $this->buttons[] = null;
            $this->labels[] = L10n::in($locale)->get('ok');
        }
        if ($confirm || $cancel !== null || $this->destructive) {
            $this->cancel = count($this->buttons);
            $this->buttons[] = $cancel;
            $label = $cancel === null ? '' : Localized::say($cancel->title, $locale);
            $this->labels[] = $label === '' ? L10n::in($locale)->get('cancel') : $label;
        }
    }

    public function matches(?Presentation $next): bool
    {
        return $next !== null && $next->shown && $this->request->kind === $next->kind
            && $this->request->sameBinding($next);
    }

    /** No action on unmount, replacement or programmatic dismissal. */
    public function withdraw(?Presentation $next = null): void
    {
        $this->finished = true;
        if ($next === null || !$this->request->sameBinding($next)) {
            $this->request->shown = false;
        }
    }

    public function answer(int $index): void
    {
        if ($this->finished || !$this->request->shown) {
            return;
        }
        $this->finished = true;
        $this->request->shown = false;
        ($this->buttons[$index] ?? null)?->run();
    }
}
