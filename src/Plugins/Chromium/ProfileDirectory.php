<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Chromium;

use RuntimeException;

/** @internal One persistent CEF root and its cooperative lifetime lock. */
final class ProfileDirectory
{
    /** @var resource|null */
    private $lock;

    private function __construct(
        public readonly string $path,
        $lock,
    ) {
        $this->lock = $lock;
    }

    public static function open(string $path): self
    {
        $parent = realpath(dirname($path));
        $name = basename($path);
        if (!str_starts_with($path, '/') || $parent === false || $name === '' || $name === '.' || $name === '..') {
            throw new RuntimeException('Invalid Chromium profile root');
        }
        $path = $parent . '/' . $name;
        $lockPath = $path . '.myphp-lock';
        if (is_link($lockPath) || file_exists($lockPath) && !is_file($lockPath)) {
            throw new RuntimeException('Invalid Chromium profile lock');
        }
        $lock = @fopen($lockPath, 'c+b');
        if ($lock === false) {
            throw new RuntimeException('Cannot open Chromium profile lock');
        }
        if (!flock($lock, LOCK_SH | LOCK_NB)) {
            fclose($lock);
            throw new RuntimeException('Chromium profile reset is in progress; try again');
        }
        $self = new self($path, $lock);
        try {
            if (is_link($path) || file_exists($path) && !is_dir($path)) {
                throw new RuntimeException('Invalid Chromium profile directory');
            }
            if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
                throw new RuntimeException('Cannot create Chromium profile directory');
            }
            if (is_link($path)) {
                throw new RuntimeException('Invalid Chromium profile directory');
            }
            return $self;
        } catch (\Throwable $e) {
            $self->close();
            throw $e;
        }
    }

    /** Direct child of the held runtime root, never a caller-selected path. */
    public function prepareNamed(string $id): void
    {
        if ($this->lock === null || !Profile::validId($id)) {
            throw new RuntimeException('Invalid Chromium profile ID');
        }
        clearstatcache(true, $this->path);
        if (is_link($this->path) || !is_dir($this->path)) {
            throw new RuntimeException('Invalid Chromium profile root');
        }
        $result = $this->namedResetResult();
        if ($result !== null && $result->id === $id && $result->completed) {
            throw new RuntimeException('Acknowledge the Chromium profile reset before reopening it');
        }
        $path = $this->path . '/profile-' . $id;
        if (file_exists($path . '.reset-retired') || is_link($path . '.reset-retired')) {
            throw new RuntimeException('Named Chromium profile cleanup is incomplete; retry reset or delete');
        }
        if (is_link($path) || file_exists($path) && !is_dir($path)) {
            throw new RuntimeException('Invalid named Chromium profile directory');
        }
        if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) {
            throw new RuntimeException('Cannot create named Chromium profile directory');
        }
        if (is_link($path)) {
            throw new RuntimeException('Invalid named Chromium profile directory');
        }
    }

    /** Called only after CEF has shut down. A competing startup/lifetime
     * lock refuses deletion; rename first so an interrupted delete cannot
     * leave the next CEF process opening a half-deleted database. */
    public function resetAfterShutdown(): void
    {
        $device = $this->exclusiveRootDevice();
        self::retireAndRemove($this->path, $device, false);
    }

    /** Only a named direct child is removed. Commit the incomplete outcome
     * before mutating disk, then write success after all retired data is gone. */
    public function resetNamedAfterShutdown(NamedProfileResetResult $request): void
    {
        if ($request->completed) {
            throw new RuntimeException('Named profile reset is already completed');
        }
        $device = $this->exclusiveRootDevice();
        $this->recordNamedResetResult($request);
        self::retireAndRemove($this->path . '/profile-' . $request->id, $device, true);
        $this->recordNamedResetResult($request->complete());
    }

    private function exclusiveRootDevice(): int
    {
        if ($this->lock === null || !flock($this->lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Chromium profile is still in use; reset refused');
        }
        clearstatcache();
        $parent = @stat(dirname($this->path));
        $root = @lstat($this->path);
        if (
            $parent === false
            || $root === false
            || is_link($this->path)
            || !is_dir($this->path)
            || $root['dev'] !== $parent['dev']
        ) {
            throw new RuntimeException('Chromium profile root is not a local directory');
        }
        return $root['dev'];
    }

    private static function retireAndRemove(string $path, int $device, bool $missingOK): void
    {
        $retired = $path . '.reset-retired';
        // The reserved sibling can remain after an earlier interrupted
        // explicit reset. Never follow a substituted symlink or mount.
        if (is_link($path) || file_exists($path) && !is_dir($path)) {
            throw new RuntimeException('Invalid Chromium profile directory');
        }
        if (is_link($retired) || file_exists($retired) && !is_dir($retired)) {
            throw new RuntimeException('Invalid retired Chromium profile');
        }
        if (is_dir($retired)) {
            self::removeTree($retired, $device);
        }
        if (!file_exists($path) && $missingOK) {
            return;
        } // unused named identity: nothing on disk
        $stat = @lstat($path);
        if ($stat === false || $stat['dev'] !== $device || !@rename($path, $retired)) {
            throw new RuntimeException('Could not retire Chromium profile');
        }
        self::removeTree($retired, $device);
    }

    private static function removeTree(string $path, int $device): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || $stat['dev'] !== $device) {
            throw new RuntimeException('Chromium profile cleanup encountered another filesystem or unavailable entry');
        }
        if (is_link($path) || !is_dir($path)) {
            if (!@unlink($path)) {
                throw new RuntimeException('Could not remove retired Chromium profile entry');
            }
            return;
        }
        try {
            $entries = new \FilesystemIterator($path, \FilesystemIterator::SKIP_DOTS);
        } catch (\UnexpectedValueException) {
            throw new RuntimeException('Could not read retired Chromium profile directory');
        }
        foreach ($entries as $entry) {
            self::removeTree($entry->getPathname(), $device);
        }
        if (!@rmdir($path)) {
            throw new RuntimeException('Could not remove retired Chromium profile directory');
        }
    }

    /** The result contains only an outcome, no URLs, credentials or paths. */
    public function recordResetResult(bool $complete): void
    {
        $this->writeResult($this->path . '.reset-result', $complete ? 'complete' : 'failed');
    }

    public function recordNamedResetResult(NamedProfileResetResult $result): void
    {
        $this->writeResult($this->path . '.named-reset-result', json_encode($result, JSON_THROW_ON_ERROR));
    }

    /** Non-consuming result: the app saves its catalog before acknowledging. */
    public function namedResetResult(): ?NamedProfileResetResult
    {
        $path = $this->path . '.named-reset-result';
        clearstatcache(true, $path);
        if (is_link($path) || file_exists($path) && !is_file($path)) {
            throw new RuntimeException('Invalid named Chromium reset result');
        }
        if (!is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path, false, null, 0, 512);
        $data = is_string($bytes) ? json_decode($bytes, true) : null;
        if (
            !is_array($data)
            || count($data) !== 4
            || !is_string($data['id'] ?? null)
            || !is_string($data['token'] ?? null)
            || !is_bool($data['deleteIdentity'] ?? null)
            || !is_bool($data['completed'] ?? null)
        ) {
            throw new RuntimeException('Invalid named Chromium reset result');
        }
        $result = new NamedProfileResetResult($data['id'], $data['token'], $data['deleteIdentity'], $data['completed']);
        // Never authorize removal of the catalog using a stale success file
        // if a crash or non-cooperating process left/recreated the target.
        $target = $this->path . '/profile-' . $result->id;
        clearstatcache(true, $target);
        clearstatcache(true, $target . '.reset-retired');
        if (
            $result->completed
            && (
                file_exists($target)
                || is_link($target)
                || file_exists($target . '.reset-retired')
                || is_link($target . '.reset-retired')
            )
        ) {
            return new NamedProfileResetResult($result->id, $result->token, $result->deleteIdentity, false);
        }
        return $result;
    }

    public function ackNamedResetResult(string $token): void
    {
        if ($this->namedResetResult()?->token !== $token || !@unlink($this->path . '.named-reset-result')) {
            throw new RuntimeException('Could not acknowledge named Chromium reset result');
        }
    }

    private function writeResult(string $path, string $bytes): void
    {
        $tmp = @tempnam(dirname($this->path), '.myphp-profile-');
        if ($tmp === false) {
            throw new RuntimeException('Cannot write Chromium reset result');
        }
        try {
            if (@file_put_contents($tmp, $bytes) !== strlen($bytes) || !@rename($tmp, $path)) {
                throw new RuntimeException('Cannot write Chromium reset result');
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** One-shot result for the next running app. A retired root is incomplete
     * even if an interruption prevented the result file being written. */
    public function takeResetResult(): ?bool
    {
        $result = $this->path . '.reset-result';
        $retired = $this->path . '.reset-retired';
        if (is_link($result) || file_exists($result) && !is_file($result)) {
            throw new RuntimeException('Invalid Chromium reset result');
        }
        $value = is_file($result) ? @file_get_contents($result, false, null, 0, 16) : null;
        if ($value !== null && !@unlink($result)) {
            throw new RuntimeException('Cannot consume Chromium reset result');
        }
        if (file_exists($retired) || is_link($retired)) {
            return false;
        }
        return match ($value) {
            'complete' => true,
            'failed' => false,
            null => null,
            default => throw new RuntimeException('Invalid Chromium reset result'),
        };
    }

    public function close(): void
    {
        if ($this->lock !== null) {
            fclose($this->lock);
            $this->lock = null;
        }
    }

    public function __destruct()
    {
        $this->close();
    }
}
