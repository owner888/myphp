<?php
declare(strict_types=1);

namespace Examples\AirPodsTranslate;

use MyPHP\{App, Catalog, Logger, SecretNotFound, Secrets};
use MyPHP\Audio\{Capture, CapturePermission, DevicePcmStream, PcmStream};
use Throwable;

/**
 * Cross-platform (macOS + Android) continuous Gemini Live translator.
 * Driven on the main pthread run loop (App::after) so all FFI/JNI audio calls
 * stay off PHP Fiber stacks while WebSocket I/O remains nonblocking.
 */
final class TranslationSession
{
    public const array TARGETS = [
        'zh-Hans' => 'Chinese', 'en' => 'English', 'ja' => 'Japanese',
        'ko' => 'Korean', 'fr' => 'French', 'de' => 'German', 'es' => 'Spanish',
    ];
    public const array APP_LANGUAGES = [
        'en' => 'English',
        'zh-Hans' => '简体中文',
    ];
    private const string SECRET_KEY = 'gemini_api_key';
    private const string LOCALE_KEY = 'app_locale';
    private const int HISTORY_LIMIT = 50;
    private const int LINE_LIMIT = 400;
    private const int TURN_PAUSE_NS = 2_500_000_000;
    private const float OUTPUT_BUFFER_SECONDS = 30.0;

    public string $myLanguage = 'zh-Hans', $partnerLanguage = 'en';
    public string $myOutput = '', $partnerOutput = '';
    public string $apiKeyInput = '';
    public string $appLocale = 'en';
    public bool $autoSpeak = false;
    public bool $showSettings = false;
    public readonly bool $logTranscripts;
    public private(set) array $devices = [];
    public private(set) bool $busy = false;
    public private(set) string $speaker = '', $status = '', $warning = '', $input = '-';
    /** @var list<array{id: int, speaker: string, source: string, translation: string, sourceLanguage: ?string, translationLanguage: ?string, audio: string}> */
    public private(set) array $messages = [];

    private int $sequence = 0, $generation = 0;
    private bool $closed = false, $connected = false, $capturing = false;
    /** @var array<string, mixed> snapshot taken when settings sheet opens */
    private array $settingsSnapshot = [];
    private string $model = LiveConnection::MODEL;
    private ?Capture $capture = null;
    /** @var array<string, LiveConnection> */
    private array $connections = [];
    /** @var array<string, DevicePcmStream|PcmStream> */
    private array $macOutputs = [];
    /** @var array<string, true> */
    private array $spoken = [];
    /** @var array<string, ?int> */
    private array $activeId = ['me' => null, 'partner' => null];
    /** @var array<string, int> */
    private array $lastTextAt = ['me' => 0, 'partner' => 0];

    public function __construct(?bool $logTranscripts = null)
    {
        $this->logTranscripts = $logTranscripts ?? (getenv('GEMINI_LIVE_LOG_TRANSCRIPTS') === '1');
        $m = getenv('GEMINI_LIVE_MODEL');
        if ($m !== false && trim($m) !== '' && LiveConnection::validModel(trim($m))) {
            $this->model = trim($m);
        }
    }

    public static function routePCM(string $pcm, string $speaker): array
    {
        $silence = str_repeat("\0", strlen($pcm));
        return ['me' => $speaker === 'me' ? $pcm : $silence, 'partner' => $speaker === 'partner' ? $pcm : $silence];
    }

    public function init(): void
    {
        $this->loadStoredLocale();
        $this->loadStoredKey();
        if (App::isMacOS()) { $this->refreshDevices(); }
    }

    private function loadStoredLocale(): void
    {
        if (!App::isAndroid()) {
            App::setLocale($this->appLocale);
            return;
        }
        try {
            $saved = trim(Secrets::get(self::LOCALE_KEY));
            if (isset(self::APP_LANGUAGES[$saved])) { $this->appLocale = $saved; }
        } catch (SecretNotFound | Throwable) {}
        App::setLocale($this->appLocale);
    }

    public function applyLocale(): void
    {
        if (!isset(self::APP_LANGUAGES[$this->appLocale])) { return; }
        App::setLocale($this->appLocale);
        if (App::isAndroid()) {
            try { Secrets::set(self::LOCALE_KEY, $this->appLocale); }
            catch (Throwable $e) { Logger::warn('Locale save failed: ' . $e->getMessage(), 'live-translation'); }
        }
    }

    /** Formats a localized string from this app's catalog in the active app language. */
    public function t(string $key, array $args = []): string
    {
        static $catalog = null;
        $catalog ??= new Catalog(__DIR__ . '/locales', 'en');
        return $catalog->format($this->appLocale, $key, $args);
    }

    public function langLabel(string $code): string
    {
        return $this->t('lang_' . $code);
    }

    private function loadStoredKey(): void
    {
        $env = trim((string)getenv('GEMINI_API_KEY'));
        if ($env !== '') { $this->apiKeyInput = $env; return; }
        if (!App::isAndroid()) { return; }
        try {
            $saved = trim(Secrets::get(self::SECRET_KEY));
            if ($saved !== '') { $this->apiKeyInput = $saved; }
        } catch (SecretNotFound | Throwable) {}
    }

    public function persistKey(): void
    {
        $key = trim($this->apiKeyInput);
        if ($key === '') { return; }
        $this->warning = '';
        try {
            Secrets::set(self::SECRET_KEY, $key);
        } catch (Throwable $e) {
            Logger::warn('Secrets save failed: ' . $e->getMessage(), 'live-translation');
        }
    }

    public function openSettings(): void
    {
        $this->settingsSnapshot = $this->currentSettings();
        $this->showSettings = true;
    }

    public function hasSettingsChanges(): bool
    {
        return $this->settingsSnapshot !== [] && $this->currentSettings() !== $this->settingsSnapshot;
    }

    /** @return array<string, mixed> */
    private function currentSettings(): array
    {
        return [
            'apiKey' => trim($this->apiKeyInput),
            'appLocale' => $this->appLocale,
            'myLanguage' => $this->myLanguage,
            'partnerLanguage' => $this->partnerLanguage,
            'autoSpeak' => $this->autoSpeak,
            'myOutput' => $this->myOutput,
            'partnerOutput' => $this->partnerOutput,
        ];
    }

    public function pasteKey(): void
    {
        $clip = trim(\MyPHP\Clipboard::readText());
        if ($clip !== '') {
            $this->apiKeyInput = $clip;
        }
    }

    public function saveSettings(): void
    {
        $this->warning = '';
        $this->persistKey();
        $this->applyLocale();
        $this->settingsSnapshot = $this->currentSettings();
        $this->showSettings = false;
        $this->disconnect();
    }

    private function apiKey(): string
    {
        $k = trim($this->apiKeyInput);
        return $k !== '' ? $k : trim((string)getenv('GEMINI_API_KEY'));
    }

    public function swapLanguages(): void
    {
        if ($this->speaker !== '') { return; }
        [$this->myLanguage, $this->partnerLanguage] = [$this->partnerLanguage, $this->myLanguage];
        $this->disconnect();
    }

    public function refreshDevices(): void
    {
        if ($this->closed || !App::isMacOS()) { return; }
        $this->input = AudioDeviceDetector::defaultInputName() ?? '-';
        try { $this->devices = DevicePcmStream::devices(); }
        catch (Throwable) { $this->devices = []; }
        App::after(3.0, $this->refreshDevices(...));
    }

    /** Tap either bottom mic button: start/switch immediately, or tap active side again to pause. */
    public function speak(string $direction): void
    {
        if ($this->closed || !in_array($direction, ['me', 'partner'], true)) { return; }
        $this->warning = '';

        // Tap active side again -> go idle (keep Live connections warm for instant resume).
        if ($this->speaker === $direction) {
            $this->speaker = '';
            $this->status = '';
            return;
        }

        if ($this->myLanguage === $this->partnerLanguage) {
            $this->warning = $this->t('err_sameLanguage');
            return;
        }
        $key = $this->apiKey();
        if ($key === '') {
            $this->warning = $this->t('err_missingKey');
            $this->openSettings();
            return;
        }

        // If already connected, switch speaker instantly without reconnecting!
        if ($this->connected) {
            $this->speaker = $direction;
            $this->activeId[$direction] = null;
            $this->status = '';
            return;
        }

        // Otherwise request mic permission and open both Live directions.
        $gen = ++$this->generation;
        $this->speaker = $direction;
        $this->status = '连接中…';
        $this->requestPermissionAndStart($gen, $key);
    }

    private function requestPermissionAndStart(int $gen, string $key): void
    {
        if (App::isAndroid()) {
            if (!AndroidAudio::hasPermission()) {
                AndroidAudio::requestPermission();
                $deadline = hrtime(true) + 20_000_000_000;
                $wait = null;
                $wait = function () use (&$wait, $gen, $key, $deadline): void {
                    if ($this->generation !== $gen || $this->closed) { $wait = null; return; }
                    if (AndroidAudio::hasPermission()) {
                        $wait = null;
                        $this->openLiveSession($gen, $key);
                        return;
                    }
                    if (hrtime(true) >= $deadline) {
                        $wait = null;
                        $this->fail($this->t('err_noMicPermission'));
                        return;
                    }
                    App::after(0.15, $wait);
                };
                App::after(0.15, $wait);
                return;
            }
            $this->openLiveSession($gen, $key);
            return;
        }

        if (App::isMacOS()) {
            Capture::requestPermission();
            if (Capture::permission() === CapturePermission::NotDetermined) {
                $wait = null;
                $wait = function () use (&$wait, $gen, $key): void {
                    if ($this->generation !== $gen || $this->closed) { $wait = null; return; }
                    $p = Capture::permission();
                    if ($p === CapturePermission::NotDetermined) { App::after(0.1, $wait); return; }
                    $wait = null;
                    if ($p !== CapturePermission::Authorized) { $this->fail($this->t('err_noMicPermission')); return; }
                    $this->openLiveSession($gen, $key);
                };
                App::after(0.1, $wait);
                return;
            }
            if (Capture::permission() !== CapturePermission::Authorized) {
                $this->fail($this->t('err_noMicPermission'));
                return;
            }
            $this->openLiveSession($gen, $key);
            return;
        }

        $this->fail($this->t('err_unsupportedPlatform'));
    }

    private function openLiveSession(int $gen, string $key): void
    {
        try {
            $this->spoken = [];
            $this->activeId = ['me' => null, 'partner' => null];
            $this->lastTextAt = ['me' => 0, 'partner' => 0];
            $this->connections = [
                'me' => new LiveConnection($key, $this->model, $this->partnerLanguage, $this->myLanguage),
                'partner' => new LiveConnection($key, $this->model, $this->myLanguage, $this->partnerLanguage),
            ];
            $readyFlags = [];

            $tick = null;
            $tick = function () use (&$tick, $gen, &$readyFlags): void {
                if ($this->generation !== $gen || $this->closed) { $tick = null; return; }
                try {
                    foreach ($this->connections as $dir => $conn) {
                        foreach ($conn->poll() as $ev) {
                            if ($ev['type'] === 'ready') {
                                $readyFlags[$dir] = true;
                            } elseif (isset($this->spoken[$dir])) {
                                $this->accept($dir, $ev);
                            }
                        }
                    }

                    if (!$this->connected && count($readyFlags) === 2) {
                        if (App::isAndroid()) {
                            AndroidAudio::startCapture();
                        } elseif (App::isMacOS()) {
                            $this->capture = Capture::open(LiveConnection::INPUT_RATE);
                            $this->openMacOutputs();
                        }
                        $this->capturing = true;
                        $this->connected = true;
                        $this->status = '';
                        $this->warning = '';
                        Logger::debug('Gemini Live both directions ready', 'live-translation');
                    }

                    if ($this->connected) {
                        $pcm = App::isAndroid() ? AndroidAudio::readPCM() : ($this->capture?->read() ?? '');
                        if ($pcm !== '') {
                            if ($this->speaker !== '') { $this->spoken[$this->speaker] = true; }
                            foreach (self::routePCM($pcm, $this->speaker) as $dir => $data) {
                                $this->connections[$dir]->sendPCM($data);
                            }
                        }
                        foreach ($this->macOutputs as $out) {
                            if ($out instanceof DevicePcmStream) { $out->check(); }
                        }
                    }
                    App::after(0.02, $tick);
                } catch (Throwable $e) {
                    $tick = null;
                    if ($this->generation === $gen) { $this->fail($e->getMessage()); }
                }
            };
            App::after(0.02, $tick);
        } catch (Throwable $e) {
            if ($this->generation === $gen) { $this->fail($e->getMessage()); }
        }
    }

    private function openMacOutputs(): void
    {
        if (!$this->autoSpeak) { return; }
        foreach (['me' => $this->partnerOutput, 'partner' => $this->myOutput] as $dir => $uid) {
            if ($uid !== '' && isset($this->devices[$uid])) {
                $stream = new DevicePcmStream($uid, LiveConnection::OUTPUT_RATE, maxBufferSeconds: self::OUTPUT_BUFFER_SECONDS);
                $stream->play();
                $this->macOutputs[$dir] = $stream;
            } else {
                $stream = new PcmStream(LiveConnection::OUTPUT_RATE, maxBufferSeconds: self::OUTPUT_BUFFER_SECONDS);
                $stream->play();
                $this->macOutputs[$dir] = $stream;
            }
        }
    }

    /** @internal */
    public function accept(string $direction, array $event): void
    {
        if (!in_array($direction, ['me', 'partner'], true)) { return; }
        $type = $event['type'] ?? '';
        if ($type === 'audio') {
            $pcm = $event['pcm'] ?? '';
            if (!is_string($pcm) || $pcm === '') { return; }
            // Keep up to 15 s of translated PCM on the active bubble for tap-to-replay.
            $idx = $this->findById($this->activeId[$direction]);
            if ($idx !== null && strlen($this->messages[$idx]['audio']) < LiveConnection::OUTPUT_RATE * 2 * 15) {
                $this->messages[$idx]['audio'] .= $pcm;
            }
            if ($this->autoSpeak) {
                if (App::isAndroid()) {
                    AndroidAudio::playPCM($pcm);
                } elseif (isset($this->macOutputs[$direction])) {
                    $this->macOutputs[$direction]->append($pcm);
                }
            }
            return;
        }
        if ($type === 'boundary') {
            $this->activeId[$direction] = null;
            return;
        }
        if ($type !== 'transcript' || !is_string($event['text'] ?? null)) { return; }
        $channel = $event['channel'] ?? '';
        if ($channel !== 'source' && $channel !== 'translation') { return; }
        $this->warning = '';
        $finished = ($event['finished'] ?? false) === true;
        $language = LiveConnection::languageCode($event['languageCode'] ?? null);
        $this->appendMessage($direction, $channel, $event['text'], $finished, $language);
    }

    private function appendMessage(string $direction, string $channel, string $text, bool $finished, ?string $language): void
    {
        $langKey = $channel === 'source' ? 'sourceLanguage' : 'translationLanguage';
        $now = hrtime(true);
        $trimmed = trim($text);
        if ($trimmed !== '' && $this->activeId[$direction] !== null
            && $this->lastTextAt[$direction] > 0 && $now - $this->lastTextAt[$direction] >= self::TURN_PAUSE_NS) {
            $idx = $this->findById($this->activeId[$direction]);
            if ($idx !== null && $this->messages[$idx]['source'] !== '' && $this->messages[$idx]['translation'] !== '') {
                $this->activeId[$direction] = null;
            }
        }
        while ($text !== '') {
            $idx = $this->findById($this->activeId[$direction]);
            if ($idx === null) {
                if (trim($text) === '') { break; }
                $id = ++$this->sequence;
                $this->messages[] = [
                    'id' => $id, 'speaker' => $direction,
                    'source' => '', 'translation' => '',
                    'sourceLanguage' => null, 'translationLanguage' => null,
                    'audio' => '',
                ];
                if (count($this->messages) > self::HISTORY_LIMIT) { array_shift($this->messages); }
                $idx = count($this->messages) - 1;
                $this->activeId[$direction] = $id;
            }
            if ($language !== null) { $this->messages[$idx][$langKey] = $language; }
            if ($this->messages[$idx][$channel] === '') { $text = ltrim($text); }
            $space = self::LINE_LIMIT - mb_strlen($this->messages[$idx][$channel]);
            if ($space <= 0) { $this->activeId[$direction] = null; continue; }
            $this->messages[$idx][$channel] .= mb_substr($text, 0, $space);
            $text = mb_substr($text, $space);
            if ($trimmed !== '') { $this->lastTextAt[$direction] = $now; }
        }
        $idx = $this->findById($this->activeId[$direction]);
        if ($idx !== null && $language !== null) { $this->messages[$idx][$langKey] = $language; }
        if ($finished && $idx !== null && $this->messages[$idx]['source'] !== '' && $this->messages[$idx]['translation'] !== '') {
            $this->activeId[$direction] = null;
        }
    }

    public function replay(int $id): void
    {
        $idx = $this->findById($id);
        if ($idx === null) { return; }
        $pcm = $this->messages[$idx]['audio'];
        if ($pcm === '') { return; }
        $dir = $this->messages[$idx]['speaker'];
        if (App::isAndroid()) {
            AndroidAudio::playPCM($pcm);
        } elseif (isset($this->macOutputs[$dir])) {
            $this->macOutputs[$dir]->append($pcm);
        }
    }

    public function deleteMessage(int $id): void
    {
        $idx = $this->findById($id);
        if ($idx !== null) {
            array_splice($this->messages, $idx, 1);
            foreach (['me', 'partner'] as $d) {
                if ($this->activeId[$d] === $id) { $this->activeId[$d] = null; }
            }
        }
    }

    public function clearHistory(): void
    {
        $this->messages = [];
        $this->activeId = ['me' => null, 'partner' => null];
        $this->lastTextAt = ['me' => 0, 'partner' => 0];
    }

    private function findById(?int $id): ?int
    {
        if ($id === null) { return null; }
        for ($i = count($this->messages) - 1; $i >= 0; $i--) {
            if ($this->messages[$i]['id'] === $id) { return $i; }
        }
        return null;
    }

    private function fail(string $message): void
    {
        $this->warning = $message;
        Logger::warn($message, 'live-translation');
        $this->disconnect();
    }

    public function disconnect(): void
    {
        ++$this->generation;
        $this->speaker = '';
        $this->status = '';
        $this->connected = false;
        if ($this->capturing) {
            $this->capturing = false;
            if (App::isAndroid()) { AndroidAudio::stopCapture(); AndroidAudio::stopPlayback(); }
            $this->capture?->close(); $this->capture = null;
        }
        foreach ($this->connections as $conn) { $conn->close(); }
        $this->connections = [];
        foreach ($this->macOutputs as $out) { $out->close(); }
        $this->macOutputs = [];
        $this->spoken = [];
        $this->activeId = ['me' => null, 'partner' => null];
        $this->lastTextAt = ['me' => 0, 'partner' => 0];
    }

    public function close(): void
    {
        if ($this->closed) { return; }
        $this->closed = true;
        $this->disconnect();
    }
}