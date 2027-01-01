<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Platform\Android\ViewSheet;
use MyPHP\UI\Context;
use MyPHP\UI\Declarative\Presentation;

(function (): void {
    foreach ([[360, 800], [844, 390], [1024, 768]] as [$w, $h]) {
        $state = (object) ['open' => true, 'kind' => 'popover', 'width' => 280, 'mounted' => true];
        $parent = new Headless(static function () use ($state) {
            $view = \Text('Source');
            if (!$state->mounted) {
                return $view;
            }
            $width = $state->width;
            $content = static fn() => \Text('Details')->frame(width: $width, height: 180)
                ->presentationDetents([\PresentationDetent::large(), \PresentationDetent::medium()])
                ->interactiveDismissDisabled();
            return match ($state->kind) {
                'popover' => $view->popover($state->open, $content, \Edge::leading),
                'fullScreen' => $view->fullScreenCover($state->open, $content),
                default => $view->sheet($state->open, $content),
            };
        }, $w, $h);
        $parent->rt->nativeSheets = $parent->rt->touch = true;
        $parent->frame(1);
        $pop = $parent->rt->sheet;
        $anchor = $parent->rt->presentationAnchor($pop);
        check($pop?->kind === 'popover' && !$parent->byText('Details') && $anchor !== null,
            "mobile popover at $w: first frame has a visible anchor, no duplicate content");
        same('Source', $parent->find($pop->anchor)->text, 'attached to the source');
        $root = null;
        $child = new Headless(static function (Context $c) use ($parent, &$root): void {
            $root = $parent->rt->sheet->renderSheet($c);
        }, $w, $h);
        $child->rt->touch = true;
        $child->frame();
        same([280, 180], $pop->preferredSize, 'preferred bounds for the native controller');
        $options = ViewSheet::options($pop, $root, $anchor, true);
        same(['kind' => 'popover', 'locked' => true, 'anchor' => $anchor, 'size' => [280, 180],
            'edge' => 'leading', 'rtl' => true], $options, 'popover request excludes sheet style');
        $state->width = 344;
        $parent->frame();
        $child->frame();
        check($pop->sameBinding($parent->rt->sheet) && $parent->rt->sheet->preferredSize === [344, 180],
            'same binding receives changed content without losing identity');
        $state->kind = 'fullScreen';
        $parent->frame();
        $cover = $parent->rt->sheet;
        $pop->endController($cover);
        check($state->open && $cover?->kind === 'fullScreen' && !$pop->sameController($cover) && !$parent->byText('Details'),
            'a cover cannot inherit a popover controller, even with the same Boolean');
        $child->frame();
        same(['kind' => 'fullScreen', 'locked' => true], ViewSheet::options($cover, $root, null, false),
            'no anchoring, margins or sheet detents on covers');
        $state->kind = 'sheet';
        $parent->frame();
        $child->frame();
        same([['large', 1.0], ['medium', 0.5]], ViewSheet::options($parent->rt->sheet, $root, null, false)['detents'],
            'the Android window resolves stops against its current metrics');
        $state->mounted = false;
        $parent->frame();
        same(null, $parent->rt->sheet, 'unmounted modifier has no pending request');
    }
    $open = true;
    try {
        ViewSheet::options(new Presentation('sheet', $open),
            \Text('Invalid')->presentationDetents([\PresentationDetent::fraction(2)]), null, false);
        check(false, 'bad level reached Android');
    } catch (\InvalidArgumentException) {
        check(true, 'invalid detent rejected before JNI');
    }
})();
