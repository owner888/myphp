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
    $c->nodesRebound = $i === 2 ? 12 : 0;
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
same([2, 5, 1], [$sets['scrollFirst']['samples'], $sets['scrollFirst']['peak']['seq'], $sets['scrollFirst']['overBudget']],
    'one first draw per run, including a single-draw run');
same(2, $sets['scroll']['overBudget'], 'exclude the idle sample');
same(2, $sets['scroll']['p50']['nodesBuilt'], 'nearest-rank median');
same(3, $sets['imageLevel']['peak']['seq'], 'traceable peak');
same(12, $sets['scroll']['p95']['nodesRebound'], 'rebound nodes separate from newly built nodes');
$legacy = $rows;
unset($legacy[2]['work']['nodesRebound']);
$oldWork = FrameProfile::read($legacy, 81, true)['groups'][0]['workload'];
check(!isset($oldWork['scroll']['p95']['nodesRebound']), 'no inferred recycling from older draws');
$file = tempnam(sys_get_temp_dir(), 'work');
try {
    file_put_contents($file, json_encode($report));
    $d = ProfileDiagnosis::run($file);
    check($d['complete'] && in_array('frame_work_over_budget', array_column($d['findings'], 'type'), true), 'diagnostic points to scroll work');
    $a = ProfileInput::load($file);
    same(0, ProfileCompare::reports($a, $a, false)['groups'][0]['metrics']['scroll.p95.recordNs']['delta'], 'compare work');
    same(84, $sets['scroll']['p99']['totalNs'], 'CPU tail excludes the idle draw');
    check(!isset($sets['scroll']['gpu']), 'no inferred Metal coverage from CPU traces');

    $planned = $rows;
    $planned[2]['work']['imageStarts'] = 1;
    $planned[2]['work']['imageStartNs'] = 3;
    $planned[3]['work']['imageAdvanceNs'] = 2;
    $planned[3]['work']['imageJoins'] = 1;
    $planned[3]['work']['imageJoinNs'] = 7;
    $staged = FrameProfile::read($planned, 81, true);
    $parts = $staged['groups'][0]['workload'];
    same([3, 4], [$parts['imageStart']['peak']['seq'], $parts['imageJoin']['peak']['seq']], 'submission and first read can be different draws');
    same([2, 7, 83], [$parts['imageJoin']['p50']['imageAdvanceNs'], $parts['imageJoin']['p50']['imageJoinNs'],
        $parts['imageJoin']['p50']['totalNs']], 'advance and join are inside draw time');
    file_put_contents($file, json_encode($staged));
    $parts = array_column(array_column(ProfileDiagnosis::run($file)['findings'], 'evidence'), 'part');
    check(in_array('imageStart', $parts, true) && in_array('imageJoin', $parts, true), 'diagnose both start and join');
    $queued = ProfileInput::load($file);
    same(0, ProfileCompare::reports($queued, $queued, false)['groups'][0]['metrics']['imageJoin.p95.imageJoinNs']['delta'],
        'compare first-read cost');
    unset($planned[3]['work']['imageJoins']);
    same(1, FrameProfile::read($planned, 81, true)['invalid'], 'reject partial preparation counters');
    unset($planned[3]['work']['imageStarts'], $planned[3]['work']['imageStartNs'],
        $planned[3]['work']['imageAdvanceNs'], $planned[3]['work']['imageJoinNs']);
    $older = FrameProfile::read($planned, 81, true);
    check(!isset($older['groups'][0]['workload']['all']['p50']['imageJoins']), 'no invented joins for older traces');

    $restored = $rows;
    $restored[2]['work']['paintImageRestores'] = 1;
    $restored[2]['work']['paintImageRestoreNs'] = 15;
    $loaded = FrameProfile::read($restored, 81, true);
    $part = $loaded['groups'][0]['workload']['paintImageRestore'];
    same([1, 15, 20, 82], [$part['samples'], $part['p50']['paintImageRestoreNs'], $part['p50']['imageLevelNs'],
        $part['p50']['totalNs']], 'a restore inside a level is not extra paint time');
    file_put_contents($file, json_encode($loaded));
    $signals = array_column(ProfileDiagnosis::run($file)['findings'], 'evidence');
    check(in_array('paintImageRestore', array_column($signals, 'part'), true), 'diagnose restored pixels');
    $restored[2]['work']['paintImageRestoreNs'] = 51;
    same(1, FrameProfile::read($restored, 81, true)['invalid'], 'restore cannot exceed paint');
    unset($restored[2]['work']['paintImageRestoreNs']);
    same(1, FrameProfile::read($restored, 81, true)['invalid'], 'reject a partial restore pair');
    unset($restored[2]['work']['paintImageRestores']);
    $older = FrameProfile::read($restored, 81, true);
    check(!isset($older['groups'][0]['workload']['all']['p50']['paintImageRestores']), 'no invented counts on older draws');

    $decode = $rows;
    $decode[3]['work']['buildImageDecodes'] = 1;
    $decode[3]['work']['buildImageDecodeNs'] = 9;
    $loaded = FrameProfile::read($decode, 79, true);
    $part = $loaded['groups'][0]['workload']['buildImageDecode'];
    same([1, 9, 83], [$part['samples'], $part['p50']['buildImageDecodeNs'], $part['p50']['totalNs']],
        'build decode is nested, not added to elapsed time');
    file_put_contents($file, json_encode($loaded));
    $signals = array_column(ProfileDiagnosis::run($file)['findings'], 'evidence');
    check(in_array('buildImageDecode', array_column($signals, 'part'), true), 'attribute the cold build separately from image levels');
    unset($decode[3]['work']['buildImageDecodes']);
    same(1, FrameProfile::read($decode, 79, true)['invalid'], 'reject a partial decode counter pair');
    $slides = $rows;
    foreach ($slides as $i => $row) {
        unset($slides[$i]['work']['buildImageDecodes'], $slides[$i]['work']['buildImageDecodeNs']);
    }
    $slides[0]['work']['slideForward'] = 1;
    $slides[3]['work']['slideBack'] = 2;
    $motion = FrameProfile::read($slides, 79, true);
    $parts = $motion['groups'][0]['workload'];
    same([1, 4], [$parts['slideForward']['peak']['seq'], $parts['slideBack']['peak']['seq']], 'separate slide directions');
    same(1, $parts['slideBack']['samples'], 'multiple passes still count as one draw');
    same(0, $parts['slideBack']['p95']['scrollInputs'], 'a slide is not a scroll delta');
    file_put_contents($file, json_encode($motion));
    $signals = array_column(ProfileDiagnosis::run($file)['findings'], 'evidence');
    check(in_array('slideBack', array_column($signals, 'part'), true), 'diagnose return animation work');
    $slideInput = ProfileInput::load($file);
    same(0, ProfileCompare::reports($slideInput, $slideInput, false)['groups'][0]['metrics']['slideBack.p95.nodesBuilt']['delta'],
        'compare nodes built on returns');
    unset($slides[0]['work']['slideForward']);
    same(1, FrameProfile::read($slides, 79, true)['invalid'], 'reject a partial slide counter pair');

    $touch = $rows;
    foreach ($touch as $i => $row) {
        unset($touch[$i]['work']['slideForward'], $touch[$i]['work']['slideBack']);
    }
    $touch[0]['work']['touchDowns'] = 1;
    $touch[3]['work']['scrollEnds'] = 1;
    $events = FrameProfile::read($touch, 79, true);
    $parts = $events['groups'][0]['workload'];
    same([1, 4], [$parts['touchDown']['peak']['seq'], $parts['scrollEnd']['peak']['seq']], 'contact and release have independent peaks');
    same(4, $parts['scroll']['samples'], 'contact can share a delta but release alone is not movement');
    file_put_contents($file, json_encode($events));
    $signals = array_column(ProfileDiagnosis::run($file)['findings'], 'evidence');
    check(in_array('touchDown', array_column($signals, 'part'), true) && in_array('scrollEnd', array_column($signals, 'part'), true),
        'diagnose boundary overruns separately from input runs');
    foreach ($touch as $i => $row) {
        unset($touch[$i]['work']['touchDowns'], $touch[$i]['work']['scrollEnds']);
    }
    $previous = FrameProfile::read($touch, 79, true);
    check($previous['complete'] && !isset($previous['groups'][0]['workload']['touchDown']), 'no synthetic events for older reports');
    $touch[0]['work']['touchDowns'] = 1;
    same(1, FrameProfile::read($touch, 79, true)['invalid'], 'reject an incomplete event counter pair');

    $timed = $rows;
    foreach ([80, 15, 25, 8, 63] as $i => $ns) {
        $timed[$i]['threadCpuNs'] = $ns;
    }
    $cpu = FrameProfile::read($timed, 81, true);
    $subset = $cpu['groups'][0]['workload']['scroll'];
    same([25, 80, 80], array_map(static fn($p) => $subset[$p]['threadCpuNs'], ['p50', 'p95', 'p99']),
        'thread time has its own distribution');
    same([84, 63], [$subset['peak']['drawNs'], $subset['peak']['threadCpuNs']], 'pair wall and thread clocks at the wall peak');
    file_put_contents($file, json_encode($cpu));
    $timedInput = ProfileInput::load($file);
    foreach ([[$a, $timedInput], [$timedInput, $a]] as [$left, $right]) {
        same('unavailable', ProfileCompare::reports($left, $right, false)['groups'][0]['metrics']['scroll.p95.threadCpuNs']['change'],
            'no zero imputation for old captures');
    }
    $peaks = array_filter(ProfileDiagnosis::run($file)['findings'], static fn($f) =>
        $f['type'] === 'frame_work_over_budget' && $f['evidence']['part'] === 'scrollFirstTwo');
    same(63, reset($peaks)['evidence']['peakThreadCpuNs'], 'diagnose the same draw, not the largest CPU sample');
    unset($timed[1]['threadCpuNs']);
    $partial = FrameProfile::read($timed, 81, true)['groups'][0]['workload'];
    check(!isset($partial['scroll']['p95']['threadCpuNs']) && isset($partial['scrollLater']['p95']['threadCpuNs']),
        'only fully sampled subsets get CPU percentiles');
    $timed[0]['threadCpuNs'] = -1;
    $timed[1]['threadCpuNs'] = 'private';
    same(2, FrameProfile::read($timed, 81, true)['invalid'], 'thread time must be a nonnegative integer');

    $metal = $rows;
    foreach ($metal as $i => $event) {
        $metal[$i]['v'] = 3;
        if (isset($event['seq'])) {
            $ns = [60, 125, null, 600, 70][$i];
            $metal[$i]['gpuStatus'] = $ns === null ? 'unchanged' : 'measured';
            $metal[$i]['gpuNs'] = $ns;
        }
    }
    $profile = FrameProfile::read($metal, 100, true);
    $parts = $profile['groups'][0]['workload'];
    $gpu = $parts['scroll']['gpu'];
    same([3, 70, 125, 125, 1, 2], [$gpu['samples'], $gpu['p50Ns'], $gpu['p95Ns'], $gpu['p99Ns'],
        $gpu['overBudget'], $gpu['worst']['seq']], 'use only measured input draws; idle peak excluded');
    same(['measured' => 3, 'unchanged' => 1], $gpu['statuses'], 'coverage includes skipped draws');
    $none = $parts['scrollLater']['gpu'];
    same([0, null, null, null, null, null], [$none['samples'], $none['p50Ns'], $none['p95Ns'], $none['p99Ns'],
        $none['overBudget'], $none['worst']], 'no synthetic zeros');
    same(0, $parts['scroll']['overBudget'], 'GPU never charged to CPU');
    file_put_contents($file, json_encode($profile));
    $signals = array_column(ProfileDiagnosis::run($file)['findings'], 'evidence', 'type');
    same('scrollFirstTwo', $signals['gpu_work_over_budget']['part'], 'GPU-only overrun is localized');
    check(!isset($signals['frame_work_over_budget']), 'no CPU overrun');
    $current = ProfileInput::load($file);
    same([2, 70, 0], [$parts['scrollFirst']['gpu']['samples'], $parts['scrollFirst']['gpu']['p95Ns'],
        $parts['scrollFirst']['gpu']['overBudget']], 'the second GPU draw is not part of scrollFirst');
    $legacy = $profile;
    unset($legacy['groups'][0]['workload']['scrollFirst']);
    file_put_contents($file, json_encode($legacy));
    $metrics = ProfileCompare::reports(ProfileInput::load($file), $current, false)['groups'][0]['metrics'];
    same(0, $metrics['scrollFirst.p95.nodesBuilt']['delta'], 'recover first draws before comparing older reports');
    foreach ($parts as $name => $_) {
        unset($legacy['groups'][0]['workload'][$name]['gpu'], $legacy['groups'][0]['workload'][$name]['p99']);
    }
    file_put_contents($file, json_encode($legacy));
    $metrics = ProfileCompare::reports(ProfileInput::load($file), $current, false)['groups'][0]['metrics'];
    same(0, $metrics['scroll.gpu.p99Ns']['delta'], 'rebuild legacy GPU tail from validated frames');
    same('unavailable', $metrics['scrollLater.gpu.p95Ns']['change'], 'no false speedup with no samples');
    $profile['groups'][0]['workload']['scroll']['gpu']['samples']++;
    file_put_contents($file, json_encode($profile));
    $rejected = false;
    try {
        ProfileInput::load($file);
    } catch (\RuntimeException) {
        $rejected = true;
    }
    check($rejected, 'do not trust altered subset summaries');
} finally {
    unlink($file);
}
$rows[0]['work']['extra'] = 'private';
$rows[1]['work']['recordNs'] = 11;
$rows[2]['work']['imageLevelNs'] = 51;
$bad = FrameProfile::read($rows, null, true);
same(3, $bad['invalid'], 'reject unknown work fields and impossible durations');
check(!str_contains(json_encode($bad), 'private'), 'never echo untrusted values');