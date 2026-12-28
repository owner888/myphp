<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\ViewTrace;

(static function (): void {
    $trace = new ViewTrace(__DIR__ . DIRECTORY_SEPARATOR);
    $state = State('private text');
    $left = static fn() => Text($state->value);
    $right = static fn() => Text('unchanged');
    $root = static fn() => VStack()($left, Computed($right));
    $h = new Headless($root);
    same(null, $h->rt->viewTrace, 'building normally does not collect source locations');
    $h->rt->viewTrace = $trace;
    $h->frame(1);
    $first = $trace->take();
    $sites = array_column($first['views'], null, 'line');
    same(3, count($sites), 'root, implicit and explicit computed closures');
    foreach ([$root, $left, $right] as $body) {
        $ref = new \ReflectionFunction($body);
        $site = $sites[$ref->getStartLine()];
        same(basename(__FILE__), $site['file'], 'only relative PHP file names');
        same($ref->getEndLine(), $site['endLine'], 'source extent');
        same($body === $root ? 'VStack' : 'Text', $site['view'], 'actual returned type');
        same(1, $site['calls'], 'one build, no observer duplicate');
    }
    check(!str_contains(json_encode($first), 'private text'), 'values do not enter a trace');
    $h->frame(1);
    same(['root'], array_column($trace->take()['views'], 'kind'), 'retained scopes were not invoked');
    $state->value = 'changed';
    $h->frame(1);
    $changed = array_column($trace->take()['views'], null, 'kind');
    same((new \ReflectionFunction($left))->getStartLine(), $changed['Computed']['line'], 'only the changed builder ran');
    same(2, count($changed), 'no stale sibling sample');
    same(['views' => [], 'omittedCalls' => 0], $trace->take(), 'clear between draws');

    $list = new Headless(static fn() => ListView([1, 2, 3])(static fn(int $i) => Text("Item $i")));
    $list->rt->viewTrace = $trace;
    $list->frame(1);
    $rows = array_column($trace->take()['views'], null, 'kind');
    same(3, $rows['ListView']['calls'], 'list rows aggregated by source');
    check($rows['ListView']['selfNs'] >= $rows['ListView']['maxNs'], 'peak call is not added again');
    $table = new Headless(static fn() => ScrollViewReader(static fn($proxy) => Table([1, 2, 3])(
        TableColumn('Value', static fn(int $i) => Text("Cell $i")),
    )));
    $table->rt->viewTrace = $trace;
    $table->frame(1);
    $cells = array_column($trace->take()['views'], null, 'kind');
    same('Table', $cells['ScrollViewReader']['view'], 'reader content attributed separately');
    same(3, $cells['TableColumn']['calls'], 'cell content aggregates, not its label or values');

    $fixture = (object) ['text' => 'nested'];
    $child = static function () use ($fixture) {
        usleep(2000);
        return Text($fixture->text);
    };
    $start = hrtime(true);
    $value = $trace->call('root', static fn() => $trace->call('Computed', $child));
    $wall = hrtime(true) - $start;
    $nested = $trace->take()['views'];
    same(2, count($nested), 'both nested calls recorded');
    check(array_sum(array_column($nested, 'selfNs')) <= $wall, 'nested calls do not count child time twice');
    check($value instanceof \MyPHP\UI\Declarative\Text, 'original result returned');
    try {
        $trace->call('root', static fn() => throw new \RuntimeException('expected'));
        check(false, 'builder errors must propagate');
    } catch (\RuntimeException $e) {
        same('expected', $e->getMessage(), 'original exception preserved');
    }
    $trace->take();
    $trace->call('Computed', $child);
    same(1, count($trace->take()['views']), 'trace survives exceptions');
    $weak = \WeakReference::create($child);
    unset($child);
    same(null, $weak->get(), 'source lookup never keeps a closure alive');

    $outside = new ViewTrace(__DIR__ . DIRECTORY_SEPARATOR . 'other' . DIRECTORY_SEPARATOR);
    $outside->call('root', $root);
    same(['views' => [], 'omittedCalls' => 1], $outside->take(), 'sources outside the selected root excluded');
    foreach (['/absolute.php', '../bad.php', 'src/../bad.php', 'C:/bad.php', "a\nb.php", 'x.txt'] as $file) {
        check(!ViewTrace::validPath($file), "unsafe source rejected: $file");
    }
    check(ViewTrace::validPath('src/页面/My View.php'), 'Unicode project paths supported');
    foreach ([
        static fn() => Text('A'),
        static fn() => Text('B'),
        static fn() => Text('C'),
        static fn() => Text('D'),
        static fn() => Text('E'),
        static fn() => Text('F'),
    ] as $item) {
        $trace->call('Computed', $item);
    }
    $limited = $trace->take();
    same(5, count($limited['views']), 'bounded per-draw sites');
    same(1, $limited['omittedCalls'], 'discarded calls reported');
    $costs = array_column($limited['views'], 'selfNs');
    rsort($costs);
    same($costs, array_column($limited['views'], 'selfNs'), 'heaviest sites first');
})();
