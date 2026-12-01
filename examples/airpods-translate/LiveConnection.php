<?php
declare(strict_types=1);

namespace Examples\AirPodsTranslate;

use MyPHP\Logger;
use MyPHP\Plugins\WebSocket\{Client, Options};
use RuntimeException;
use Throwable;

/** Gemini Live's continuous audio-to-audio translation protocol over MyPHP's native WebSocket client. */
final class LiveConnection
{
    public const string MODEL = 'gemini-3.5-live-translate-preview';
    public const int INPUT_RATE = 16000, OUTPUT_RATE = 24000;
    public const int CHUNK_BYTES = self::INPUT_RATE * 2 / 10; // 100 ms of mono PCM16
    private const string URL = 'wss://generativelanguage.googleapis.com/ws/google.ai.generativelanguage.v1beta.GenerativeService.BidiGenerateContent';
    private const int QUEUE_LIMIT = 20;
    private const array LANGUAGE_NAMES = [
        'zh-Hans' => 'Mandarin Chinese', 'en' => 'English', 'ja' => 'Japanese',
        'ko' => 'Korean', 'fr' => 'French', 'de' => 'German', 'es' => 'Spanish',
    ];

    private Client $socket;
    private string $pcm = '';
    private bool $ready = false;
    private readonly int $deadline;

    public function __construct(string $key, private readonly string $model, private readonly string $target, private readonly string $source = 'auto')
    {
        if (!self::validModel($model)) { throw new RuntimeException('GEMINI_LIVE_MODEL 必须是模型短名称（不含 models/ 前缀）。'); }
        if ($source !== 'auto' && self::languageCode($source) === null) { throw new RuntimeException('源语言提示不是有效的语言代码。'); }
        $this->socket = new Client(self::URL, [['x-goog-api-key', $key]], options: new Options(maxMessageSize: 1 << 20));
        $this->deadline = hrtime(true) + 30_000_000_000;
    }

    public static function validModel(string $model): bool { return preg_match('/\Agemini-[a-z0-9]+(?:[.-][a-z0-9]+)*\z/', $model) === 1; }

    public static function setup(string $model, string $target, string $source = 'auto'): string
    {
        $setup = [
            'model' => "models/$model",
            'inputAudioTranscription' => $source === 'auto' ? (object)[] : ['languageCodes' => [$source]],
            'outputAudioTranscription' => (object)[],
            'generationConfig' => ['responseModalities' => ['AUDIO'], 'translationConfig' => ['targetLanguageCode' => $target, 'echoTargetLanguage' => false]],
        ];
        if ($source !== 'auto') {
            $srcName = self::LANGUAGE_NAMES[$source] ?? $source;
            $dstName = self::LANGUAGE_NAMES[$target] ?? $target;
            $setup['systemInstruction'] = ['parts' => [['text' => "The speaker is speaking {$srcName}. Translate their speech into {$dstName}."]]];
        }
        return json_encode(['setup' => $setup], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public static function audio(string $pcm): string
    {
        return json_encode(['realtimeInput' => ['audio' => ['mimeType' => 'audio/pcm;rate=' . self::INPUT_RATE, 'data' => base64_encode($pcm)]]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @return list<array<string,mixed>> */
    public static function decode(string $message): array
    {
        $reply = json_decode($message, true);
        if (!is_array($reply)) { throw new RuntimeException('无法解析 Gemini Live 响应。'); }
        if (isset($reply['error'])) {
            $detail = is_array($reply['error']) && is_string($reply['error']['message'] ?? null)
                ? trim(preg_replace('/\s+/', ' ', $reply['error']['message']) ?? '')
                : '';
            if ($detail !== '') {
                Logger::warn('Gemini Live server error: ' . mb_substr($detail, 0, 200), 'live-translation');
                throw new RuntimeException('Gemini Live 拒绝了会话：' . mb_substr($detail, 0, 120));
            }
            throw new RuntimeException('Gemini Live 拒绝了会话。请确认模型和密钥权限。');
        }
        if (isset($reply['goAway'])) { throw new RuntimeException('Gemini Live 会话即将结束，请重新开始。'); }
        $events = [];
        if (isset($reply['setupComplete'])) { $events[] = ['type' => 'ready']; }
        $content = $reply['serverContent'] ?? [];
        if (!is_array($content)) { throw new RuntimeException('无法解析 Gemini Live 响应。'); }
        foreach (['inputTranscription' => 'source', 'outputTranscription' => 'translation'] as $field => $channel) {
            $t = $content[$field] ?? null;
            if (is_array($t)) {
                $events[] = [
                    'type' => 'transcript', 'channel' => $channel, 'text' => is_string($t['text'] ?? null) ? $t['text'] : '',
                    'finished' => ($t['finished'] ?? false) === true, 'languageCode' => self::languageCode($t['languageCode'] ?? null),
                ];
            }
        }
        if (($content['turnComplete'] ?? false) === true || ($content['interrupted'] ?? false) === true) { $events[] = ['type' => 'boundary']; }
        $parts = $content['modelTurn']['parts'] ?? [];
        if (!is_array($parts)) { throw new RuntimeException('无法解析 Gemini Live 响应。'); }
        foreach ($parts as $part) {
            if (!is_array($part)) { continue; }
            $audio = $part['inlineData'] ?? null;
            if (!is_array($audio)) { continue; }
            $mime = $audio['mimeType'] ?? '';
            $pcm = is_string($audio['data'] ?? null) ? base64_decode($audio['data'], true) : false;
            if (!is_string($mime) || !self::isOutputPCM($mime) || $pcm === false || strlen($pcm) % 2 !== 0) {
                throw new RuntimeException('Gemini Live 返回了无法播放的音频格式。');
            }
            if ($pcm !== '') { $events[] = ['type' => 'audio', 'pcm' => $pcm]; }
        }
        return $events;
    }

    public static function languageCode(mixed $code): ?string
    {
        return is_string($code) && strlen($code) <= 35 && preg_match('/\A[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*\z/', $code) === 1 ? $code : null;
    }

    public static function isOutputPCM(string $mime): bool
    {
        $parts = array_map('trim', explode(';', $mime));
        if (array_shift($parts) !== 'audio/pcm') { return false; }
        foreach ($parts as $part) { if (str_starts_with($part, 'rate=') && $part !== 'rate=' . self::OUTPUT_RATE) { return false; } }
        return true;
    }

    public function isReady(): bool { return $this->ready; }

    public function poll(): array
    {
        if (!$this->ready && hrtime(true) > $this->deadline) { throw new RuntimeException('Gemini Live 连接超时。'); }
        try { $messages = $this->socket->poll(); }
        catch (Throwable $e) {
            Logger::warn('Gemini Live transport error: ' . $e->getMessage(), 'live-translation');
            throw new RuntimeException('Gemini Live 连接失败或断开：' . mb_substr($e->getMessage(), 0, 120), 0, $e);
        }
        $events = [];
        foreach ($messages as $m) {
            if ($m['type'] === 'open') {
                $this->socket->sendText(self::setup($this->model, $this->target, $this->source));
            } elseif ($m['type'] === 'close') {
                throw new RuntimeException('Gemini Live 连接已关闭（WebSocket ' . $m['code'] . '）。请重新开始。');
            } else {
                foreach (self::decode($m['data']) as $event) {
                    if ($event['type'] === 'ready') { $this->ready = true; }
                    $events[] = $event;
                }
            }
        }
        return $events;
    }

    public function sendPCM(string $pcm): void
    {
        if (!$this->ready || $pcm === '') { return; }
        if (strlen($pcm) % 2 !== 0) { throw new RuntimeException('录音数据不是完整的 PCM16 帧。'); }
        if (strlen($this->pcm) + strlen($pcm) > self::QUEUE_LIMIT * self::CHUNK_BYTES + self::CHUNK_BYTES - 2) {
            throw new RuntimeException('录音积压超过两秒，请重新开始。');
        }
        $this->pcm .= $pcm;
        while (strlen($this->pcm) >= self::CHUNK_BYTES) {
            $packet = self::audio(substr($this->pcm, 0, self::CHUNK_BYTES));
            $frameBytes = strlen($packet) + 8;
            if ($this->socket->pendingBytes() + $frameBytes > self::QUEUE_LIMIT * $frameBytes) {
                throw new RuntimeException('网络发送积压超过两秒，请检查网络后重新开始。');
            }
            $this->socket->sendText($packet);
            $this->pcm = substr($this->pcm, self::CHUNK_BYTES);
        }
    }

    public function close(): void
    {
        $this->ready = false;
        $this->pcm = '';
        $this->socket->close();
    }
}