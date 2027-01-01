<?php

declare(strict_types=1);

namespace MyPHP\Platform\Android;

use Closure;
use MyPHP\SecretNotFound;
use RuntimeException;

/** @internal Android file transactions. Only the legacy reader ever handles key bytes. */
final class SecretStore
{
    /** @param Closure(string, bool, bool): string $crypt Data, encrypt, allow initial key creation. */
    public function __construct(
        private readonly string $file,
        private readonly string $legacy,
        private readonly Closure $crypt,
    ) {}

    /** A string replaces a value, false reads it, null removes it. */
    public function access(string $service, string $account, string|false|null $value): ?string
    {
        $lock = @fopen($this->file . '.lock', 'c');
        if (!$lock) {
            throw new RuntimeException('myphp: secrets: cannot open lock');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('myphp: secrets: cannot lock store');
            }
            clearstatcache();
            $exists = is_file($this->file);
            $store = $exists ? self::decode(($this->crypt)(self::read($this->file), false, false)) : $this->legacyStore();
            $migrate = !$exists && $store !== null;
            $store ??= [];
            $current = $store[$service][$account] ?? null;
            $changed = $value !== false && ($value !== null || $current !== null);
            if (is_string($value)) {
                $store[$service][$account] = base64_encode($value);
            } elseif ($value === null && $current !== null) {
                unset($store[$service][$account]);
                if (!$store[$service]) {
                    unset($store[$service]);
                }
            }
            if ($changed || $migrate) {
                $this->save($store, !$exists);
            }
            if ($exists || $changed || $migrate) {
                // Also finish cleanup after a crash between the atomic rename and unlink.
                foreach (['.secrets.key', '.secrets.enc', '.secrets.enc.tmp'] as $name) {
                    $path = $this->legacy . '/' . $name;
                    if (is_file($path) && !@unlink($path)) {
                        throw new RuntimeException('myphp: secrets: cannot remove legacy data');
                    }
                }
            }
            if ($value !== false) {
                return null;
            }
            if ($current === null) {
                throw new SecretNotFound('myphp: no secret stored under the key');
            }
            return base64_decode($current, true);
        } finally {
            fclose($lock);
        }
    }

    private static function read(string $path): string
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('myphp: secrets: cannot read store');
        }
        return $bytes;
    }

    private static function decode(string $json): array
    {
        $store = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($store)) {
            throw new RuntimeException('myphp: secrets: invalid store');
        }
        foreach ($store as $accounts) {
            if (!is_array($accounts)) {
                throw new RuntimeException('myphp: secrets: invalid service');
            }
            foreach ($accounts as $encoded) {
                if (!is_string($encoded) || base64_decode($encoded, true) === false) {
                    throw new RuntimeException('myphp: secrets: invalid value');
                }
            }
        }
        return $store;
    }

    private function legacyStore(): ?array
    {
        $path = $this->legacy . '/.secrets.enc';
        if (!is_file($path)) {
            return null;
        }
        $raw = self::read($path);
        $key = self::read($this->legacy . '/.secrets.key');
        if (strlen($raw) < 28 || strlen($key) !== 32) {
            throw new RuntimeException('myphp: secrets: invalid legacy store');
        }
        $json = openssl_decrypt(
            substr($raw, 28),
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            substr($raw, 0, 12),
            substr($raw, 12, 16),
        );
        if ($json === false) {
            throw new RuntimeException('myphp: secrets: cannot authenticate legacy store');
        }
        return self::decode($json);
    }

    private function save(array $store, bool $initial): void
    {
        $json = json_encode($store, JSON_THROW_ON_ERROR);
        $bytes = ($this->crypt)($json, true, $initial);
        $tmp = $this->file . '.tmp';
        try {
            $out = @fopen($tmp, 'wb');
            if (!$out) {
                throw new RuntimeException('myphp: secrets: cannot create temporary store');
            }
            try {
                if (!chmod($tmp, 0600) || fwrite($out, $bytes) !== strlen($bytes) || !fsync($out)) {
                    throw new RuntimeException('myphp: secrets: cannot write store');
                }
            } finally {
                fclose($out);
            }
            if ($initial && ($this->crypt)(self::read($tmp), false, false) !== $json) {
                throw new RuntimeException('myphp: secrets: cannot verify new store');
            }
            if (!@rename($tmp, $this->file)) {
                throw new RuntimeException('myphp: secrets: cannot commit store');
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
