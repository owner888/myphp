<?php

// Packaged only by CefSdk::smokeBundle; the production host has no such symbol.
declare(strict_types=1);

function clickSyntheticFileInput(MyPHP\Page $page): void
{
    if (!$page->web instanceof MyPHP\Plugins\Chromium\LocalPage) {
        throw new RuntimeException('Expected Chromium fixture page');
    }
    static $ffi = null;
    $bundle = MyPHP\Native\Bundle::path() ?? throw new RuntimeException('File input smoke requires a bundle');
    $ffi ??= FFI::cdef(
        'int myphp_cef_test_file_input_click(uint64_t);',
        $bundle . '/Contents/Frameworks/myphp-cef-host.dylib',
    );
    if (!$ffi->myphp_cef_test_file_input_click($page->web->page->id)) {
        throw new RuntimeException('Synthetic file input click refused');
    }
}
