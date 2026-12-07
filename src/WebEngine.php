<?php
declare(strict_types=1);

namespace MyPHP;

/** Engine of an embedded WebView. Chromium is an experimental local-document preview. */
enum WebEngine
{
    case System;
    case Chromium;
}
