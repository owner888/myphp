<?php

declare(strict_types=1);

namespace MyPHP\Platform\iOS;

use MyPHP\Native\iOS;
use MyPHP\{Platform, RunLoop, Session};

/** @internal Identified WKWebsiteDataStore partitions, never the app's default store. */
final class NamedStore implements Platform\DataStore
{
    private static int $next = 1;
    private bool $clearing = false;

    public function __construct(
        private readonly string $id,
    ) {
        if ($id === '') {
            throw new Platform\Unsupported('A persistent iOS website store needs a name');
        }
    }

    public function bind(bool $scriptless): string
    {
        if ($this->clearing) {
            throw new \LogicException('Website data removal is in progress');
        }
        return $this->identifier($scriptless);
    }

    private function identifier(bool $scriptless): string
    {
        // Never expose a scriptless store to page scripts after a system upgrade.
        return Session::id(($scriptless ? 'ios-scriptless:' : 'ios-standard:') . $this->id);
    }

    public function clear(): void
    {
        RunLoop::task();
        if ($this->clearing) {
            throw new \LogicException('Website data removal is in progress');
        }
        $this->clearing = true;
        try {
            $ffi = iOS::ffi();
            foreach ([true, false] as $scriptless) {
                $ticket = self::$next++;
                if (!$ffi->myphp_ios_clear_named_store($ticket, $this->identifier($scriptless))) {
                    throw new Platform\Unsupported('Named iOS website data removal unavailable');
                }
                RunLoop::await(static function () use ($ffi, $ticket): bool {
                    $result = $ffi->myphp_ios_store_cleared($ticket);
                    if ($result < 0) {
                        throw new \RuntimeException('Unable to clear deferred iOS download');
                    }
                    return $result !== 0;
                });
            }
        } finally {
            $this->clearing = false;
        }
    }

    public function close(): void {}
}
