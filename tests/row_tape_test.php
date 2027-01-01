<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{DisplayList, Painter, RowTape, Theme};

// A list that scrolls draws its rows from what they drew before, moved by whole pixels (RowTape). Two copies of a list take
// the same scrolls, one with tapes and one painting each row anew: what they draw has to be the same.
(function (): void {
    $card = static fn(int $i) => VStack(alignment: \HorizontalAlignment::leading, spacing: 6)(
        Text("Row $i of the list")->font(\Font::headline),
        HStack(spacing: 6)(
            Text("Tag $i")->padding(6)->background(\Color::green)->clipShape(RoundedRectangle(cornerRadius: 6)),
            Text('Done')->padding(6)->background(\Color::blue)->clipShape(Capsule()),
        ),
    )->padding(12)->frame(maxWidth: INF, alignment: \Alignment::leading)
        ->background(\Color::white)->cornerRadius(14)->shadow(color: \Color::black->opacity(0.1), radius: 8, x: 0, y: 4);
    $make = static function () use ($card): Headless {
        $rows = static fn() => ScrollView()(LazyVStack(spacing: 12)(...array_map(
            static fn(int $i) => Button(action: static fn() => null, label: $card($i))->buttonStyle(\ButtonStyle::plain),
            range(1, 60),
        ))->padding(16));
        $h = new Headless(static fn() => VStack()($rows), 360, 640);
        $h->theme = Theme::phone(false);
        $h->rt->touch = $h->rt->touchMode = $h->rt->wholePixels = $h->paints = true;
        $h->rt->cancelTouchPress();
        $h->frame(4);
        return $h;
    };
    /** Paints the frame again on the pixels of a phone, of which the harness has none. */
    $paint = static function (Headless $h, float $scale, bool $tapes): DisplayList {
        $list = $h->painted();
        $list->reset();
        $list->pixels = $scale;
        $list->noTapes = !$tapes;
        $list->pushClip(0, 0, 360, 640);
        $list->cull = $h->rt->painting = true;
        try {
            Painter::paint($h->root, $list, $h->metrics, $h->theme, $h->rt);
        } finally {
            $list->cull = $h->rt->painting = false;
        }
        return $list;
    };
    $tapes = static function (Headless $h): int {
        $n = 0;
        foreach (new \ReflectionProperty($h->rt, 'memos')->getValue($h->rt) as $m) {
            $n += ($m['tape'] ?? null) instanceof RowTape ? 1 : 0;
        }
        return $n;
    };
    /** What shows: each quad within its clip, and the mask it is drawn through in place of its entry. Shadows aside, whose bands follow what the view cuts. */
    $seen = static function (DisplayList $q): array {
        $f = unpack('g*', $q->copyOut(0, $q->n));
        $maps = unpack('g*', $q->transformBytes());
        $out = [];
        for ($i = 0; $i < $q->n; $i++) {
            $k = ($i * 16) + 1;
            if ($f[$k + 9] < 0) {
                continue;
            }
            $entry = intdiv((int) $f[$k + 9], 32);
            $kind = (int) $f[$k + 9] % 32;
            $bottom = min($f[$k + 1] + $f[$k + 3], $f[$k + 13] + $f[$k + 15]);
            if ($kind === 15 || $bottom - max($f[$k + 1], $f[$k + 13]) < 1e-3) {
                continue;
            }
            $row = array_slice($f, $k - 1, 16);
            $row[9] = (float) $kind;
            $out[] = $entry === 0 ? $row : [...$row, ...array_slice($maps, $entry * 16, 16)];
        }
        return $out;
    };
    $platform = getenv('MYPHP_PLATFORM');
    putenv('MYPHP_PLATFORM=android');
    try {
        foreach ([2.0, 2.625, 2.75, 3.5] as $scale) {
            [$a, $b] = [$make(), $make()];
            mt_srand(5);
            $differ = $taped = $quads = 0;
            for ($i = 0; $i < 90; $i++) {
                $by = mt_rand($i < 60 ? -40 : -20, $i < 60 ? 5 : 40) / $scale;
                foreach ([$a, $b] as $h) {
                    $h->input->push(['scroll', 180.0, 300.0, 0.0, $by, true, false]);
                    $h->frame(1);
                }
                $x = $seen($paint($a, $scale, true));
                $y = $seen($paint($b, $scale, false));
                $quads += count($y);
                $taped += $tapes($a);
                $same = count($x) === count($y);
                foreach ($same ? $y : [] as $q => $row) {
                    foreach ($row as $z => $v) {
                        if (abs($v - $x[$q][$z]) <= 2e-4) {
                            continue;
                        }
                        $same = false;
                        break 2;
                    }
                }
                $differ += $same ? 0 : 1;
            }
            same(0, $differ, "frames that differ at $scale");
            check($taped > 200 && $quads > 3000, "rows came from tapes at $scale ($taped tapes, $quads quads)");
            same(0, $tapes($b), 'the other list has none');
        }

        // Between two pixels, in another clip, size, opacity or theme a row is painted, not replayed.
        $h = $make();
        $h->input->push(['scroll', 180.0, 300.0, 0.0, -20.0, true, false]);
        $h->frame(1);
        $paint($h, 2.0, true);
        $memos = new \ReflectionProperty($h->rt, 'memos')->getValue($h->rt);
        $m = array_find($memos, static fn(array $m): bool => ($m['tape'] ?? null) instanceof RowTape && $m['node']->y > 50 && $m['node']->y < 400);
        check($m !== null, 'a row with a tape');
        [$n, $tape] = [$m['node'], $m['tape']];
        $list = $h->painted();
        $try = static function (?\Closure $change = null) use ($list, $tape, $n, $h): bool {
            $list->reset();
            $list->pixels = 2.0;
            $list->pushClip(0, 0, 360, 640);
            $at = [$n->x, $n->y, $n->w, $n->h];
            $theme = ($change === null ? null : $change($list, $n)) ?? $h->theme;
            $drawn = $tape->draw($n, $list, $h->metrics, $theme);
            check($drawn === ($list->n > 0), 'nothing is drawn of a row that is not');
            [$n->x, $n->y, $n->w, $n->h] = $at;
            return $drawn;
        };
        check($try(), 'where it was');
        foreach ([
            'half a pixel away' => static function (DisplayList $l, $n): void { $n->y += 0.25; },
            'sideways' => static function (DisplayList $l, $n): void { $n->x += 1; },
            'another width' => static function (DisplayList $l, $n): void { $n->w += 1; },
            'another height' => static function (DisplayList $l, $n): void { $n->h += 1; },
            'another clip' => static function (DisplayList $l, $n): void { $l->pushClip(0, 40, 360, 500); },
            'faded' => static function (DisplayList $l, $n): void { $l->setOpacity(0.5); },
            'another density' => static function (DisplayList $l, $n): void { $l->pixels = 3.0; },
            'another theme' => static fn(DisplayList $l, $n): Theme => Theme::phone(true),
        ] as $what => $change) {
            check(!$try($change), "$what: painted anew");
        }
        check($try(static function (DisplayList $l, $n): void { $n->y -= 31.5; }), 'whole pixels away');
    } finally {
        putenv($platform === false ? 'MYPHP_PLATFORM' : "MYPHP_PLATFORM=$platform");
    }
})();
