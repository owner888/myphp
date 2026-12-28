<?php

// Only the two debug packagers call this, on their private copy of the framework loader.
declare(strict_types=1);

use MyPHP\UI\{FrameTrace, ViewTrace};

require dirname(__DIR__) . '/src/autoload.php';

[, $loader, $trace, $entry] = $argv;
if (!is_file($loader) || realpath($loader) === realpath(dirname(__DIR__) . '/src/autoload.php')
    || !preg_match('/^([1-9][0-9]{0,2})(:views)?(:gpu)?$/D', $trace, $match) || (int) $match[1] > FrameTrace::LIMIT) {
    throw new RuntimeException('Invalid phone trace configuration or staging loader');
}

// Both launchers load this file before app.php. Its directory moves with the device's hot-restart copy.
$setup = "\nputenv('MYPHP_FRAME_TRACE={$match[1]}');\n";
if (isset($match[3])) {
    $setup .= "putenv('MYPHP_FRAME_GPU=1');\n";
}
if (($match[2] ?? '') !== '') {
    if (!ViewTrace::validPath($entry) || basename($entry) !== $entry) {
        throw new RuntimeException('View tracing needs a simple PHP entry filename');
    }
    $setup .= "putenv('MYPHP_FRAME_VIEWS=' . dirname(__DIR__));\n";
    $setup .= 'putenv(' . var_export("MYPHP_FRAME_ENTRY=$entry", true) . ");\n";
}
if (file_put_contents($loader, $setup, FILE_APPEND) !== strlen($setup)) {
    throw new RuntimeException('Could not configure phone frame trace');
}
