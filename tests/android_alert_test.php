<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Platform\Android\{AlertDialog, Window as AndroidWindow};
use MyPHP\UI\Declarative\Presentation;
use MyPHP\Window;

require_once __DIR__ . '/fixtures/dialogs-android/DialogAudit.php';

(function (): void {
    foreach ([[390, 760], [1024, 768]] as [$width, $height]) {
        $s = new \DialogAudit();
        $h = new Headless($s->body(...), $width, $height);
        $h->rt->touch = $h->rt->nativeDialogs = true;
        $h->frame();
        $h->clickText('More actions');
        $h->frame();
        $alert = new AlertDialog($h->rt->dialog);
        $data = json_decode($alert->payload(), true, flags: JSON_THROW_ON_ERROR);
        same(['Remove', 'Archive', 'Restore', 'Share', 'Keep'], $data['labels'], "$width: all actions reach Java");
        same([4, 4, 'This change will sync.'], [$data['cancel'], $data['focus'], $data['message']],
            "$width: cancel gets focus and list keeps its message");
        check($alert->id < 0 && !$h->byText('Remove'), "$width: dedicated callback ID; no in-view dialog");
        $host = new \ReflectionClass(AndroidWindow::class)->newInstanceWithoutConstructor();
        $window = new \ReflectionClass(Window::class)->newInstanceWithoutConstructor();
        new \ReflectionProperty(Window::class, 'runtime')->setValue($window, $h->rt);
        new \ReflectionProperty(AndroidWindow::class, 'w')->setValue($host, $window);
        $active = new \ReflectionProperty(AndroidWindow::class, 'alert');
        $active->setValue($host, $alert);
        $h->frame(3);
        check($alert->matches($h->rt->dialog), 'same binding survives rebuilds');
        $host->onPause();
        $host->onViewDialogResult($alert->id, 0);
        check($s->list && !$s->count, 'pause drops the controller without answering');
        $new = new AlertDialog($h->rt->dialog);
        $active->setValue($host, $new);
        $host->onViewDialogResult($alert->id, 4);
        check($s->list && !$s->count, 'old Activity cannot cancel the replacement');
        $host->onViewDialogResult($new->id, 3);
        $host->onViewDialogResult($new->id, 4);
        same([false, 1, 'Shared'], [$s->list, $s->count, $s->result], 'one answer at the original index after binding reset');
        $h->frame();
        $h->clickText('Choose');
        $h->frame();
        $confirm = new AlertDialog($h->rt->dialog);
        $active->setValue($host, $confirm);
        $host->onViewDialogResult($confirm->id, 1);
        $h->frame();
        same([2, 'Archived', 'alert'], [$s->count, $s->result, $h->rt->dialog?->kind], 'chained alert');
        $remove = new AlertDialog($h->rt->dialog);
        $active->setValue($host, $remove);
        $s->alert = false;
        $host->onViewDialogResult($remove->id, 0);
        same(2, $s->count, 'late button after a binding reset is ignored');
        $s->alert = true;
        $h->frame();
        $remove = new AlertDialog($h->rt->dialog);
        $active->setValue($host, $remove);
        $host->onViewDialogResult($remove->id, -1);
        same([false, 2], [$s->alert, $s->count], 'dismiss without cancel or button');
        $s->confirm = true;
        $h->frame();
        $host->release();
        same([false, null, 2], [$s->confirm, $h->rt->dialog, $s->count], 'release clears a pending request silently');
    }

    $shown = true;
    $p = new Presentation('alert', $shown);
    $p->locale = 'en';
    $p->title = "Saved 📷\0";
    $info = new AlertDialog($p);
    $payload = $info->payload();
    check(!preg_match('/[^\x20-\x7E]/', $payload), 'supplementary characters and NUL cross NewStringUTF as JSON escapes');
    $data = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    same([$p->title, ['OK'], -1, 0], [$data['title'], $data['labels'], $data['cancel'], $data['focus']], 'informational alert');
    $p->actions = [\Button('Remove', role: \ButtonRole::destructive)->keyboardShortcut(\KeyEquivalent::return, [])];
    $data = json_decode(new AlertDialog($p)->payload(), true, flags: JSON_THROW_ON_ERROR);
    same([1, 1], [$data['cancel'], $data['focus']], 'destructive shortcut is not a default');
    $p->actions[] = \Button('Save')->keyboardShortcut(\KeyEquivalent::return, []);
    $data = json_decode(new AlertDialog($p)->payload(), true, flags: JSON_THROW_ON_ERROR);
    same([2, 1], [$data['cancel'], $data['focus']], 'safe explicit shortcut');

    // The shell's theme is the dark one: a dialog that names none is dark over a light app. Every one takes the app's.
    $java = __DIR__ . '/../bin/template/android/src/com/owner888/myphp/';
    $builders = [];
    foreach (glob($java . '*.java') as $file) {
        preg_match_all('/new AlertDialog\.Builder\(([^;]*)\);/', file_get_contents($file), $m);
        array_push($builders, ...$m[1]);
    }
    same(['sInstance, alertTheme()', 'context, MyphpActivity.alertTheme()'], $builders, 'system dialogs have the app\'s appearance');
    $window = file_get_contents(__DIR__ . '/../src/Platform/Android/Window.php');
    check(preg_match("/\\\$dark = App::theme\(\)->dark;.*?if \(!\\\$this->owner && \\\$this->dark !== \\\$dark\) \{.*?'setAppearance', '\(Z\)V', \\\$dark\)/s", $window) === 1, 'the activity is told when the app\'s theme turns');
    check(str_contains($window, '$rgb = App::theme()->background;') && !str_contains($window, '$clear = [0.0, 0.0, 0.0, $fullscreen'), 'what the layout leaves at the edge has the theme\'s color');
})();
