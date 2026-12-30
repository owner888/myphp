<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Build\{Cmd, JniGen};
use MyPHP\Platform\Android\SecretStore;
use MyPHP\SecretNotFound;
use RuntimeException;

(function (): void {
    $dir = sys_get_temp_dir() . '/myphp-secrets-' . bin2hex(random_bytes(8));
    mkdir("$dir/no-backup", 0700, true);
    $file = "$dir/no-backup/store";
    $master = "$dir/.secrets.key";
    $old = "$dir/.secrets.enc";
    $error = static function (callable $fn): ?string {
        try {
            $fn();
            return null;
        } catch (\Throwable $e) {
            return $e::class;
        }
    };
    // In-memory host fixture only. No PHP key generation exists in the production writer.
    $key = null;
    $crypt = static function (string $bytes, bool $encrypt, bool $create) use (&$key): string {
        if ($encrypt && $create) {
            $key ??= random_bytes(32);
        }
        if ($key === null) {
            throw new RuntimeException('missing key');
        }
        if ($encrypt) {
            $iv = random_bytes(12);
            $data = openssl_encrypt($bytes, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
            return $iv . $data . $tag;
        }
        $json = openssl_decrypt(substr($bytes, 12, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            substr($bytes, 0, 12), substr($bytes, -16));
        return $json !== false ? $json : throw new RuntimeException('authentication failed');
    };
    try {
        $store = new SecretStore($file, $dir, $crypt);
        $get = static fn() => $store->access('app', 'token', false);
        $set = static fn() => $store->access('app', 'token', 'replacement');
        $store->access('app', 'token', null);
        same(SecretNotFound::class, $error($get), 'absent entry');
        check(!is_file($file) && $key === null && !is_file($master), 'missing get/delete never provision keys');

        $value = "\0\xffbinary";
        $json = json_encode(['app' => ['token' => base64_encode($value)], 'work' => ['token' => '']], JSON_THROW_ON_ERROR);
        $iv = random_bytes(12);
        $oldKey = random_bytes(32);
        $data = openssl_encrypt($json, 'aes-256-gcm', $oldKey, OPENSSL_RAW_DATA, $iv, $tag);
        $raw = $iv . $tag . $data;
        file_put_contents($old, $raw);
        same(RuntimeException::class, $error($set), 'no replacement for a missing legacy key');
        file_put_contents($master, random_bytes(32));
        same(RuntimeException::class, $error($set), 'legacy authentication failure blocks writes');
        file_put_contents($master, $oldKey);
        $bad = new SecretStore($file, $dir, static fn($data, $encrypt, $create) => $encrypt ? 'sealed' : 'wrong');
        same(RuntimeException::class, $error(fn() => $bad->access('app', 'token', false)), 'verify migration before commit');
        check(!is_file($file) && !is_file("$file.tmp") && file_get_contents($old) === $raw
            && file_get_contents($master) === $oldKey, 'failed migration keeps the original pair intact');
        same($value, $get(), 'first read migrates a binary value');
        check(!is_file($old) && !is_file($master) && is_file($file), 'retire both legacy files');
        same('', $store->access('work', 'token', false), 'same account in another service, empty value');
        $set();
        same('replacement', (new SecretStore($file, $dir, $crypt))->access('app', 'token', false), 'persist updates');
        $saved = file_get_contents($file);
        check(!str_contains($saved, 'replacement') && !is_file($master), 'new writes keep no adjacent key or plaintext');

        file_put_contents($master, $oldKey);
        file_put_contents($old, $raw);
        $damaged = $saved;
        $damaged[12] = chr(ord($damaged[12]) ^ 1);
        file_put_contents($file, $damaged);
        same(RuntimeException::class, $error($set), 'never fall back to an older copy');
        same($damaged, file_get_contents($file), 'damaged store not overwritten');
        file_put_contents($file, $saved);
        same('replacement', $get(), 'committed version wins after interrupted cleanup');
        check(!is_file($old) && !is_file($master), 'cleanup retried after commit');
        $store->access('app', 'token', null);
        $store->access('app', 'token', null);
        same(SecretNotFound::class, $error($get), 'delete is idempotent');
        same('', $store->access('work', 'token', false), 'delete preserves other services');
        $key = null;
        same(RuntimeException::class, $error($set), 'lost key cannot be regenerated for an existing store');
        check($key === null && !is_file($master), 'no file-key fallback');
    } finally {
        removeTree($dir);
    }

    $jar = JniGen::defaultAndroidJar();
    $javac = Cmd::look('javac');
    $java = Cmd::look('java');
    if (!$jar || !$javac || !$java) {
        return;
    }
    $source = dirname(__DIR__) . '/bin/template/android/src/com/owner888/myphp/PhoneSecrets.java';
    mkdir($dir, 0700);
    try {
        foreach ([
            [$javac, '-cp', $jar, '-d', $dir, $source, __DIR__ . '/testdata/PhoneSecretsTest.java'],
            [$java, '-ea', '-cp', $dir . PATH_SEPARATOR . $jar, 'com.owner888.myphp.PhoneSecretsTest'],
        ] as $command) {
            $lines = [];
            exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $lines, $code);
            same(0, $code, 'Android Secrets host cipher: ' . implode("\n", $lines));
            if ($code !== 0) {
                break;
            }
        }
    } finally {
        removeTree($dir);
    }
})();
