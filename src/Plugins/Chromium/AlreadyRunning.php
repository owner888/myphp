<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

/** @internal CEF forwarded this launch to an existing instance; this process must exit. */
final class AlreadyRunning extends \RuntimeException {}
