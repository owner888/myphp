<?php
declare(strict_types=1);

namespace MyPHP;

use Closure;

/** Local capture and network consent are separate; both default off. */
final readonly class CrashReporterOptions
{
    public function __construct(
        public bool $enabled = false,
        public bool $upload = false,
        public string $endpoint = '',
        /** Runtime-issued, write-only ingestion token; never persisted or embedded by MyPHP. @var ?Closure(): string */
        public ?Closure $token = null,
        public string $appGit = '',
    ) {
        if ($upload) {
            $url = parse_url($endpoint);
            if (!$enabled || $token === null || !is_array($url) || ($url['scheme'] ?? '') !== 'https' || empty($url['host'])
                || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
                throw new \InvalidArgumentException('Crash upload requires enabled capture, verified consent, an HTTPS endpoint and runtime token provider');
            }
        }
    }
}
