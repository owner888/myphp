<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Content, Context, Node, Role, Router, Theme};

$root = new Router();
$s = (object) ['tab' => 0, 'builds' => 0, 'reads' => 0, 'hidden' => true];
$h = new Headless(static function (Context $c) use ($root, $s): void {
    $c->safeArea = $c->windowSafeArea = [47.0, 0.0, 34.0, 0.0];
    Content::render(static fn() => TabView($s->tab)(
        Tab('Home', value: 0)(NavigationStack($root)(static function () use ($s) {
            $s->builds++;
            return Text('Start')->navigationTitle('Root')
                ->toolbarVisibility($s->hidden ? \Visibility::hidden : \Visibility::visible, for: \ToolbarPlacement::navigationBar);
        })->navigationDestination('/detail', static fn() => GeometryReader(static function ($g) use ($s) {
            $s->reads++;
            return ScrollView()(Text('Body'))->navigationBarTitleDisplayMode(\TitleDisplayMode::inline);
        })->navigationTitle('Detail')->toolbarVisibility(\Visibility::hidden, for: \ToolbarPlacement::tabBar))),
        Tab('Other', value: 1)(Text('Other')),
    ), $c);
}, 393, 852);
$h->rt->touch = true;
$h->theme = Theme::phone(false);
$now = 1000000000000;
$h->rt->clock = static function () use (&$now) { return $now; };
$find = static function ($what) use ($h): ?Node {
    $q = [$h->root];
    while ($n = array_shift($q)) {
        if (is_string($what) ? ($n->kind === Node::RICH ? $n->plainText() : $n->text) === $what : $n->role === $what) {
            return $n;
        }
        array_push($q, ...$n->kids);
    }
    return null;
};
$h->frame(1);
same(1, $s->builds, 'a hidden first page builds once');
same(0.0, $find('Start')?->y, 'hidden page starts at the top edge');
$h->frame(4);
check($root->entry()->navBarHidden && $find('Root') === null, 'memo hit restores hidden navigation');
same(1, $s->builds, 'closure stays retained');
$bar = $find(Role::TAB_LIST);
$barY = $bar->y;
$start = $find('Start')->y;
$root->push('/detail');
$h->frame(1);
same($start, $find('Start')?->y, 'push preserves root top');
same(91.0, $find('Body')?->y, 'detail starts under its own bar');
same($barY, $find(Role::TAB_LIST)?->y, 'tab bar starts visible');
$now += 100000000;
$h->frame(1);
check(($find('Detail')?->x ?? 0) > 196, 'bar moves with its own page');
same($start, $find('Start')?->y, 'outgoing root stays put vertically');
$tab = $find(Role::TAB_LIST);
check($tab !== null && $tab->y > $barY && $tab->y < 852, 'tab bar slides out');
$reads = $s->reads;
$now += 30000000;
$h->frame(1);
same(1, $h->rt->passes, 'no extra pass on horizontal motion');
same($reads, $s->reads, 'unchanged GeometryReader content retained during the slide');
$now += 2000000000;
$h->frame(2);
same(null, $find(Role::TAB_LIST), 'hidden at rest');
same(91.0, $find('Body')?->y, 'no vertical jump at rest');
$root->back();
$h->frame(1);
same($start, $find('Start')?->y, 'pop preserves root top');
same(91.0, $find('Body')?->y, 'outgoing detail keeps its own top');
$now += 100000000;
$h->frame(1);
$tab = $find(Role::TAB_LIST);
check($tab !== null && $tab->y > $barY && $tab->y < 852, 'tab bar slides back');
$now += 2000000000;
$h->frame(2);
same($barY, $find(Role::TAB_LIST)?->y, 'tab bar settles at the original inset');
$s->hidden = false;
$h->frame(1);
check($find('Root') !== null, 'reactive visibility change still updates');
