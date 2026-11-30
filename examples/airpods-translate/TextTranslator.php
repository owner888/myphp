<?php
declare(strict_types=1);

namespace Examples\AirPodsTranslate;

use Closure;
use MyPHP\{Http, Logger};
use RuntimeException;

/** Streaming text-to-text translation via Gemini SSE (runs asynchronously inside an App::go fiber). */
final class TextTranslator
{
    public const string DEFAULT_MODEL = 'gemini-3.1-flash-lite';
    private const array NAMES = [
        'zh-Hans' => 'Simplified Chinese', 'en' => 'English', 'ja' => 'Japanese',
        'ko' => 'Korean', 'fr' => 'French', 'de' => 'German', 'es' => 'Spanish',
    ];

    public static function validModel(string $model): bool
    {
        return preg_match('/\A[a-z0-9]+(?:[.-][a-z0-9]+)*\z/', $model) === 1;
    }

    /**
     * Streams a translation of $text from $source to $target, calling $onUpdate($fullSoFar) as chunks arrive.
     * @param Closure(string): void $onUpdate
     */
    public static function stream(string $key, string $model, string $source, string $target, string $text, Closure $onUpdate): string
    {
        $src = self::NAMES[$source] ?? $source;
        $dst = self::NAMES[$target] ?? $target;
        $payload = json_encode([
            'contents' => [['parts' => [['text' => "Translate the following {$src} speech transcript into natural {$dst}. Output ONLY the translation, with no quotes or explanation:\n{$text}"]]]],
            'generationConfig' => [
                'thinkingConfig' => ['thinkingLevel' => 'MINIMAL'],
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:streamGenerateContent?alt=sse";
        $buffer = '';
        $translated = '';

        $res = Http::request(
            'POST',
            $url,
            ['Content-Type' => 'application/json', 'x-goog-api-key' => $key],
            $payload,
            timeout: 20.0,
            onData: static function (string $chunk) use (&$buffer, &$translated, $onUpdate): void {
                $buffer .= $chunk;
                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $pos));
                    $buffer = substr($buffer, $pos + 1);
                    if (!str_starts_with($line, 'data:')) { continue; }
                    $json = json_decode(trim(substr($line, 5)), true);
                    if (!is_array($json)) { continue; }
                    $parts = $json['candidates'][0]['content']['parts'] ?? [];
                    foreach ($parts as $part) {
                        if (($part['thought'] ?? false) === true) { continue; }
                        $delta = $part['text'] ?? '';
                        if (is_string($delta) && $delta !== '') {
                            $translated .= $delta;
                            $onUpdate(trim($translated));
                        }
                    }
                }
            },
        );

        if ($res->status !== 200) {
            $err = $res->json();
            $detail = is_array($err) && is_string($err['error']['message'] ?? null) ? trim($err['error']['message']) : "HTTP {$res->status}";
            Logger::warn("Gemini translate failed: {$detail}", 'live-translation');
            throw new RuntimeException('翻译失败：' . mb_substr($detail, 0, 120));
        }

        // Handle any trailing buffered line without newline.
        if (str_starts_with(trim($buffer), 'data:')) {
            $json = json_decode(trim(substr(trim($buffer), 5)), true);
            $delta = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
            if (is_string($delta) && $delta !== '') {
                $translated .= $delta;
                $onUpdate(trim($translated));
            }
        }
        return trim($translated);
    }
}