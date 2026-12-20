<?php

declare(strict_types=1);

namespace MyPHP\Native;

use RuntimeException;

/** @internal Private, bounded local spool. A locked run marker means a live process. */
final class CrashQueue
{
    public const MAX_REPORTS = 32;
    public const MAX_REPORT_BYTES = 65536;

    public function __construct(
        public readonly string $directory,
    ) {
        if (is_link($directory) || !is_dir($directory) && !mkdir($directory, 0700, true) || !chmod($directory, 0700)) {
            throw new RuntimeException('Cannot create private crash queue');
        }
    }

    /** @return resource held until PHP exits; a native crash releases the OS lock. */
    public function begin(array $session)
    {
        $file = $this->runPath($session['id']);
        $handle = fopen($file, 'x+b') ?: throw new RuntimeException('Cannot create crash session');
        chmod($file, 0600);
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RuntimeException('Cannot lock crash session');
        }
        $json = json_encode($session, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (fwrite($handle, $json) !== strlen($json) || !fflush($handle)) {
            fclose($handle);
            throw new RuntimeException('Cannot write crash session');
        }
        return $handle;
    }

    public function finish(string $id, $handle): void
    {
        // Remove while locked on macOS/Unix; Windows permits removal after close.
        @unlink($this->runPath($id));
        fclose($handle);
        if (is_file($this->runPath($id))) {
            @unlink($this->runPath($id));
        }
    }

    private function runPath(string $id): string
    {
        return $this->directory . '/run-' . $id . '.json';
    }

    private function reportPath(string $id): string
    {
        return $this->directory . '/report-' . $id . '.json';
    }

    public function store(array $report): bool
    {
        if (!is_string($report['id'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/D', $report['id'])) {
            return false;
        }
        $file = $this->reportPath($report['id']);
        if (is_file($file)) {
            return true;
        }
        $json = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($json) > self::MAX_REPORT_BYTES) {
            return false;
        }
        if (!$this->writeAtomic($file, $json)) {
            return false;
        }
        $files = $this->reports();
        while (count($files) > self::MAX_REPORTS) {
            @unlink(array_shift($files));
        }
        return true;
    }

    private function writeAtomic(string $file, string $json): bool
    {
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            return (
                file_put_contents($tmp, $json, LOCK_EX) === strlen($json)
                && chmod($tmp, 0600)
                && rename($tmp, $file)
            );
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    private function readReport(string $file): ?array
    {
        if (!is_file($file) || is_link($file)) {
            return null;
        }
        $raw = @file_get_contents($file, false, null, 0, self::MAX_REPORT_BYTES + 1);
        if (!is_string($raw) || strlen($raw) > self::MAX_REPORT_BYTES) {
            return null;
        }
        $report = json_decode($raw, true);
        return is_array($report)
        && is_string($report['id'] ?? null)
        && preg_match('/\A[a-f0-9]{32}\z/D', $report['id'])
        && is_string($report['occurredAt'] ?? null)
            ? $report
            : null;
    }

    /** Latest sanitized report even after private upload; no unbounded history. */
    public function latestReport(string $package): ?array
    {
        $latest = null;
        foreach ([$this->directory . '/recent.json', ...$this->reports()] as $file) {
            $report = $this->readReport($file);
            if ($report === null || ($report['app']['package'] ?? null) !== $package) {
                continue;
            }
            if ($latest === null || $report['occurredAt'] >= $latest['occurredAt']) {
                $latest = $report;
            }
        }
        return $latest;
    }

    public function discard(): void
    {
        foreach ([$this->directory . '/recent.json', ...$this->reports()] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /** @return list<string> Regular queue files matching a fixed prefix. */
    private function files(string $prefix): array
    {
        $files = [];
        foreach (@scandir($this->directory) ?: [] as $name) {
            if (!str_starts_with($name, $prefix) || !str_ends_with($name, '.json')) {
                continue;
            }
            $file = $this->directory . '/' . $name;
            if (!is_link($file) && is_file($file)) {
                $files[] = $file;
            }
        }
        return $files;
    }

    /** Unlocked previous sessions are abnormal exits, not necessarily crashes. */
    public function recover(?string $diagnostics, ?string $package = null): void
    {
        foreach ($this->files('run-') as $file) {
            $handle = @fopen($file, 'r+b');
            if ($handle === false) {
                continue;
            }
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);
                continue;
            }
            $closed = false;
            try {
                $raw = stream_get_contents($handle, self::MAX_REPORT_BYTES);
                $session = is_string($raw) ? json_decode($raw, true) : null;
                if (
                    !is_array($session)
                    || !is_string($session['id'] ?? null)
                    || !preg_match('/\A[a-f0-9]{32}\z/D', $session['id'])
                    || $file !== $this->runPath($session['id'])
                    || !is_int($session['started'] ?? null)
                    || !is_int($session['pid'] ?? null)
                    || !is_array($session['app'] ?? null)
                    || !is_array($session['device'] ?? null)
                ) {
                    @unlink($file);
                    continue;
                }
                if ($package !== null && ($session['app']['package'] ?? null) !== $package) {
                    continue;
                }
                $report = $diagnostics === null ? null : $this->findAppleReport($diagnostics, $session);
                $report ??= CrashReportData::report($session, 'unclean', 'NoMatchingNativeReport');
                if ($this->store($report)) {
                    $this->finish($session['id'], $handle);
                    $closed = true;
                }
            } finally {
                if (!$closed) {
                    fclose($handle);
                }
            }
        }
    }

    private function findAppleReport(string $directory, array $session): ?array
    {
        $name = $session['executable'] ?? '';
        if (!is_string($name) || $name === '' || !is_dir($directory)) {
            return null;
        }
        $files = [];
        // Inspect only this bundle's executable name and matching PID/launch
        // date. Never send or retain the unredacted report itself.
        try {
            foreach (new \DirectoryIterator($directory) as $entry) {
                if (
                    !$entry->isFile()
                    || $entry->isLink()
                    || !str_starts_with($entry->getFilename(), $name . '-')
                    || !str_ends_with($entry->getFilename(), '.ips')
                ) {
                    continue;
                }
                if (
                    $entry->getSize() > CrashReportData::MAX_IPS_BYTES
                    || $entry->getMTime() < ($session['started'] - 1)
                ) {
                    continue;
                }
                $files[$entry->getPathname()] = $entry->getMTime();
            }
        } catch (\Throwable) {
            return null;
        } // OS permission refusal is not bypassed
        arsort($files);
        foreach (array_slice(array_keys($files), 0, 32) as $file) {
            $raw = @file_get_contents($file, false, null, 0, CrashReportData::MAX_IPS_BYTES + 1);
            if (is_string($raw) && ($report = CrashReportData::apple($raw, $session)) !== null) {
                return $report;
            }
        }
        return null;
    }

    public function acknowledge(string $file, mixed $ack): bool
    {
        if (
            !is_array($ack)
            || ($ack['success'] ?? false) !== true
            || !is_string($ack['id'] ?? null)
            || !preg_match('/\A[a-f0-9]{32}\z/D', $ack['id'])
            || $file !== $this->reportPath($ack['id'])
        ) {
            return false;
        }
        if (!is_file($file)) {
            return true;
        }
        $report = $this->readReport($file);
        if ($report === null || $report['id'] !== $ack['id']) {
            return false;
        }
        // Retain one sanitized report after private ACK for user-triggered
        // sharing. A failed archive leaves the pending record for retry.
        $recentFile = $this->directory . '/recent.json';
        $recent = $this->readReport($recentFile);
        if ($recent === null || $report['occurredAt'] >= $recent['occurredAt']) {
            if (!$this->writeAtomic($recentFile, json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))) {
                return false;
            }
        }
        return @unlink($file);
    }

    /** @return list<string> oldest first */
    public function reports(): array
    {
        $files = $this->files('report-');
        usort($files, static fn(string $a, string $b) => (filemtime($a) ?: 0) <=> (filemtime($b) ?: 0));
        return $files;
    }
}
