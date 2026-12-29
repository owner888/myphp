<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{FrameCounters, Image, Theme};
use MyPHP\Native\Build\{FrameProfile, ProfileCompare, ProfileDiagnosis, ProfileInput};

// The app supplies ordinary Views. Only MyPHP retains the description and
// the mounted rows; scrolling must still build a newly visible row.
$model = (object) ['title' => 'Item', 'picked' => -1];
$body = static function () use ($model) {
    $rows = [];
    foreach (range(0, 49) as $i) {
        $rows[] = Button("$model->title $i", action: static fn() => $model->picked = $i)->frame(height: 50);
    }
    return ScrollView()(LazyVStack(spacing: 0)(...$rows));
};
$h = new Headless(static fn() => VStack()($body), 240, 200);
$h->theme = Theme::phone(false);
$h->rt->touch = $h->rt->touchMode = $h->paints = true;
$h->rt->cancelTouchPress();
$h->frame(4);
$scroll = static function (float $dy) use ($h): FrameCounters {
    $counts = $h->rt->frameCounters = new FrameCounters();
    $h->input->push(['scroll', 100, 100, 0, -$dy, true, false]);
    $h->frame(1);
    return $counts;
};
$first = $h->byText('Item 1');
$work = $scroll(12.5);
same(1, $work->scrollInputs, 'nonzero input');
same(1, $work->lazyBodiesReused, 'reuse a stable page builder while the list handles input');
check($work->recordNs > 0 && $work->nodesBuilt > 0 && $work->movedNodes > 0, 'measure actual record, build and move work');
check($first !== null && $first === $h->byText('Item 1'), 'same row nodes');
same(0, $scroll(0)->scrollInputs, 'zero routing delta is not a scroll sample');
for ($i = 0; $i < 10; $i++) {
    $scroll(50);
}
check($h->byText('Item 11') !== null && $h->byText('Item 1') === null, 'list window moved');
$model->title = 'Edited';
same(0, $scroll(10)->lazyBodiesReused, 'plain property invalidates the body during motion');
check($h->byText('Edited 11') !== null, 'updated visible row');
$h->clickText('Edited 11');
same(11, $model->picked, 'action on the moved button');

$label = 'Before';
$byRef = static function () use (&$label) {
    return ScrollView()(LazyVStack()(Text($label), Text('end')->frame(height: 500)));
};
$test = new Headless(static fn() => VStack()($byRef), 200, 150);
$test->frame(2);
$label = 'After';
$test->wheel(100, 80, 0, -10);
check($test->byText('After') !== null, 'by-reference builders take the normal path');

$img = Image::fromPixels(8, 8, str_repeat("\xff", 256));
$counts = FrameCounters::$painting = new FrameCounters();
try {
    $img->smaller(4);
    $img->smaller(4);
} finally {
    FrameCounters::$painting = null;
}
check($counts->imageLevels === 2 && $counts->imageLevelNs > 0, 'only newly generated levels count');

// Feed the same validated records into the CLI reducers, not a second
// analysis implementation. One idle draw separates two input runs.
$header = ['v' => 1, 'session' => '1234567890abcdef'];
$rows = [];
foreach ([1, 1, 1, 0, 1] as $i => $inputs) {
    $c = new FrameCounters();
    $c->scrollInputs = $inputs;
    $c->nodesBuilt = $i + 1;
    $c->recordNs = 6;
    if ($i === 2) {
        $c->imageLevels = 1;
        $c->imageLevelNs = 20;
    }
    $rows[] = $header + [
        'seq' => $i + 1, 'frame' => $i, 'window' => 1, 'startNs' => 100 * $i, 'quads' => 10,
        'passes' => 1, 'textLayouts' => 0, 'gcRuns' => 0, 'drawNs' => 80 + $i,
        'buildNs' => 10 + $i, 'layoutNs' => 10, 'otherNs' => 10, 'paintNs' => 50,
        'submitNs' => null, 'work' => get_object_vars($c),
    ];
}
$rows[] = $header + ['end' => 5, 'limit' => 10];
$report = FrameProfile::read($rows, 81, true);
$sets = $report['groups'][0]['workload'];
same([3, 1, 1], [$sets['scrollFirstTwo']['samples'], $sets['scrollLater']['samples'], $sets['imageLevel']['samples']], 'separate starts, later draws and image work');
same(2, $sets['scroll']['overBudget'], 'exclude the idle sample');
same(2, $sets['scroll']['p50']['nodesBuilt'], 'nearest-rank median');
same(3, $sets['imageLevel']['peak']['seq'], 'traceable peak');
$file = tempnam(sys_get_temp_dir(), 'work');
try {
    file_put_contents($file, json_encode($report));
    $d = ProfileDiagnosis::run($file);
    check($d['complete'] && in_array('frame_work_over_budget', array_column($d['findings'], 'type'), true), 'diagnostic points to scroll work');
    $a = ProfileInput::load($file);
    same(0, ProfileCompare::reports($a, $a, false)['groups'][0]['metrics']['scroll.p95.recordNs']['delta'], 'compare work');
} finally {
    unlink($file);
}
$rows[0]['work']['extra'] = 'private';
$rows[1]['work']['recordNs'] = 11;
$rows[2]['work']['imageLevelNs'] = 51;
$bad = FrameProfile::read($rows, null, true);
same(3, $bad['invalid'], 'reject unknown work fields and impossible durations');
check(!str_contains(json_encode($bad), 'private'), 'never echo untrusted values');