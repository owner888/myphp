<?php

declare(strict_types=1);

namespace MyPHP;

/** Copied native download snapshot for Page::on('downloadProgress'). */
final readonly class DownloadProgress
{
    public function __construct(
        public int $id, // unique within the engine runtime, paired with its owning Page
        public DownloadStatus $status,
        public string $url,
        public string $path = '',
        public string $suggestedName = '', // supplied on AwaitingDestination
        public int $received = 0,
        public int $total = -1, // unknown length
        public int $interruptReason = 0, // CEF native code, zero otherwise
        public bool $quarantined = false, // verified macOS quarantine on completed file
        public bool $canPause = false, // iOS: a validated byte-range checkpoint is available
    ) {}
}
