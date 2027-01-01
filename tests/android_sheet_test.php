<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Platform\Android\ViewSheet;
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

    $java = __DIR__ . '/../bin/template/android/src/com/owner888/myphp/';
    $activity = file_get_contents($java . 'MyphpActivity.java');
    $dialog = file_get_contents($java . 'PhoneModal.java');
    check(str_contains($activity, 'dialog.token == token ? dialog.drag(action, value)')
        && str_contains($activity, 'modal.touchY(event)'), 'gesture bridge checks generation and corrects moving window coordinates');
    check(str_contains($dialog, 'ValueAnimator.areAnimatorsEnabled()')
        && str_contains($dialog, 'if (settling != a) return;'), 'respect disabled animations and reject a cancelled completion');
})();