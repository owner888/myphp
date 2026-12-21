<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

/** One credential or "never saved" entry read from Chromium's per-profile ProfilePasswordStore. */
final class PasswordEntry
{
    public function __construct(
        public readonly string $url,
        public readonly string $signonRealm,
        public readonly string $username,
        #[\SensitiveParameter]
        public readonly string $password,
        public readonly string $note = '',
        public readonly string $usernameElement = '',
        public readonly string $passwordElement = '',
        public readonly bool $blockedByUser = false,
        public readonly int $dateCreatedMs = 0,
        public readonly int $dateLastUsedMs = 0,
        public readonly int $dateModifiedMs = 0,
    ) {}

    /** Stable UI identity matching Chromium's StoredCredential primary key fields. */
    public function key(): string
    {
        return hash('sha256', implode("\0", [
            $this->blockedByUser ? '1' : '0',
            $this->signonRealm,
            $this->url,
            $this->username,
            $this->usernameElement,
            $this->passwordElement,
        ]));
    }

    /** Display hostname for grouping and search. */
    public function host(): string
    {
        $host = parse_url($this->url, PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            return strtolower($host);
        }
        $realmHost = parse_url($this->signonRealm, PHP_URL_HOST);
        return is_string($realmHost) && $realmHost !== '' ? strtolower($realmHost) : $this->signonRealm;
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        return new self(
            url: is_string($row['url'] ?? null) ? $row['url'] : '',
            signonRealm: is_string($row['signonRealm'] ?? null) ? $row['signonRealm'] : '',
            username: is_string($row['username'] ?? null) ? $row['username'] : '',
            password: is_string($row['password'] ?? null) ? $row['password'] : '',
            note: is_string($row['note'] ?? null) ? $row['note'] : '',
            usernameElement: is_string($row['usernameElement'] ?? null) ? $row['usernameElement'] : '',
            passwordElement: is_string($row['passwordElement'] ?? null) ? $row['passwordElement'] : '',
            blockedByUser: !empty($row['blockedByUser']),
            dateCreatedMs: (int) ($row['dateCreatedMs'] ?? 0),
            dateLastUsedMs: (int) ($row['dateLastUsedMs'] ?? 0),
            dateModifiedMs: (int) ($row['dateModifiedMs'] ?? 0),
        );
    }
}
