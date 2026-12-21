<?php

declare(strict_types=1);

namespace MyPHP;

/** The user's choice for a PasswordPromptRequest: save/update (with optional edits), never for this site, or dismiss. */
final class PasswordPromptDecision
{
    public const DISMISS = 0;
    public const SAVE = 1;
    public const NEVER = 2;

    private function __construct(
        public readonly int $action,
        public readonly ?string $username = null,
        #[\SensitiveParameter]
        public readonly ?string $password = null,
    ) {}

    public static function save(?string $username = null, #[\SensitiveParameter] ?string $password = null): self
    {
        return new self(self::SAVE, $username, $password);
    }

    public static function never(): self
    {
        return new self(self::NEVER);
    }

    public static function dismiss(): self
    {
        return new self(self::DISMISS);
    }
}
