<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Content;
use MyPHP\UI\Context;
use MyPHP\UI\Theme;
use MyPHP\WindowOptions;

[$view, $state] = Headless::load('glass-benchmark');
$options = new WindowOptions(onAndroidFrame: $state->frame(...));
$sample = $options->onAndroidFrame;
$sample(1_000_000_000, 100, 100);
$sample(1_500_000_000, 2, 3);
$sample(2_000_000_000, 4, 5);
same(
    [2.0, 3.0, 4.0],
    $state->samples[0][0],
    'successful swaps per second; mean GL and swap times exclude the first swap',
);
$sample(2_100_000_000, 90, 90);
$state->live = true;
$sample(2_400_000_000, 90, 90);
$sample(3_000_000_000, 1, 2);
$sample(3_600_000_000, 1, 2);
check(
    abs($state->samples[0][1][0] - (2 / 1.2)) < 1e-6 && array_slice($state->samples[0][1], 1) === [1.0, 2.0],
    'actual elapsed time; switching mode drops the partial interval',
);
$state->pattern = 1;
$sample(3_900_000_000, 80, 80);
$sample(6_000_000_000, 80, 80);
check(!isset($state->samples[1]), 'no sample across an app suspension or a pattern switch');
$state->pattern = 0;
$state->live = false;

// Let Headless pick the host symbol backend before simulating Android material selection.
$phone = new Headless($view, 390, 844);
$platform = getenv('MYPHP_PLATFORM');
try {
    putenv('MYPHP_PLATFORM=android');
    $phone->rt->touch = true;
    $phone->rt->systemMaterials = false;
    $phone->rt->reduceMotion = true; // settle the switches immediately before comparing two static frames
    $phone->theme = Theme::phone(false);
    $phone->frame(3);
    same([], $phone->paint()->glass, 'Android bars use a single-pass surface by default');
    check(
        $phone->byText('3.00') !== null && $phone->byText('4.00') !== null,
        'both timing columns show the completed sample',
    );
    $phone->clickLabel('Live glass');
    $phone->frame(3);
    check($state->live, 'the benchmark enables glass at runtime');
    $list = $phone->paint();
    same(2, count($list->glass), 'one live tab capsule and one live navigation toolbar button');
    [$bar] = $list->glass[1];
    $y = $list->buf[($bar * 16) + 1] + 28;
    $behind = false;
    for ($k = 0; $k < ($bar * 16); $k += 16) {
        $b = $list->buf;
        if (
            $b[$k + 2] === 65.0
            && $b[$k + 3] === 65.0
            && $y >= $b[$k + 1]
            && $y < ($b[$k + 1] + $b[$k + 3])
            && $y < ($b[$k + 13] + $b[$k + 15])
        ) {
            $behind = true;
            break;
        }
    }
    check($behind, 'the 390 pt pattern draws six tiles across under the floating capsule, not above it');
    $phone->clickLabel('Motion');
    $phone->frame(3);
    check(!$state->motion && $state->samples === [], 'switching to a static workload clears incomparable readings');
    $cache = new \MyPHP\Native\GlBackdrop();
    $reuse = static function () use ($phone, $cache): bool {
        $list = $phone->paint();
        $passes = \MyPHP\Native\GlBackdrop::passes($list, 1170, 2532, 3, true);
        return $cache->reuse($list, $passes, [390, 844, 3, 1, 2532], [0, 0, 0, 1], 3, 0);
    };
    check(!$reuse(), 'the static workload starts cold');
    $phone->frame();
    check($reuse(), 'the next static frame can reuse both bar backgrounds');
    $sample(7_000_000_000, 1, 1);
    $sample(8_000_000_000, 1, 1);
    check(isset($state->samples[0][1]), 'static motion still measures swaps');
    $phone->clickLabel('Reset');
    $phone->frame(2);
    same([], $state->samples, 'reset clears both readings');
    $phone->clickLabel('Circles');
    $phone->frame(3);
    same(1, $state->pattern, 'the other workload is selectable');
    $phone->clickLabel('Live glass');
    $phone->frame(3);
    same([], $phone->paint()->glass, 'turning glass off restores the original surface');

    $selection = 0;
    $tabs = static function (Context $c) use (&$selection): void {
        Content::render(static fn() => TabView(selection: $selection)(
            Tab('Test', value: 0)(NavigationStack()(Text('Page')->toolbar(Button('Edit')))->androidBarGlass(false)),
            Tab('Other', value: 1, role: \TabRole::prominent)(Text('Other')),
        )->androidBarGlass(), $c);
    };
    $h = new Headless($tabs, 390, 844);
    $h->rt->touch = true;
    $h->rt->systemMaterials = false;
    $h->frame(3);
    same(2, count($h->paint()->glass), 'prominent tab and capsule use glass, nested NavigationStack can opt out');
    $tablet = new Headless($tabs, 768, 1024);
    $tablet->rt->touch = true;
    $tablet->rt->systemMaterials = false;
    $tablet->frame(3);
    same(1, count($tablet->paint()->glass), 'a portrait tablet samples its top tab capsule');
    $h->rt->systemMaterials = true;
    $h->frame(3);
    same([], $h->paint()->glass, 'system materials take precedence');
    same(3, count($h->rt->materialPlaces), 'native tab, prominent tab and toolbar material places remain intact');
} finally {
    putenv($platform === false ? 'MYPHP_PLATFORM' : 'MYPHP_PLATFORM=' . $platform);
}
