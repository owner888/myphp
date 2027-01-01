<?php

declare(strict_types=1);

namespace MyPHP\Platform\Android;

use MyPHP\{App, PathName, Platform};
use MyPHP\Native\Jni;
use RuntimeException;

/** Keep the entire read/modify/write transaction on the native stack, without suspending inside the lock. */
final class Secrets implements Platform\Secrets
{
    private const BRIDGE = 'com/owner888/myphp/PhoneSecrets';

    private static function access(string $service, string $account, string|false|null $value): ?string
    {
        return Jni::onMain(static function () use ($service, $account, $value): ?string {
            $activity = Jni::activity();
            $dir = Jni::callStatic(self::BRIDGE, 'directory', '(Landroid/content/Context;)Ljava/lang/String;', $activity);
            if (!is_string($dir) || $dir === '') {
                throw new RuntimeException('myphp: secrets: no Android private storage');
            }
            $legacy = App::path(PathName::UserData);
            // Stable across volume moves, distinct for apps with multiple UserData roots.
            $home = rtrim((string) getenv('HOME'), '/') . '/';
            $scope = hash('sha256', str_starts_with($legacy, $home) ? substr($legacy, strlen($home)) : $legacy);
            $crypt = static function (string $data, bool $encrypt, bool $create) use ($activity, $scope): string {
                $result = Jni::callStatic(
                    self::BRIDGE,
                    'transform',
                    '(Landroid/content/Context;Ljava/lang/String;Ljava/lang/String;ZZ)Ljava/lang/String;',
                    $activity,
                    $scope,
                    base64_encode($data),
                    $encrypt,
                    $create,
                );
                $bytes = is_string($result) ? base64_decode($result, true) : false;
                if ($bytes === false || strlen($bytes) !== strlen($data) + ($encrypt ? 28 : -28)) {
                    throw new RuntimeException('myphp: secrets: Android Keystore operation failed');
                }
                return $bytes;
            };
            $store = new SecretStore("$dir/myphp-secrets-v1-$scope", $legacy, $crypt);
            return $store->access($service, $account, $value);
        });
    }

    public function setSecret(string $service, string $account, string $secret): void
    {
        self::access($service, $account, $secret);
    }

    public function secret(string $service, string $account): string
    {
        return self::access($service, $account, false);
    }

    public function deleteSecret(string $service, string $account): void
    {
        self::access($service, $account, null);
    }
}
