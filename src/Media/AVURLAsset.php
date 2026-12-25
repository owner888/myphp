<?php

declare(strict_types=1);

namespace MyPHP\Media;

use MyPHP\{Cookie, Cookies};

/** Local path or HTTP(S) URL. No network request until an item is prepared. */
final class AVURLAsset extends AVAsset
{
    /** @internal Per-asset HTTP settings, never shared between unrelated players. */
    public readonly ?string $userAgent;

    /** @internal Immutable snapshots; the app may reuse or mutate its Cookie objects. */
    public readonly array $httpCookies;

    /** @param array<string, mixed>|null $options AVURLAssetHTTPUserAgentKey (string), AVURLAssetHTTPCookiesKey (list of Cookie). */
    public function __construct(public readonly string $url, ?array $options = null)
    {
        if ($url === '' || str_contains($url, "\0")) {
            throw new \InvalidArgumentException('Expected a nonempty media URL or path');
        }
        $agent = null;
        $cookies = [];
        foreach ($options ?? [] as $key => $value) {
            if ($key === \AVURLAssetHTTPCookiesKey) {
                $cookies = self::snapshotCookies($value);
                continue;
            }
            if ($key !== \AVURLAssetHTTPUserAgentKey) {
                throw new \InvalidArgumentException('Unsupported AVURLAsset option');
            }
            if (!is_string($value) || $value === '' || trim($value) !== $value || preg_match('/[^\x20-\x7e]/', $value)) {
                throw new \InvalidArgumentException('Expected a nonempty printable ASCII HTTP User-Agent without surrounding spaces');
            }
            $agent = $value;
        }
        $http = preg_match('~^https?://~i', $url);
        $this->userAgent = $http ? $agent : null;
        $this->httpCookies = $http ? $cookies : [];
        parent::__construct();
    }

    private static function snapshotCookies(#[\SensitiveParameter] mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new \InvalidArgumentException('Expected a list of HTTP cookies');
        }
        $cookies = [];
        foreach ($value as $cookie) {
            if (!$cookie instanceof Cookie) {
                throw new \InvalidArgumentException('Expected a MyPHP Cookie');
            }
            $c = Cookies::normalize($cookie);
            // Reject ambiguous separators, controls and bytes that cannot round-trip through native stores.
            if (!preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $c->name)
                || preg_match('/[^\x21\x23-\x2b\x2d-\x3a\x3c-\x5b\x5d-\x7e]/', $c->value)
                || preg_match('/[^\x20-\x7e]/', $c->path)) {
                throw new \InvalidArgumentException('Invalid media cookie');
            }
            $cookies[] = [
                'name' => $c->name, 'value' => $c->value, 'domain' => $c->domain, 'path' => $c->path,
                'secure' => $c->secure, 'expires' => $c->expires?->getTimestamp(),
            ];
        }
        return $cookies;
    }
}
