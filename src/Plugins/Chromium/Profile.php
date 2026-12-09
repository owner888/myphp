<?php
declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

/** The preview's single persistent Chromium profile. System WebViews and
 * application settings are not affected by these operations. */
final class Profile
{
    /** Schedule a full profile reset on successful normal runtime shutdown.
     * Confirm with the user first, then request App::quit(). If quitting is
     * canceled, the request stays pending in this process; cancel explicitly
     * if it should no longer run. An abnormal exit never schedules deletion. */
    public static function resetOnQuit(): void { Runtime::current()->requestProfileReset(true); }
    public static function cancelResetOnQuit(): void { Runtime::current()->requestProfileReset(false); }
    public static function resetPending(): bool { return Runtime::current()->profileResetPending(); }

    /** Consume the previous reset's result: true completed, false not
     * completed, null no result. The new app already has its own context. */
    public static function takeResetResult(): ?bool { return Runtime::current()->takeProfileResetResult(); }
}
