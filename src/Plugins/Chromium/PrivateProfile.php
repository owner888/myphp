<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

use RuntimeException;

/** A single private window's ephemeral Chromium request context. Keep it
 * only in memory, share it among that window's pages, and close it when
 * the window closes. Not an identity to persist or restore. */
final class PrivateProfile
{
    private bool $closed = false;

    private function __construct(
        private readonly Runtime $runtime,
        private readonly string $id,
    ) {}

    /** Call inside App::go/whenReady; CEF initializes asynchronously. */
    public static function create(): self
    {
        $runtime = Runtime::current();
        $id = Profile::newId();
        try {
            $runtime->preparePrivateProfile($id);
        } catch (\Throwable $e) {
            try {
                $runtime->closePrivateProfile($id);
            } catch (\Throwable) {
                \MyPHP\Logger::warn('Private Chromium initialization cleanup could not be acknowledged', 'chromium');
            }
            throw $e;
        }
        return new self($runtime, $id);
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** Refuse further pages immediately; native ownership is released only
     * after every page using this context has acknowledged its close. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->runtime->closePrivateProfile($this->id);
        $this->closed = true;
    }

    /** @internal Runtime validates ownership before opening a page. */
    public function idFor(Runtime $runtime): string
    {
        if ($this->closed || $runtime !== $this->runtime) {
            throw new RuntimeException('Private Chromium context is closed or belongs to another runtime');
        }
        return $this->id;
    }
}
