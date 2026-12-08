<?php
declare(strict_types=1);

namespace MyPHP;

/** Given to a page's 'willDownload' listeners (mygo's DownloadEvent): setting $path chooses where the file goes, preventDefault() cancels the download. */
final class DownloadEvent
{
    public bool $prevented = false;

    public function __construct(
        public readonly string $url,
        /** The file name the page or the server suggests. */
        public readonly string $suggestedName,
        /** Destination. System WebViews default to a unique Downloads path. Chromium starts empty: the listener must explicitly choose an absolute path (e.g. a Save panel). A file at an explicitly confirmed existing path may be replaced. */
        public string $path,
    ) {}

    public function preventDefault(): void
    {
        $this->prevented = true;
    }
}
