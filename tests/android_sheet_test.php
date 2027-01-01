<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Platform\Android\ViewSheet;
use MyPHP\Platform\Android\Window as Phone;
use MyPHP\UI\Context;

require_once __DIR__ . '/fixtures/modals-mobile/ModalAudit.php';

(function (): void {
    foreach ([[360, 400], [700, 512]] as [$width, $height]) {
        $audit = new \ModalAudit();
        $audit->sheet = $audit->rows = true;
        $parent = new Headless($audit->body(...), $width, $height * 2);
        $parent->rt->nativeSheets = $parent->rt->touch = true;
        $parent->frame();
        $h = new Headless(static function (Context $c) use ($parent): void {
            $parent->rt->sheet->renderSheet($c);
        }, $width, $height);
        $h->rt->touch = $h->rt->touchMode = true;
        $h->frame();
        $row = $h->byText('Row 1');
        check($row !== null && !$h->byText('Row 80'), "$width: the test sheet has a bounded lazy viewport");
        $y = $row->y + 12;
        same(-40.0, ViewSheet::offeredDrag($h->rt, 80, 12, -40), 'top drag expands without a scroll view');
        same(0.0, ViewSheet::offeredDrag($h->rt, 80, $height - 10, 30), 'a drag outside the scroller is not dismissal');
        same(-40.0, ViewSheet::offeredDrag($h->rt, 80, $y, -40), 'expand before scrolling');
        $h->input->push(['scroll', 80.0, $y, 0.0, -18.0, true, false]);
        same(0.0, ViewSheet::offeredDrag($h->rt, 80, $y, 12), 'a reversal before the frame unwinds queued content first');
        same(6.0, ViewSheet::offeredDrag($h->rt, 80, $y, 24), 'only the unconsumed distance changes the dialog');
        $h->frame(1);
        same(6.0, ViewSheet::offeredDrag($h->rt, 80, $y, 24), 'handoff agrees before and after layout');
        same(0.0, ViewSheet::offeredDrag($h->rt, 80, $y, -10), 'keep scrolling a list away from its top');
        $h->input->push(['scroll', 80.0, $y, 0.0, 18.0, true, false]);
        $h->frame(1);
        same(60.0, ViewSheet::offeredDrag($h->rt, 80, $y, 60), 'collapse after reaching the top');
        $h->rt->touchMenu = [];
        same(0.0, ViewSheet::offeredDrag($h->rt, 80, $y, 60), 'a menu never drags its sheet');
    }

    $h = new Headless(static fn() => ScrollView()(Text('Tall')->frame(height: 1200)), 320, 400);
    $h->rt->touch = true;
    $h->frame();
    $h->input->zoom = 2;
    $h->input->push(['scroll', 100.0, 240.0, 0.0, -50.0, true, false]);
    same(20.0, ViewSheet::offeredDrag($h->rt, 100, 240, 70), 'room and offer use window units at zoom');
    $h = new Headless(static fn() => ListView(range(1, 60))(static fn($i) => Text("Row $i"))
        ->refreshable(static fn() => null), 320, 400);
    $h->rt->touch = true;
    $h->frame();
    same(0.0, ViewSheet::offeredDrag($h->rt, 100, 120, 70), 'pull-to-refresh keeps downward pulls');

    same(60.0, ViewSheet::offeredDrag($h->rt, 100, 510, 60, true), 'capture lasts when the list resizes past the original hit');
    $samples = [[0, 20.0, 14.0], [30, 20.0, 404.0], [45, 21.0, 320.0], [60, 21.0, 259.0]];
    same($samples[1], ViewSheet::velocityStart($samples), 'flicking back up must not inherit the initial downward velocity');
    same($samples[0], ViewSheet::velocityStart(array_slice($samples, 0, 2)), 'single move still has a velocity');

    // The keyboard covers a sheet for a moment, until the window has moved clear of it. The field it came for keeps the focus:
    // without it, PHP would put the keyboard away again.
    $audit = new \ModalAudit();
    $audit->sheet = true;
    $parent = new Headless($audit->body(...), 360, 800);
    $parent->rt->nativeSheets = $parent->rt->touch = true;
    $parent->frame();
    $covered = 0.0;
    $h = new Headless(static function (Context $c) use ($parent, &$covered): void {
        $c->keyboard = $covered;
        $parent->rt->sheet->renderSheet($c);
    }, 360, 400);
    $h->rt->touch = $h->rt->touchMode = true;
    $h->frame();
    $h->clickText('Title');
    $h->frame();
    $field = $h->rt->focus;
    check($field !== null && $h->input->focus !== null, 'a tap focuses the field of a sheet');
    foreach ([272.0, 0.0] as $covered) {
        $h->frame(2);
        same($field, $h->rt->focus, "the field keeps the focus with $covered points covered");
    }

    // Covering nothing is not being away: only then is the keyboard dismissed, and PHP must know to put it away itself.
    $class = new \ReflectionClass(Phone::class);
    $phone = $class->newInstanceWithoutConstructor();
    $state = static fn(): array => array_map(static fn(string $p) => $class->getProperty($p)->getValue($phone), ['keyboardVisible', 'keyboardDismissed']);
    $insets = static fn(int $covers, ?bool $up) => $phone->setInsets(0, 0, 0, 0, $covers, $up);
    $insets(816, true);
    same([true, false], $state(), 'the keyboard covers the sheet');
    $insets(0, true);
    same([true, false], $state(), 'the sheet moved clear of it: still up');
    $insets(0, false);
    same([false, true], $state(), 'the user put it away');
    $insets(1008, null);
    same([true, false], $state(), 'a page tells by what is covered');
    $insets(0, null);
    same([false, true], $state(), 'and by nothing');

    $java = __DIR__ . '/../bin/template/android/src/com/owner888/myphp/';
    $activity = file_get_contents($java . 'MyphpActivity.java');
    $dialog = file_get_contents($java . 'PhoneModal.java');
    check(str_contains($activity, 'dialog.token == token ? dialog.drag(action, value)')
        && str_contains($activity, 'modal.touchY(event)'), 'gesture bridge checks generation and corrects moving window coordinates');
    check(str_contains($dialog, 'super(owner, theme(cover));') && str_contains($dialog, 'if (MyphpActivity.dark())')
        && str_contains($dialog, 'android.R.attr.dialogCornerRadius'), 'a sheet has the app\'s appearance, and tells how round the system draws it');
    check(preg_match('/setSoftInputMode\([^;]*ADJUST_RESIZE[^;]*STATE_HIDDEN\)/s', $dialog) === 1, 'opening a sheet opens no keyboard');
    check(str_contains($dialog, 'insets.isVisible(WindowInsets.Type.ime()) ? 1 : 0'), 'the host tells whether the keyboard is up');
    check(str_contains($activity, 'sKeyboardFor = surface.hasWindowFocus() ? null : surface;')
        && str_contains($activity, 'if (hasWindowFocus && sKeyboardFor == this) post(MyphpActivity::showSoftKeyboard);'), 'a field focused from the start gets it once the window has the focus');
    check(str_contains($dialog, 'ValueAnimator.areAnimatorsEnabled()')
        && str_contains($dialog, 'if (settling != a) return;'), 'respect disabled animations and reject a cancelled completion');
})();