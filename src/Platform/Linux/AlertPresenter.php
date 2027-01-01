<?php

declare(strict_types=1);

namespace MyPHP\Platform\Linux;

use FFI\CData;
use MyPHP\{App, Logger};
use MyPHP\Native\Mem;
use MyPHP\UI\Runtime;
use MyPHP\UI\Declarative\{DialogSession, Localized};

/** One owner, with a GTK grab scoped to its window group. @internal */
final class AlertPresenter
{
    private const CANCEL = -6, DELETE_EVENT = -4;
    private static ?CData $response = null, $destroy = null;
    /** @var array<int,self> One pair of FFI callbacks for all dialogs, routed by GtkWidget address. */
    private static array $open = [];
    private ?DialogSession $session = null;
    private ?CData $dialog = null, $group = null;
    private bool $queued = false;

    public function __construct(private readonly CData $owner, private readonly Runtime $runtime) {}

    public function presented(): bool
    {
        return $this->session !== null;
    }

    /** Only after the last build pass and GL draw, never from the render signal. */
    public function sync(): void
    {
        $next = $this->runtime->dialog;
        if ($this->session === null ? !$next?->shown : $this->session->matches($next)) {
            return;
        }
        if ($this->session !== null) {
            $this->session->withdraw($next);
            $this->dismiss();
        }
        $f = Gtk::ffi();
        if (!$next?->shown || !$f->gtk_widget_get_visible($this->owner)) {
            return;
        }
        $grab = $f->gtk_window_group_get_current_grab($f->gtk_window_get_group($this->owner));
        if ($grab !== null && Mem::addr($grab) !== Mem::addr($this->owner)) {
            $next->shown = false;
            $this->runtime->invalidate();
            Logger::warn('Dialog owner already blocked by a GTK grab', 'dialogs');
            return;
        }
        $s = new DialogSession($next);
        $title = Localized::say($next->title, $next->locale);
        $detail = Localized::say($next->message, $next->locale);
        // GTK's default group includes unrelated windows. Transients inherit an explicit parent group.
        if ($grab === null && !$f->gtk_window_has_group($this->owner)) {
            $this->group = $f->gtk_window_group_new();
            $f->gtk_window_group_add_window($this->group, $this->owner);
        }
        $dlg = Dialogs::dialog($this->owner, 'other', $title, $detail);
        $this->session = $s;
        $this->dialog = $dlg;
        $this->queued = false;
        self::$open[Mem::addr($dlg)] = $this;
        self::connect($dlg);

        // GtkDialog interprets underscores as mnemonics. Titles here are literal localized text.
        $add = static fn(int $i, int $id) => $f->gtk_dialog_add_button(
            $dlg, str_replace('_', '__', $s->labels[$i]), $id,
        );
        $cancel = $s->cancel >= 0 ? $add($s->cancel, self::CANCEL) : null;
        foreach ($s->labels as $i => $_) {
            if ($i === $s->cancel) {
                continue;
            }
            $button = $add($i, $i);
            if (in_array($i, $s->destructive, true)) {
                $f->gtk_style_context_add_class($f->gtk_widget_get_style_context($button), 'destructive-action');
            }
        }
        $default = $s->default;
        $choices = count($s->labels) - (int) ($cancel !== null);
        if ($default < 0 && !$s->destructive && $choices > 0 && ($choices === 1 || $next->kind === 'alert')) {
            $default = 0;
        }
        if ($default >= 0) {
            $f->gtk_dialog_set_default_response($dlg, $default);
            $f->gtk_widget_grab_focus($f->gtk_dialog_get_widget_for_response($dlg, $default));
        } elseif ($cancel !== null) {
            $f->gtk_widget_grab_focus($cancel);
        }
        $f->gtk_widget_show($dlg);
    }

    private static function connect(CData $dlg): void
    {
        if (self::$response === null) {
            $f = Gtk::ffi();
            self::$response = $f->new('HResponse', false);
            self::$response->fn = static function (CData $widget, int $id): void {
                $p = self::$open[Mem::addr($widget)] ?? null;
                $p?->finish($id);
            };
            self::$destroy = $f->new('HWidget', false);
            self::$destroy->fn = static function (CData $widget): void {
                $key = Mem::addr($widget);
                if (($p = self::$open[$key] ?? null) !== null) {
                    unset(self::$open[$key]);
                    $p->dialog = null;
                    $p->finish(null);
                }
            };
        }
        Gtk::connectShared($dlg, 'response', self::$response->fn, 0);
        Gtk::connectShared($dlg, 'destroy', self::$destroy->fn, 0);
    }

    /** Escape emits DELETE_EVENT before destroy; a destroy alone is never a Cancel action. */
    private function finish(?int $id): void
    {
        if ($this->queued) {
            return;
        }
        $this->queued = true;
        $s = $this->session;
        App::later(function () use ($s, $id): void {
            if ($this->session !== $s) {
                return;
            }
            $this->dismiss();
            $next = $this->runtime->dialog;
            if (!$s->matches($next)) {
                $s->withdraw($next);
            } elseif ($id === null) {
                $s->withdraw();
            } else {
                $s->answer($id === self::DELETE_EVENT || $id === self::CANCEL ? $s->cancel : $id);
            }
            $this->runtime->invalidate();
        });
    }

    public function close(): void
    {
        if ($this->runtime->dialog !== null) {
            $this->runtime->dialog->shown = false;
            $this->runtime->dialog = null;
        }
        $this->session?->withdraw();
        $this->dismiss();
    }

    private function dismiss(): void
    {
        $f = Gtk::ffi();
        $this->session = null;
        if ($this->dialog !== null) {
            $dlg = $this->dialog;
            $this->dialog = null;
            unset(self::$open[Mem::addr($dlg)]);
            $f->gtk_widget_destroy($dlg);
        }
        if ($this->group !== null) {
            if (Mem::addr($f->gtk_window_get_group($this->owner)) === Mem::addr($this->group)) {
                $f->gtk_window_group_remove_window($this->group, $this->owner);
            }
            $f->g_object_unref($this->group);
            $this->group = null;
        }
    }
}
