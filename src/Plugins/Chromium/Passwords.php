<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

use Closure;

/** Trusted application facade for Chromium's per-profile Password Manager store, preferences, and OS biometric re-auth. */
final class Passwords
{
    /** True when the loaded Chromium framework exposes the MyPHP password manager bridge (cef-158.0.7-codecs-3+). */
    public static function isSupported(): bool
    {
        return Runtime::passwordsSupported();
    }

    /** Reads Chromium's credentials_enable_service and credentials_enable_autosignin preferences for a persistent profile.
     * @return array{offerToSave: bool, autoSignIn: bool} */
    public static function getPrefs(?string $profileId = null): array
    {
        return Runtime::passwordsGetPrefs($profileId);
    }

    /** Updates Chromium's credentials_enable_service and credentials_enable_autosignin preferences for a persistent profile. */
    public static function setPrefs(?string $profileId, bool $offerToSave, bool $autoSignIn): bool
    {
        return Runtime::passwordsSetPrefs($profileId, $offerToSave, $autoSignIn);
    }

    /** Lists all saved credentials and blocklisted sites for a persistent profile (null = default profile).
     * @param Closure(?list<PasswordEntry>): void $done */
    public static function list(?string $profileId, Closure $done): bool
    {
        return Runtime::passwordsList($profileId, $done);
    }

    /** Adds a new credential to a persistent profile's encrypted Chromium Login Data store.
     * @param ?Closure(bool): void $done */
    public static function add(
        ?string $profileId,
        string $url,
        string $username,
        #[\SensitiveParameter]
        string $password,
        string $note = '',
        ?string $signonRealm = null,
        ?Closure $done = null,
    ): bool {
        return Runtime::passwordsAdd($profileId, $url, $username, $password, $note, $signonRealm, $done);
    }

    /** Updates an existing saved credential in a persistent profile's Chromium store.
     * @param ?Closure(bool): void $done */
    public static function update(
        ?string $profileId,
        PasswordEntry $entry,
        string $newUsername,
        #[\SensitiveParameter]
        string $newPassword,
        string $newNote = '',
        ?Closure $done = null,
    ): bool {
        return Runtime::passwordsUpdate($profileId, $entry, $newUsername, $newPassword, $newNote, $done);
    }

    /** Deletes a saved credential or removes a blocklisted ("never saved") site from a persistent profile.
     * @param ?Closure(bool): void $done */
    public static function remove(?string $profileId, PasswordEntry $entry, ?Closure $done = null): bool
    {
        return Runtime::passwordsRemove($profileId, $entry, $done);
    }

    /** Prompts macOS Touch ID / device password (LAContext LAPolicyDeviceOwnerAuthentication) before revealing/exporting secrets.
     * @param Closure(bool): void $done */
    public static function authenticate(string $reason, Closure $done): bool
    {
        return Runtime::authenticateUser($reason, $done);
    }
}
