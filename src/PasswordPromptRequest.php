<?php

declare(strict_types=1);

namespace MyPHP;

/** A Chromium password save or update prompt after form submission, delivered to Page::setPasswordPromptHandler(). */
final class PasswordPromptRequest
{
    public function __construct(
        /** Canonical origin (e.g. "https://example.com"). */
        public readonly string $origin,
        /** Submitted page URL. */
        public readonly string $url,
        /** Submitted username (may be empty for password-only logins). */
        public readonly string $username,
        /** Submitted password. Never logged by MyPHP. */
        #[\SensitiveParameter]
        public readonly string $password,
        /** True when updating an existing saved credential rather than saving a new one. */
        public readonly bool $isUpdate = false,
    ) {}
}
