<?php

declare(strict_types=1);

namespace MyPHP\Platform\iOS;

use Closure;
use MyPHP\{App, L10n, MessageOptions, MessageResult, OpenDialogOptions, SaveDialogOptions, Window};
use MyPHP\Native\iOS;
use MyPHP\Platform;
use MyPHP\Platform\FileTypes;
use MyPHP\Platform\Unsupported;
use MyPHP\RunLoop;

/**
 * iOS's dialogs: UIAlertController; for files UIDocumentPickerViewController, or PHPickerViewController
 * when the filters name only pictures and films (main.m, myphp_ios_pick_files). What is opened is a
 * copy in tmp/open/<id>/ under its name (a document picker's URL is security scoped, a photo has
 * no path). Saving has no dialog on iOS (a file is exported once written): Unsupported.
 */
final class Dialogs implements Platform\Dialogs
{
    private static int $nextCallbackId = 1;

    public function message(MessageOptions $o, array $buttons, int $cancel): MessageResult
    {
        RunLoop::task();
        $id = self::$nextCallbackId++;
        $title = $o->title !== '' ? $o->title : $o->message;
        $detail = $o->title !== '' ? $o->detail : ($o->detail !== '' ? $o->detail : $o->message);
        if ($title === $detail) {
            $detail = '';
        }

        $f = iOS::ffi();
        $btnCount = count($buttons);
        $btnArray = null;
        $destructive = null;
        $keep = [];
        if ($btnCount > 0) {
            $btnArray = $f->new("char*[$btnCount]");
            $destructive = $f->new("unsigned char[$btnCount]");
            foreach ($buttons as $i => $btn) {
                $destructive[$i] = (int) in_array($i, $o->destructiveButtons, true);
                $keep[] = $buf = $f->new('char[' . (strlen($btn) + 1) . ']');
                \FFI::memcpy($buf, $btn, strlen($btn));
                $btnArray[$i] = $f->cast('char*', \FFI::addr($buf));
            }
        }

        $f->myphp_ios_show_message(
            $title,
            $detail,
            $btnArray !== null ? \FFI::addr($btnArray[0]) : null,
            $btnCount,
            $destructive !== null ? \FFI::addr($destructive[0]) : null,
            $cancel,
            $o->defaultButton,
            $id,
        );

        $result = -1;
        RunLoop::await(static function () use ($f, $id, &$result): bool {
            $result = $f->myphp_ios_get_dialog_result($id);
            return $result >= 0;
        });

        return new MessageResult($result, false);
    }

    public function prompt(
        ?Window $window,
        string $prompt,
        string $default,
        string $detail = '',
        ?Closure $check = null,
    ): ?string {
        RunLoop::task();
        if ($window?->isDestroyed()) {
            return null;
        }
        $id = self::$nextCallbackId++;
        $f = iOS::ffi();
        $t = L10n::in(App::locale());
        if (!$f->myphp_ios_prompt($id, $prompt, $detail, $default, $t->get('ok'), $t->get('cancel'))) {
            return null;
        }
        try {
            $validated = null;
            while (true) {
                RunLoop::await(static fn() => $f->myphp_ios_prompt_state($id) !== 0);
                $state = $f->myphp_ios_prompt_state($id);
                if ($window?->isDestroyed() || $state === 3) {
                    return null;
                }
                $text = $f->myphp_ios_prompt_text($id);
                if ($text === null || $state === 2) {
                    return $text === $validated ? $text : null;
                }
                $error = $check === null ? '' : $check($text);
                $validated = $error === '' ? $text : null;
                $f->myphp_ios_prompt_check($id, $text, $error === '' ? $detail : $error, (int) ($error === ''));
            }
        } finally {
            $f->myphp_ios_prompt_close($id);
            // A native alert can return while the underlying window is idle.
            $window?->invalidate();
        }
    }

    public function login(?Window $window, string $prompt, string $detail, string $user, string $password): ?array
    {
        throw new Unsupported('Dialog::login is not supported on iOS: ask in the window, with inputs');
    }

    public function open(OpenDialogOptions $o): array
    {
        if ($o->directory) {
            throw new Unsupported('Dialog::open of a directory is not supported on iOS: files are chosen one by one');
        }
        $ext = FileTypes::extensions($o->filters);
        $photos = FileTypes::mediaOnly($ext);
        RunLoop::task();
        $id = self::$nextCallbackId++;
        $f = iOS::ffi();
        $n = count($ext);
        $arr = $f->new('char*[' . max(1, $n) . ']');
        $keep = [];
        foreach ($ext as $i => $e) {
            $keep[] = $buf = $f->new('char[' . (strlen($e) + 1) . ']');
            \FFI::memcpy($buf, $e, strlen($e));
            $arr[$i] = $f->cast('char*', \FFI::addr($buf));
        }
        $f->myphp_ios_pick_files(
            \FFI::addr($arr[0]), $n, $o->multiple ? 1 : 0, $photos ? 1 : 0, $id,
            $o->maxDimension ?? 0, $o->quality ?? 0.0,
        );
        $buf = $f->new('char[65536]');
        RunLoop::await(static fn() => $f->myphp_ios_take_files_result($id, $buf, 65536) >= 0);
        $answer = \FFI::string($buf);
        if ($answer !== '' && $answer[0] === '!') {
            throw new \RuntimeException('file dialog: ' . substr($answer, 1));
        }
        return $answer === '' ? [] : explode("\n", $answer);
    }

    public function save(SaveDialogOptions $o): string
    {
        throw new Unsupported('Dialog::save is not supported on iOS: write the file, then share it');
    }

    public function chooseForPage(Window $window, bool $multiple, bool $dirs): ?array
    {
        if ($dirs) {
            throw new Unsupported('a page choosing a directory is not supported on iOS');
        }
        $files = $this->open(new OpenDialogOptions(multiple: $multiple));
        return $files === [] ? null : $files;
    }
}
