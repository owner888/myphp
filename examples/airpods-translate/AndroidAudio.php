<?php
declare(strict_types=1);

namespace Examples\AirPodsTranslate;

use MyPHP\App;
use MyPHP\Native\Jni;
use RuntimeException;

/** Android 16 kHz PCM16 capture + 24 kHz PCM16 playback over MyPHP\Native\Jni (call on main pthread stack only). */
final class AndroidAudio
{
    private const string PERM_AUDIO = 'android.permission.RECORD_AUDIO';
    private const string BRIDGE = 'com/owner888/myphp/MyphpAudio';

    public static function hasPermission(): bool
    {
        if (!App::isAndroid()) { return false; }
        return (int)Jni::call(Jni::activity(), 'android/app/Activity', 'checkSelfPermission', '(Ljava/lang/String;)I', self::PERM_AUDIO) === 0;
    }

    public static function requestPermission(): void
    {
        if (!App::isAndroid() || self::hasPermission()) { return; }
        $jstr = Jni::ffi()->myphp_jni_new_string(self::PERM_AUDIO);
        try {
            $arr = Jni::call($jstr, 'java/lang/String', 'split', '(Ljava/lang/String;)[Ljava/lang/String;', ',');
            try {
                Jni::call(Jni::activity(), 'android/app/Activity', 'requestPermissions', '([Ljava/lang/String;I)V', $arr, 1001);
            } finally {
                Jni::release($arr);
            }
        } finally {
            Jni::release($jstr);
        }
    }

    public static function startCapture(): void
    {
        if (!self::hasPermission()) { throw new RuntimeException('没有麦克风权限，请在系统设置中授权。'); }
        $ok = (bool)Jni::callStatic(self::BRIDGE, 'startCapture', '()Z');
        if (!$ok) { throw new RuntimeException('无法启动手机麦克风采集。'); }
    }

    public static function readPCM(): string
    {
        $b64 = (string)Jni::callStatic(self::BRIDGE, 'readBase64', '()Ljava/lang/String;');
        if ($b64 === '') { return ''; }
        $pcm = base64_decode($b64, true);
        return $pcm === false ? '' : $pcm;
    }

    public static function stopCapture(): void
    {
        if (!App::isAndroid()) { return; }
        Jni::callStatic(self::BRIDGE, 'stopCapture', '()V');
    }

    public static function playPCM(string $pcm): void
    {
        if (!App::isAndroid() || $pcm === '') { return; }
        Jni::callStatic(self::BRIDGE, 'playBase64', '(Ljava/lang/String;)V', base64_encode($pcm));
    }

    public static function stopPlayback(): void
    {
        if (!App::isAndroid()) { return; }
        Jni::callStatic(self::BRIDGE, 'stopPlayback', '()V');
    }
}