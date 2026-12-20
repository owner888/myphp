<?php

declare(strict_types=1);

namespace MyPHP;

/** What a page asks for, which the window's permission handler decides. */
final class PermissionRequest
{
    /** The permissions (the reference implementation's Permission…). */
    public const
        CAMERA = 'camera',
        MICROPHONE = 'microphone',
        GEOLOCATION = 'geolocation',
        NOTIFICATIONS = 'notifications'
    ;
    /**
     * A page reaching devices of the local network, and one reaching this device's own services (localhost): Chromium's
     * Local Network Access permissions, under the names pages know them by. Chromium asks when a public page reaches
     * for either, or a page of the local network for this device; a page the user opens there is not asked about.
     */
    public const LOCAL_NETWORK = 'local-network', LOOPBACK_NETWORK = 'loopback-network';

    public function __construct(
        /** @var list<string> the permissions asked for together, as the camera and the microphone of a video call */
        public readonly array $permissions,
        /** The origin of the page asking, as "https://example.com". */
        public readonly string $origin,
    ) {}
}
