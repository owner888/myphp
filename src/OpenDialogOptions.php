<?php

declare(strict_types=1);

namespace MyPHP;

final class OpenDialogOptions
{
    /** @param FileFilter[] $filters */
    public function __construct(
        public ?Window $parent = null,
        public string $title = '',
        public string $defaultPath = '',
        public string $buttonLabel = '',
        public string $message = '',
        public array $filters = [],
        public bool $directory = false,
        public bool $multiple = false,
        public bool $showHiddenFiles = false,
        public bool $createDirectories = true,
        // What can be chosen, as NSOpenPanel's canChooseFiles and canChooseDirectories; null follows $directory. Both true
        // (a folder or a .zip) is macOS's alone.
        public ?bool $files = null,
        public ?bool $directories = null,
        /** Phone photo picker: setting either option requests JPEG copies instead of the original files. */
        public ?int $maxDimension = null,
        public ?float $quality = null,
    ) {
        if (!$this->choosesFiles() && !$this->choosesDirectories()) {
            throw new \InvalidArgumentException('OpenDialogOptions: files and directories cannot both be false');
        }
    }

    /** Whether files can be chosen: $files, else not when $directory. */
    public function choosesFiles(): bool
    {
        return $this->files ?? !$this->directory;
    }

    /** Whether directories can be chosen: $directories, else $directory. */
    public function choosesDirectories(): bool
    {
        return $this->directories ?? $this->directory;
    }
}
