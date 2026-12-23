<?php

declare(strict_types=1);

namespace MyPHP\Platform\Android;

/** @internal Abort this frame before a failed JNI call becomes a cached empty line or glyph. */
final class TextFailure extends \RuntimeException {}
