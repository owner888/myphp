<?php

// Page::navigationHistory and restoreNavigationHistory (Chromium): the data: documents standing for restored entries,
// as Electron's navigationHistory.restore puts entries back: what one stands for, read back from its URL, and the
// navigations a restored history makes allowed though the page is untrusted.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Page;

$stubUrl = new \ReflectionMethod(Page::class, 'historyStubURL');
$stub = new \ReflectionMethod(Page::class, 'historyStub');
foreach ([
    ['https://example.com/a?b=1&c=<x>#d', 'A “quoted” </title> title'],
    ['https://例子.测试/路径',            ''],
    ['http://x.test/--%3E',               'end'],
] as [$url, $title]) {
    $doc = $stubUrl->invoke(null, $url, $title);
    check(str_starts_with($doc, 'data:text/html;charset=utf-8,'), "the document is HTML the host loads: $url");
    same(['url' => $url, 'title' => $title], $stub->invoke(null, $doc), "it stands for its page: $url");
    check(
        !str_contains(rawurldecode(substr($doc, strpos($doc, '--%3E'))), '</title> title'),
        'the title cannot close the document\'s title',
    );
}
same(null, $stub->invoke(null, 'https://example.com/'), 'a page of its own stands for nothing');
same(
    null,
    $stub->invoke(null, 'data:text/html;charset=utf-8,%3C!--myphp-history%3Anot-json--%3E'),
    'nor a document that only looks like one',
);
