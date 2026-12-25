<?php

declare(strict_types=1);

namespace MyPHP\Media;

/** Local path or HTTP(S) URL. No network request until an item is prepared. */
final class AVURLAsset extends AVAsset
{
    /** @internal Per-asset HTTP settings, never shared between unrelated players. */
    public readonly ?string $userAgent;

    /** @param array<string, mixed>|null $options Currently supports AVURLAssetHTTPUserAgentKey. */
    public function __construct(public readonly string $url, ?array $options = null)
    {
        if ($url === '' || str_contains($url, "\0")) {
            throw new \InvalidArgumentException('Expected a nonempty media URL or path');
        }
        $agent = null;
        foreach ($options ?? [] as $key => $value) {
            if ($key !== \AVURLAssetHTTPUserAgentKey) {
                throw new \InvalidArgumentException('Unsupported AVURLAsset option');
            }
            if (!is_string($value) || $value === '' || trim($value) !== $value || preg_match('/[^\x20-\x7e]/', $value)) {
                throw new \InvalidArgumentException('Expected a nonempty printable ASCII HTTP User-Agent without surrounding spaces');
            }
            $agent = $value;
        }
        $this->userAgent = preg_match('~^https?://~i', $url) ? $agent : null;
        parent::__construct();
    }
}
