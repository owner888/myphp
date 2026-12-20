<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

/** Persistent Chromium profile identities and engine-wide reset. System
 * WebViews and application settings are not affected by these operations. */
final class Profile
{
    /** Opaque stable profile ID; null in WebViewOptions selects the existing default. */
    public static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[a-f0-9]{32}$/D', $id) === 1;
    }

    /** Prepare a named context before creating its first WebView. Call from
     * App::go/whenReady: waits using a Fiber, never a nested native loop. */
    public static function prepare(string $id): void
    {
        Runtime::current()->prepareProfile($id);
    }

    /** Schedule a full profile reset on successful normal runtime shutdown.
     * Confirm with the user first, then request App::quit(). If quitting is
     * canceled, the request stays pending in this process; cancel explicitly
     * if it should no longer run. An abnormal exit never schedules deletion. */
    public static function resetOnQuit(): void
    {
        Runtime::current()->requestProfileReset(true);
    }

    /** Reset only this named store on successful shutdown; keep its ID. */
    public static function resetNamedOnQuit(string $id): void
    {
        Runtime::current()->requestNamedProfileReset($id, false);
    }

    /** Same disk removal, with a successful result authorizing the app to
     * remove its own catalog record. Default cannot be individually deleted. */
    public static function deleteNamedOnQuit(string $id): void
    {
        Runtime::current()->requestNamedProfileReset($id, true);
    }

    public static function namedResetResult(): ?NamedProfileResetResult
    {
        return Runtime::current()->namedProfileResetResult();
    }

    public static function ackNamedResetResult(string $token): void
    {
        Runtime::current()->ackNamedProfileResetResult($token);
    }

    public static function cancelResetOnQuit(): void
    {
        Runtime::current()->requestProfileReset(false);
    }

    public static function resetPending(): bool
    {
        return Runtime::current()->profileResetPending();
    }

    /** Consume the previous reset's result: true completed, false not
     * completed, null no result. The new app already has its own context. */
    public static function takeResetResult(): ?bool
    {
        return Runtime::current()->takeProfileResetResult();
    }
}
