<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Content, Context};

// The owner records intent, not the sheet's subtree or its keyboard focus.
$s = (object) ['mount' => true, 'open' => false, 'second' => false, 'builds' => 0, 'width' => 320, 'alert' => false];
$owner = new Headless(static function () use ($s) {
    $source = \Text('Document');
    if (!$s->mount) {
        return $source;
    }
    $width = $s->width;
    return $source->sheet(isPresented: $s->open, content: static function () use ($s, $width) {
        ++$s->builds;
        return \Text('Editor')->frame(width: $width, height: 180)->interactiveDismissDisabled()
            ->alert('Inside', $s->alert);
    })->sheet(isPresented: $s->second, content: static fn() => \Text('Second'))->environment(locale: 'zh-Hans');
});
$owner->rt->nativeSheets = true;
$owner->frame();
check(!$owner->rt->sheet && !$s->builds, 'no hidden native content');
$s->open = $s->second = true;
$owner->frame();
$first = $owner->rt->sheet;
check($first?->shown && !$s->builds && !$owner->byText('Editor'), 'only the child builds its content');
$child = new Headless(static function (Context $c) use ($owner, $s): void {
    $s->locked = $owner->rt->sheet->renderSheet($c)?->dismissDisabled;
});
$child->rt->nativeDialogs = true;
$s->alert = true;
$root = $child->frame();
check($s->locked && $child->byText('Editor') && !$child->byText('Second'), 'first request wins and carries dismissal policy');
same([320.0, 180.0], [$root->mw, $root->mh], 'sheet reports ideal content size, not parent bounds');
same('zh-Hans', $child->rt->dialog?->locale, 'nested alert inherits the presenting locale');
check(!$owner->rt->dialog && $s->open, 'nested alert belongs to the child only');
$s->width = 420;
$owner->frame();
check($owner->rt->sheet !== $first && $first->sameBinding($owner->rt->sheet), 'new builder, stable binding');
same(420.0, $child->frame()->mw, 'adopts updated captured value');
$s->open = false;
$owner->frame();
check(!$first->sameBinding($owner->rt->sheet) && $s->second, 'independent replacement');
$s->mount = false;
$owner->frame();
same(null, $owner->rt->sheet, 'no request after unmount');

$owner = new Headless(static function (Context $c) use ($s): void {
    Content::render(static function () use ($c, $s) {
        $source = \Text('Document');
        if ($c->runtime->pass === 0) {
            $c->runtime->changed();
            $source->sheet(isPresented: $s->second, content: static fn() => \Text('Intermediate'));
        }
        return $source;
    }, $c);
});
$owner->rt->nativeSheets = true;
$owner->frame(1);
check($owner->rt->passes > 1 && !$owner->rt->sheet && $s->second, 'intermediate request cannot create a window');

$owner = new Headless(static fn() => \Text('Document')->fullScreenCover(
    isPresented: $s->second, content: static fn() => \Text('Cover'),
));
$owner->rt->nativeSheets = true;
$owner->frame();
check(!$owner->rt->sheet && $owner->byText('Cover'), 'fullScreenCover remains an in-window presentation');
