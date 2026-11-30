<?php
declare(strict_types=1);

namespace Examples\AirPodsTranslate;

use MyPHP\{App, Logger, Process};
use MyPHP\Audio\{Capture, CapturePermission, DevicePcmStream, SpeechRecognizer};
use RuntimeException;
use Throwable;

/**
 * Instant local streaming ASR (Apple Speech.framework via ObjC FFI)
 * + asynchronous streaming Gemini text translation (Http SSE in App::go fibers).
 */
final class TranslationSession
{
    public const array TARGETS = [
        'zh-Hans' => '简体中文', 'en' => '英语', 'ja' => '日语',
        'ko' => '韩语', 'fr' => '法语', 'de' => '德语', 'es' => '西班牙语',
    ];
    private const array SPEECH_LOCALES = [
        'zh-Hans' => 'zh-CN', 'en' => 'en-US', 'ja' => 'ja-JP',
        'ko' => 'ko-KR', 'fr' => 'fr-FR', 'de' => 'de-DE', 'es' => 'es-ES',
    ];
    private const int HISTORY_LIMIT = 50;
    private const int DEBOUNCE_NS = 350_000_000;  // 350 ms debounce for streaming partial translation
    private const int PAUSE_SPLIT_NS = 2_500_000_000; // 2.5 s quiet pause starts a new chat bubble

    public string $myLanguage = 'zh-Hans', $partnerLanguage = 'en';
    public string $myOutput = '', $partnerOutput = '';
    public bool $showSettings = false;
    public readonly bool $logTranscripts;
    public private(set) array $devices = [];
    public private(set) bool $active = false, $ready = false;
    public private(set) string $speaker = '', $status = '未连接', $warning = '', $input = '-';
    /** @var list<array{id: int, speaker: string, source: string, translation: string, sourceLanguage: ?string, translationLanguage: ?string}> */
    public private(set) array $messages = [];

    private int $sequence = 0, $generation = 0, $taskGen = 0;
    private bool $closed = false;
    private string $apiKey = '', $model = TextTranslator::DEFAULT_MODEL;
    private ?Capture $capture = null;
    private ?SpeechRecognizer $recognizer = null;
    private ?Process $ttsProc = null;

    private ?int $activeMsgId = null;
    private int $lastTextAt = 0;
    private string $lastTranslatedSource = '';
    private bool $needsTranslate = false;
    /** @var array<int, int> per-message translation revision to prevent out-of-order overwrites */
    private array $translateSeq = [];
    /** @var list<array{device: string, text: string}> */
    private array $ttsQueue = [];

    public function __construct(?bool $logTranscripts = null)
    {
        $this->logTranscripts = $logTranscripts ?? (getenv('GEMINI_LIVE_LOG_TRANSCRIPTS') === '1');
    }

    public static function speechLocale(string $code): string
    {
        return self::SPEECH_LOCALES[$code] ?? $code;
    }

    public function refreshDevices(): void
    {
        if ($this->closed) { return; }
        $input = AudioDeviceDetector::defaultInputName() ?? '-';
        try {
            $devices = DevicePcmStream::devices();
        } catch (Throwable) {
            if ($this->active) { $this->fail('无法读取声音输出设备。'); }
            $devices = [];
        }
        if ($this->active && ($this->input !== $input
            || ($this->myOutput !== '' && !isset($devices[$this->myOutput]))
            || ($this->partnerOutput !== '' && !isset($devices[$this->partnerOutput])))) {
            $this->fail('音频设备已变化或断开，请重新开始。');
        }
        $this->input = $input;
        $this->devices = $devices;
        App::after(2.0, $this->refreshDevices(...));
    }

    public function toggle(): void
    {
        if ($this->closed) { return; }
        if ($this->active) { $this->stop(); return; }
        $this->warning = '';
        $key = trim((string)getenv('GEMINI_API_KEY'));
        if ($key === '') { $this->warning = '未配置 GEMINI_API_KEY。'; return; }
        $model = getenv('GEMINI_TRANSLATE_MODEL');
        $model = ($model === false || trim($model) === '') ? TextTranslator::DEFAULT_MODEL : trim($model);
        if (!TextTranslator::validModel($model)) { $this->warning = 'GEMINI_TRANSLATE_MODEL 配置不正确。'; return; }
        if (!isset(self::TARGETS[$this->myLanguage], self::TARGETS[$this->partnerLanguage]) || $this->myLanguage === $this->partnerLanguage) {
            $this->warning = '请在设置中选择两种不同的语言。';
            return;
        }
        if (($this->myOutput !== '' && !isset($this->devices[$this->myOutput]))
            || ($this->partnerOutput !== '' && !isset($this->devices[$this->partnerOutput]))) {
            $this->warning = '所选输出设备不可用，请在设置中重新选择。';
            return;
        }
        if ($this->myOutput !== '' && $this->myOutput === $this->partnerOutput) {
            $this->warning = '请为双方选择不同的播放设备，或将一方设为仅看字幕。';
            return;
        }
        $this->showSettings = false;
        $this->apiKey = $key;
        $this->model = $model;
        $this->active = true;
        $this->ready = false;
        $this->speaker = '';
        $generation = ++$this->generation;
        $this->status = '正在请求权限…';
        Logger::debug("session start model=$model me={$this->myLanguage} partner={$this->partnerLanguage}", 'live-translation');

        App::go(function () use ($generation): void {
            try {
                Capture::requestPermission();
                SpeechRecognizer::requestPermission();
                while ($this->current($generation)
                    && (Capture::permission() === CapturePermission::NotDetermined
                        || SpeechRecognizer::permission() === CapturePermission::NotDetermined)) {
                    App::sleep(0.1);
                }
                if (!$this->current($generation)) { return; }
                if (Capture::permission() !== CapturePermission::Authorized) {
                    throw new RuntimeException('没有麦克风权限，请在系统设置中授权。');
                }
                if (SpeechRecognizer::permission() !== CapturePermission::Authorized) {
                    throw new RuntimeException('没有语音识别权限，请在「系统设置 → 隐私与安全性 → 语音识别」中授权。');
                }
                $this->capture = Capture::open(16000);
                $this->ready = true;
                $this->status = '就绪';
                Logger::debug('capture + local speech recognizer ready', 'live-translation');

                while ($this->current($generation)) {
                    $pcm = $this->capture?->read() ?? '';
                    if ($pcm !== '' && $this->recognizer !== null) {
                        $this->recognizer->appendPCM($pcm);
                    }
                    $now = hrtime(true);
                    if ($this->activeMsgId !== null && $this->needsTranslate && $now - $this->lastTextAt >= self::DEBOUNCE_NS) {
                        $this->triggerTranslate($this->activeMsgId, final: false);
                    }
                    // After a 2.5 s quiet pause on a non-empty bubble, finalize it and open a fresh bubble.
                    if ($this->speaker !== '' && $this->activeMsgId !== null && $this->lastTextAt > 0
                        && $now - $this->lastTextAt >= self::PAUSE_SPLIT_NS) {
                        $finishedId = $this->activeMsgId;
                        $this->triggerTranslate($finishedId, final: true);
                        $this->startRecognizer($this->speaker);
                    }
                    $this->pumpTts();
                    App::sleep(0.015);
                }
            } catch (Throwable $e) {
                if ($this->current($generation)) { $this->fail($e->getMessage()); }
            }
        });
    }

    private function current(int $generation): bool { return $this->active && $this->generation === $generation; }

    public function speak(string $direction): void
    {
        if (!$this->ready || !in_array($direction, ['me', 'partner'], true)) { return; }
        if ($this->speaker !== '' && $this->speaker !== $direction) { return; }
        try {
            if ($this->speaker === $direction) {
                // End turn: flush recognizer & fire final translation.
                $this->speaker = '';
                $this->status = '就绪';
                $this->recognizer?->endAudio();
                $this->recognizer?->close();
                $this->recognizer = null;
                if ($this->activeMsgId !== null) {
                    $this->triggerTranslate($this->activeMsgId, final: true);
                    $this->activeMsgId = null;
                }
                Logger::debug('turn=idle', 'live-translation');
                return;
            }
            $this->stopTts();
            $this->speaker = $direction;
            $this->status = $direction === 'me' ? '我讲话中' : '对方讲话中';
            $this->startRecognizer($direction);
            Logger::debug("turn=$direction", 'live-translation');
        } catch (Throwable $e) {
            $this->fail($e->getMessage());
        }
    }

    private function startRecognizer(string $direction): void
    {
        $this->recognizer?->close();
        $this->recognizer = null;
        $this->activeMsgId = null;
        $this->lastTextAt = 0;
        $this->lastTranslatedSource = '';
        $this->needsTranslate = false;

        $srcLang = $direction === 'me' ? $this->myLanguage : $this->partnerLanguage;
        $locale = self::speechLocale($srcLang);
        $taskGen = ++$this->taskGen;
        $sessionGen = $this->generation;

        $this->recognizer = SpeechRecognizer::open(
            $locale,
            function (string $text, bool $isFinal) use ($direction, $taskGen, $sessionGen): void {
                if (!$this->current($sessionGen) || $this->taskGen !== $taskGen) { return; }
                $this->onTranscript($direction, $text, $isFinal);
            },
            function (string $error) use ($taskGen, $sessionGen): void {
                if (!$this->current($sessionGen) || $this->taskGen !== $taskGen) { return; }
                Logger::debug("speech callback notice: $error", 'live-translation');
            },
            16000,
        );
    }

    /** Called immediately on main thread as local ASR emits every partial/final word. */
    public function onTranscript(string $direction, string $text, bool $isFinal): void
    {
        $text = trim($text);
        if ($text === '') { return; }

        $srcLang = $direction === 'me' ? $this->myLanguage : $this->partnerLanguage;
        $dstLang = $direction === 'me' ? $this->partnerLanguage : $this->myLanguage;

        $idx = $this->findById($this->activeMsgId);
        if ($idx === null) {
            $id = ++$this->sequence;
            $this->messages[] = [
                'id' => $id, 'speaker' => $direction,
                'source' => $text, 'translation' => '',
                'sourceLanguage' => $srcLang, 'translationLanguage' => $dstLang,
            ];
            if (count($this->messages) > self::HISTORY_LIMIT) { array_shift($this->messages); }
            $this->activeMsgId = $id;
            $this->lastTranslatedSource = '';
        } else {
            if ($this->messages[$idx]['source'] === $text && !$isFinal) { return; }
            $this->messages[$idx]['source'] = $text;
        }
        $this->lastTextAt = hrtime(true);
        $this->needsTranslate = true;

        if ($this->logTranscripts) {
            Logger::debug("asr direction=$direction final=" . ($isFinal ? 'true' : 'false') . ' text=' . json_encode($text, JSON_UNESCAPED_UNICODE), 'live-translation');
        }
        if ($isFinal && $this->activeMsgId !== null) {
            $this->triggerTranslate($this->activeMsgId, final: true);
        }
    }

    private function triggerTranslate(int $msgId, bool $final): void
    {
        $idx = $this->findById($msgId);
        if ($idx === null) { return; }
        $source = trim($this->messages[$idx]['source']);
        if ($source === '') { return; }
        if (!$final && $source === $this->lastTranslatedSource) {
            $this->needsTranslate = false;
            return;
        }
        $this->needsTranslate = false;
        $this->lastTranslatedSource = $source;

        $direction = $this->messages[$idx]['speaker'];
        $srcLang = $this->messages[$idx]['sourceLanguage'] ?? ($direction === 'me' ? $this->myLanguage : $this->partnerLanguage);
        $dstLang = $this->messages[$idx]['translationLanguage'] ?? ($direction === 'me' ? $this->partnerLanguage : $this->myLanguage);
        $rev = ($this->translateSeq[$msgId] ?? 0) + 1;
        $this->translateSeq[$msgId] = $rev;
        $sessionGen = $this->generation;
        $key = $this->apiKey;
        $model = $this->model;

        App::go(function () use ($msgId, $rev, $sessionGen, $key, $model, $srcLang, $dstLang, $source, $direction, $final): void {
            try {
                $result = TextTranslator::stream($key, $model, $srcLang, $dstLang, $source, function (string $partial) use ($msgId, $rev, $sessionGen): void {
                    if (!$this->current($sessionGen) || ($this->translateSeq[$msgId] ?? 0) !== $rev) { return; }
                    $i = $this->findById($msgId);
                    if ($i !== null) { $this->messages[$i]['translation'] = $partial; }
                });
                if (!$this->current($sessionGen) || ($this->translateSeq[$msgId] ?? 0) !== $rev) { return; }
                $i = $this->findById($msgId);
                if ($i !== null && $result !== '') {
                    $this->messages[$i]['translation'] = $result;
                    if ($this->logTranscripts) {
                        Logger::debug("translate direction=$direction final=" . ($final ? 'true' : 'false') . ' text=' . json_encode($result, JSON_UNESCAPED_UNICODE), 'live-translation');
                    }
                    if ($final) { $this->enqueueTts($direction, $result); }
                }
            } catch (Throwable $e) {
                if ($this->current($sessionGen) && ($this->translateSeq[$msgId] ?? 0) === $rev) {
                    $this->warning = $e->getMessage();
                }
            }
        });
    }

    private function enqueueTts(string $direction, string $text): void
    {
        $uid = $direction === 'me' ? $this->partnerOutput : $this->myOutput;
        if ($uid === '' || !isset($this->devices[$uid])) { return; }
        $this->ttsQueue[] = ['device' => $this->devices[$uid], 'text' => $text];
        $this->pumpTts();
    }

    private function pumpTts(): void
    {
        if ($this->ttsProc !== null && !$this->ttsProc->ended()) { return; }
        if ($this->ttsQueue === []) { return; }
        // Wait until speaking stops before playing through the partner's loudspeaker to prevent echo.
        if ($this->speaker === 'me' && $this->partnerOutput !== '') { return; }
        $next = array_shift($this->ttsQueue);
        try {
            $this->ttsProc = Process::run(['/usr/bin/say', '-a', $next['device'], $next['text']], '', static function (): void {});
        } catch (Throwable $e) {
            Logger::warn('TTS playback failed: ' . $e->getMessage(), 'live-translation');
        }
    }

    private function stopTts(): void
    {
        $this->ttsQueue = [];
        $this->ttsProc?->kill();
        $this->ttsProc = null;
    }

    private function findById(?int $id): ?int
    {
        if ($id === null) { return null; }
        for ($i = count($this->messages) - 1; $i >= 0; $i--) {
            if ($this->messages[$i]['id'] === $id) { return $i; }
        }
        return null;
    }

    public function clearHistory(): void
    {
        $this->messages = [];
        $this->activeMsgId = null;
        $this->lastTextAt = 0;
        $this->lastTranslatedSource = '';
        $this->needsTranslate = false;
        $this->translateSeq = [];
    }

    private function fail(string $message): void
    {
        $this->warning = $message;
        Logger::warn($message, 'live-translation');
        $this->stop();
    }

    public function stop(): void
    {
        ++$this->generation;
        ++$this->taskGen;
        if ($this->active) { Logger::debug('session stopped', 'live-translation'); }
        $this->active = $this->ready = false;
        $this->speaker = '';
        $this->status = '未连接';
        $this->recognizer?->close();
        $this->recognizer = null;
        $this->capture?->close();
        $this->capture = null;
        $this->stopTts();
        $this->activeMsgId = null;
        $this->lastTextAt = 0;
        $this->needsTranslate = false;
    }

    public function close(): void
    {
        if ($this->closed) { return; }
        $this->closed = true;
        $this->stop();
    }
}