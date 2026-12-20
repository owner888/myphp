<?php

declare(strict_types=1);

namespace MyPHP;

/** Chromium's resolved site policy; OS/embedding checks may still deny a
 * capability, and a previously active stream is not stopped by a reset. */
enum SitePermissionState: string
{
    case Default = 'default';
    case Allow = 'allow';
    case Block = 'block';
    case Ask = 'ask';
    case Unknown = 'unknown';
}
