<?php
declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

use RuntimeException;

/** @internal One persistent CEF root and its cooperative lifetime lock. */
final class ProfileDirectory
{
    /** @var resource|null */
    private $lock;

    private function __construct(public readonly string $path, $lock) { $this->lock = $lock; }

    public static function open(string $path): self
    {
        $parent = realpath(dirname($path));
        $name = basename($path);
        if (!str_starts_with($path, '/') || $parent === false || $name === '' || $name === '.' || $name === '..') {
            throw new RuntimeException('Invalid Chromium profile root');
        }
        $path = $parent . '/' . $name;
        $lockPath = $path . '.myphp-lock';
        if (is_link($lockPath) || (file_exists($lockPath) && !is_file($lockPath))) { throw new RuntimeException('Invalid Chromium profile lock'); }
        $lock = @fopen($lockPath, 'c+b');
        if ($lock === false) { throw new RuntimeException('Cannot open Chromium profile lock'); }
        if (!flock($lock, LOCK_SH | LOCK_NB)) { fclose($lock); throw new RuntimeException('Chromium profile reset is in progress; try again'); }
        $self = new self($path, $lock);
        try {
            if (is_link($path) || (file_exists($path) && !is_dir($path))) { throw new RuntimeException('Invalid Chromium profile directory'); }
            if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) { throw new RuntimeException('Cannot create Chromium profile directory'); }
            if (is_link($path)) { throw new RuntimeException('Invalid Chromium profile directory'); }
            return $self;
        } catch (\Throwable $e) { $self->close(); throw $e; }
    }

    /** Direct child of the held runtime root, never a caller-selected path. */
    public function prepareNamed(string $id): void
    {
        if ($this->lock === null || !Profile::validId($id)) { throw new RuntimeException('Invalid Chromium profile ID'); }
        clearstatcache(true, $this->path);
        if (is_link($this->path) || !is_dir($this->path)) { throw new RuntimeException('Invalid Chromium profile root'); }
        $path = $this->path . '/profile-' . $id;
        if (is_link($path) || (file_exists($path) && !is_dir($path))) { throw new RuntimeException('Invalid named Chromium profile directory'); }
        if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) { throw new RuntimeException('Cannot create named Chromium profile directory'); }
        if (is_link($path)) { throw new RuntimeException('Invalid named Chromium profile directory'); }
    }

    /** Called only after CEF has shut down. A competing startup/lifetime
     * lock refuses deletion; rename first so an interrupted delete cannot
     * leave the next CEF process opening a half-deleted database. */
    public function resetAfterShutdown(): void
    {
        if ($this->lock === null || !flock($this->lock, LOCK_EX | LOCK_NB)) { throw new RuntimeException('Chromium profile is still in use; reset refused'); }
        clearstatcache();
        $retired = $this->path . '.reset-retired';
        $parent = @stat(dirname($this->path));
        $root = @lstat($this->path);
        if ($parent === false || $root === false || is_link($this->path) || !is_dir($this->path) || $root['dev'] !== $parent['dev']) {
            throw new RuntimeException('Chromium profile root is not a local directory');
        }
        // This reserved sibling can remain after an interrupted earlier
        // explicitly requested reset. Never follow a substituted symlink.
        if (is_link($retired) || (file_exists($retired) && !is_dir($retired))) { throw new RuntimeException('Invalid retired Chromium profile'); }
        if (is_dir($retired)) { self::removeTree($retired, $parent['dev']); }
        if (!@rename($this->path, $retired)) { throw new RuntimeException('Could not retire Chromium profile'); }
        self::removeTree($retired, $parent['dev']);
    }

    private static function removeTree(string $path, int $device): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || $stat['dev'] !== $device) { throw new RuntimeException('Chromium profile cleanup encountered another filesystem or unavailable entry'); }
        if (is_link($path) || !is_dir($path)) {
            if (!@unlink($path)) { throw new RuntimeException('Could not remove retired Chromium profile entry'); }
            return;
        }
        try { $entries = new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS); }
        catch (\UnexpectedValueException) { throw new RuntimeException('Could not read retired Chromium profile directory'); }
        foreach ($entries as $entry) {
            self::removeTree($entry->getPathname(), $device);
        }
        if (!@rmdir($path)) { throw new RuntimeException('Could not remove retired Chromium profile directory'); }
    }

    /** The result contains only an outcome, no URLs, credentials or paths. */
    public function recordResetResult(bool $complete): void
    {
        $tmp = @tempnam(dirname($this->path), '.myphp-profile-');
        if ($tmp === false) { throw new RuntimeException('Cannot write Chromium reset result'); }
        try {
            if (@file_put_contents($tmp, $complete ? 'complete' : 'failed') === false || !@rename($tmp, $this->path . '.reset-result')) {
                throw new RuntimeException('Cannot write Chromium reset result');
            }
        } finally { if (is_file($tmp)) { @unlink($tmp); } }
    }

    /** One-shot result for the next running app. A retired root is incomplete
     * even if an interruption prevented the result file being written. */
    public function takeResetResult(): ?bool
    {
        $result = $this->path . '.reset-result';
        $retired = $this->path . '.reset-retired';
        if (is_link($result) || (file_exists($result) && !is_file($result))) { throw new RuntimeException('Invalid Chromium reset result'); }
        $value = is_file($result) ? @file_get_contents($result, false, null, 0, 16) : null;
        if ($value !== null && !@unlink($result)) { throw new RuntimeException('Cannot consume Chromium reset result'); }
        if (file_exists($retired) || is_link($retired)) { return false; }
        return match ($value) { 'complete' => true, 'failed' => false, null => null, default => throw new RuntimeException('Invalid Chromium reset result') };
    }

    public function close(): void
    {
        if ($this->lock !== null) { fclose($this->lock); $this->lock = null; }
    }
    public function __destruct() { $this->close(); }
}
