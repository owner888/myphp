<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

/** The image request's current result. Both image and error are null in the empty phase. */
final class AsyncImagePhase
{
    public const empty = 'empty', success = 'success', failure = 'failure';

    /** @internal */
    public function __construct(
        public readonly ?ImageView $image,
        public readonly ?\Throwable $error,
        private readonly ?\Closure $restart = null,
    ) {}

    public string $state {
        get => $this->image !== null ? self::success : ($this->error !== null ? self::failure : self::empty);
    }

    /** MyPHP extension. Only restarts the failed request that produced this phase. */
    public function retry(): void
    {
        $this->restart?->__invoke();
    }
}
