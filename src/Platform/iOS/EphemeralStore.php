<?php

declare(strict_types=1);

namespace MyPHP\Platform\iOS;

use MyPHP\Native\iOS;
use MyPHP\Platform;

/** @internal One generation of an isolated Session. IDs are never reused. */
final class EphemeralStore implements Platform\DataStore
{
    private static int $next = 1;
    private int $id = 0;
    private ?bool $scriptless = null;
    private bool $closed = false;

    public function bind(bool $scriptless): int
    {
        if ($this->closed || $this->scriptless !== null && $this->scriptless !== $scriptless) {
            throw new Platform\Unsupported('An isolated iOS session needs a single live script policy');
        }
        $this->scriptless = $scriptless;
        return $this->id ?: ($this->id = self::$next++);
    }

    public function close(): void
    {
        $this->closed = true;
        if ($this->id !== 0) {
            iOS::ffi()->myphp_ios_drop_web_store($this->id);
            $this->id = 0;
        }
    }
}
