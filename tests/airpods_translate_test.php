<?php
declare(strict_types=1);

namespace MyPHP\Tests;

use Examples\AirPodsTranslate\{LiveConnection, TranslationSession};
use MyPHP\UI\Content;
use MyPHP\UI\Reactive\Observer;

$root = __DIR__ . '/../examples/airpods-translate';
require_once "$root/AndroidAudio.php";
require_once "$root/LiveConnection.php";
require_once "$root/TranslationSession.php";

// LiveConnection protocol checks
check(LiveConnection::validModel(LiveConnection::MODEL), 'default Live model ID is valid');
check(!LiveConnection::validModel('models/' . LiveConnection::MODEL), 'only short model IDs allowed');
$hinted = json_decode(LiveConnection::setup(LiveConnection::MODEL, 'en', 'zh-Hans'));
same(['zh-Hans'], $hinted->setup->inputAudioTranscription->languageCodes, 'source hint sent');
check(str_contains($hinted->setup->systemInstruction->parts[0]->text ?? '', 'Mandarin Chinese'), 'systemInstruction sets speaker language');
$decoded = LiveConnection::decode('{"serverContent":{"inputTranscription":{"text":"你好","finished":false,"languageCode":"zh"},"outputTranscription":{"text":"Hello","languageCode":"en"},"modelTurn":{"parts":[{"inlineData":{"mimeType":"audio/pcm;rate=24000","data":"AQI="}}]}}}');
same(3, count($decoded), 'source, translation and 24kHz PCM decoded');

// PCM routing
$pcm = "\1\2\3\4"; $sil = "\0\0\0\0";
same(['me' => $pcm, 'partner' => $sil], TranslationSession::routePCM($pcm, 'me'), 'only active speaker gets real mic PCM');
same(['me' => $sil, 'partner' => $pcm], TranslationSession::routePCM($pcm, 'partner'), 'partner gets real mic PCM');

// UI & reactive checks
$session = new TranslationSession(false);
$ui = new Headless(Content::file("$root/view.php", $session)->view, 402, 760);
$ui->frame();
same('en', $session->appLocale, 'default app language is English');
check($ui->byText('Chinese') !== null && $ui->byText('English') !== null, 'bottom language switcher renders in English by default');

// Settings dirty tracking: checkmark disabled until a form value changes
$session->openSettings();
check(!$session->hasSettingsChanges(), 'checkmark starts disabled with no edits');
$session->appLocale = 'zh-Hans';
check($session->hasSettingsChanges(), 'editing any setting enables checkmark');
$session->saveSettings();
check(!$session->hasSettingsChanges() && !$session->showSettings, 'saving clears dirty state and closes sheet');
$ui->frame();
check($ui->byText('中文') !== null && $ui->byText('英语') !== null, 'saved zh-Hans updates labels');
$session->appLocale = 'en';
$session->applyLocale();

$session->swapLanguages();
same(['en', 'zh-Hans'], [$session->myLanguage, $session->partnerLanguage], 'swapLanguages works');
$session->swapLanguages();

$key = getenv('GEMINI_API_KEY');
putenv('GEMINI_API_KEY');
try {
    $session->apiKeyInput = '';
    $session->speak('me');
    check($session->showSettings && str_contains($session->warning, 'API Key'), 'missing key opens settings');
    $session->showSettings = false;
} finally {
    putenv($key === false ? 'GEMINI_API_KEY' : "GEMINI_API_KEY=$key");
}

// Reactive update + streaming continuous Live captions
$requestedFrames = 0;
$ui->rt->requestFrame = static function () use (&$requestedFrames): void { $requestedFrames++; };
$session->accept('me', ['type' => 'transcript', 'channel' => 'source', 'text' => '你好，医生。', 'finished' => false, 'languageCode' => 'zh']);
$session->accept('me', ['type' => 'transcript', 'channel' => 'translation', 'text' => ' Hello, doctor.', 'finished' => false, 'languageCode' => 'en']);
Observer::sync();
check($requestedFrames >= 1, 'reactive Observer::sync() triggers requestFrame');
$ui->frame();
same(['你好，医生。', 'Hello, doctor.'], [$session->messages[0]['source'], $session->messages[0]['translation']], 'source and translation paired in one bubble');
check($ui->byText('Hello, doctor.') !== null, 'translation rendered');

$session->accept('partner', ['type' => 'transcript', 'channel' => 'source', 'text' => 'How can I help?', 'finished' => true, 'languageCode' => 'en']);
$session->accept('partner', ['type' => 'transcript', 'channel' => 'translation', 'text' => '我能怎么帮你？', 'finished' => true, 'languageCode' => 'zh']);
same(['me', 'partner'], [$session->messages[0]['speaker'], $session->messages[1]['speaker']], 'chronological top-to-bottom order');

$session->deleteMessage($session->messages[0]['id']);
same(1, count($session->messages), 'deleteMessage removes one bubble');
$session->clearHistory();
same([], $session->messages, 'clearHistory empties chat');
$session->close();

// Android Window::bounds() must return int points, not float pixels
$aw = (new \ReflectionClass(\MyPHP\Platform\Android\Window::class))->newInstanceWithoutConstructor();
(new \ReflectionProperty($aw, 'surfaceWidth'))->setValue($aw, 1440);
(new \ReflectionProperty($aw, 'surfaceHeight'))->setValue($aw, 3200);
(new \ReflectionProperty($aw, 'density'))->setValue($aw, 3.5);
$b = $aw->bounds();
same([0, 0, 411, 914], [$b->x, $b->y, $b->width, $b->height], 'Android Window::bounds() converts pixels to integer points');
$cb = $aw->contentBounds();
same([0, 0, 411, 914], [$cb->x, $cb->y, $cb->width, $cb->height], 'Android Window::contentBounds() matches bounds()');