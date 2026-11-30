# Live Translation / 实时翻译 (macOS)

A pure-PHP MyPHP desktop app for face-to-face live translation: instant on-device streaming speech recognition (`MyPHP\Audio\SpeechRecognizer` over Apple `Speech.framework`) paired with asynchronous streaming text translation (`gemini-3.1-flash-lite` over SSE). Original text appears word-by-word as you speak; translations stream asynchronously into the same chat bubble without blocking transcription.

## Run / 运行

Use an Apple Silicon Mac with PHP 8.4+ and `ext-ffi`. Set `GEMINI_API_KEY` in your shell, then run from the repository root:

```sh
bin/myphp dev examples/airpods-translate
```

1. 点击右上角「设置」选择双方语言（默认简体中文 ↔ 英语）及输出设备（例如「我听」选 AirPods，「对方听」选 Mac 扬声器，也可仅看字幕）。
2. 点击右上角「开始」并授予麦克风与语音识别权限。
3. 轮流点击底部「我讲话」或「对方讲话」。说话的同时原文会实时逐字显示，后台异步流式翻译出译文；停顿超过 2.5 秒会自动开启下一条气泡。
4. 可通过 `GEMINI_TRANSLATE_MODEL` 覆盖翻译模型（默认 `gemini-3.1-flash-lite`）。

### Verification

```sh
php tests/run.php audio_capture pcm_stream airpods_translate examples_no_swift
```