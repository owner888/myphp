<?php
declare(strict_types=1);

namespace MyPHP\Tests;

use Examples\AirPodsTranslate\{TextTranslator, TranslationSession};
use MyPHP\Audio\{CapturePermission, DevicePcmStream, SpeechRecognizer};
use MyPHP\UI\Content;
use MyPHP\UI\Reactive\Observer;

$root = __DIR__ . '/../examples/airpods-translate';
require_once "$root/TextTranslator.php";
require_once "$root/TranslationSession.php";

// Translator & speech locale checks
check(TextTranslator::validModel(TextTranslator::DEFAULT_MODEL), 'default text translator model is valid');
check(!TextTranslator::validModel('models/gemini-3.1-flash-lite') && !TextTranslator::validModel('bad/model'), 'only short model IDs allowed');
same(['zh-CN', 'en-US', 'ja-JP'], [
    TranslationSession::speechLocale('zh-Hans'),
    TranslationSession::speechLocale('en'),
    TranslationSession::speechLocale('ja'),
], 'speech locales mapped for Apple Speech.framework');

if (SpeechRecognizer::supported()) {
    check(SpeechRecognizer::permission() instanceof CapturePermission, 'speech authorization readable without prompt');
}

// UI & validation checks
$session = new TranslationSession(false);
$ui = new Headless(Content::file("$root/view.php", $session)->view, 640, 720);
$ui->frame();
check(!$session->active && $ui->byText('开始') !== null && $ui->byText('设置') !== null, 'minimal toolbar rendered');
check($ui->byText('我讲话（简体中文）') !== null && $ui->byText('对方讲话（英语）') !== null, 'bottom turn buttons rendered');
$ui->clickText('设置');
$ui->frame();
check($session->showSettings, 'settings sheet opens');
$session->showSettings = false;
$ui->frame();

$key = getenv('GEMINI_API_KEY');
putenv('GEMINI_API_KEY');
try {
    $ui->clickText('开始');
    $ui->frame();
    check(!$session->active && str_contains($session->warning, 'GEMINI_API_KEY'), 'missing key never starts capture');
    putenv('GEMINI_API_KEY=placeholder');
    $session->partnerLanguage = 'zh-Hans';
    $session->toggle();
    check(!$session->active && str_contains($session->warning, '不同'), 'same languages rejected');
    $session->partnerLanguage = 'en';
} finally {
    putenv($key === false ? 'GEMINI_API_KEY' : "GEMINI_API_KEY=$key");
}

// Instant streaming ASR updates the same bubble immediately and wakes the window via reactive Observer::sync()
$requestedFrames = 0;
$ui->rt->requestFrame = static function () use (&$requestedFrames): void { $requestedFrames++; };
$session->onTranscript('me', '你好', false);
Observer::sync();
check($requestedFrames >= 1, 'reactive Observer::sync() calls Runtime::$requestFrame without manual Window::invalidate()');
$ui->frame();
same(1, count($session->messages), 'first partial creates one chat bubble');
same('你好', $session->messages[0]['source'], 'source text appears immediately');
check($ui->byText('你好') !== null, 'partial source rendered in chat feed');

$session->onTranscript('me', '你好，医生。', false);
same(1, count($session->messages), 'subsequent partials update the same bubble in place');
same('你好，医生。', $session->messages[0]['source'], 'updated partial text');

// Simulate starting a second bubble for partner
(new \ReflectionProperty($session, 'activeMsgId'))->setValue($session, null);
$session->onTranscript('partner', 'Hello, how can I help?', false);
same(2, count($session->messages), 'partner utterance appends below');
same(['me', 'partner'], [$session->messages[0]['speaker'], $session->messages[1]['speaker']], 'chronological top-to-bottom order');

$ui->frame();
$ui->clickText('清空');
$ui->frame();
same([], $session->messages, 'clear empties chat history');
$session->close();
check(!$session->active, 'close releases session');

if (DevicePcmStream::supported()) {
    $stream = new DevicePcmStream('unavailable-device');
    try { $stream->play(); check(false, 'unavailable output must fail'); } catch (\RuntimeException) { check(true, 'unavailable output fails without fallback'); }
    $stream->close();
}