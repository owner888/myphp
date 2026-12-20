<?php

declare(strict_types=1);

namespace MyPHP;

/** A site's explicit permission decision. Dismiss does not remember a
 * deny on Chromium; system backends with a boolean callback deny either. */
enum PermissionDecision: int
{
    case Deny = 0;
    case Allow = 1;
    case Dismiss = 2;
}
