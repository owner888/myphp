<?php

declare(strict_types=1);

namespace MyPHP\Platform\Darwin;

use MyPHP\Window;
use MyPHP\Native\ObjC;
use MyPHP\UI\Declarative\{DialogSession, Localized, Presentation};

/** One presentation, including the interval between endSheet: and the Fiber resuming. @internal */
final class AlertSheet extends DialogSession
{
    private mixed $panel = null;

    public function __construct(Presentation $request)
    {
        parent::__construct($request);
        $choices = count($this->labels) - (int) ($this->cancel >= 0);
        // SwiftUI gives a confirmation with several choices no implicit Return shortcut.
        if ($this->default < 0 && $choices > 0 && ($this->destructive[0] ?? null) !== 0
            && ($request->kind !== 'confirm' || $choices === 1)) {
            $this->default = 0;
        }
    }

    public function present(Window $parent): int
    {
        $p = $this->request;
        $alert = Dialogs::alert(
            null,
            Localized::say($p->title, $p->locale),
            Localized::say($p->message, $p->locale),
            $this->labels,
            $this->default,
            $this->destructive,
        );
        try {
            if ($this->cancel >= 0) {
                $items = ObjC::msg('p:', $alert, 'buttons');
                $button = ObjC::msg('p:L', $items, 'objectAtIndex:', $this->cancel);
                ObjC::msg('v:p', $button, 'setKeyEquivalent:', ObjC::str("\e"));
            }
            $this->panel = ObjC::msg('p:', $alert, 'window');
            return Dialogs::sheet($alert, $parent, $this->default);
        } finally {
            $this->panel = null;
            ObjC::msg('v:', $alert, 'release');
        }
    }

    /** Unmount, binding reset, replacement or parent close is not a button press. */
    public function dismiss(Window $parent, ?Presentation $next): void
    {
        $this->withdraw($next);
        if ($this->panel !== null && ObjC::msg('b:', $this->panel, 'isSheet')) {
            ObjC::msg('v:p', $parent->nativeHandle(), 'endSheet:', $this->panel);
        }
    }
}
