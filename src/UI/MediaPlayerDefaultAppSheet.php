<?php

declare(strict_types=1);

namespace MyPHP\UI;

use MyPHP\Dialog;
use MyPHP\MessageOptions;
use MyPHP\Window;
use MyPHP\WindowOptions;

/**
 * IINA's sheet that makes the app the default of the files it opens
 * (SetAsDefaultSheetWindow, 300 by 150): which of them, video, audio and
 * playlists, checked; OK makes it (Native\DefaultApp) and tells how it
 * went, Cancel does not.
 *
 * @internal MediaPlayerSettingsPages
 */
final class MediaPlayerDefaultAppSheet
{
    private const WIDTH = 300, HEIGHT = 150;
    /** The extensions of playlists, the third kind. */
    private const PLAYLISTS = ['m3u', 'm3u8', 'pls', 'cue'];

    public static function open(): void
    {
        $parent = Window::focused();
        $state = new class {
            public bool $video = true, $audio = true, $playlist = true;
        };
        $sheet = null;
        $close = function () use (&$sheet): void {
            \MyPHP\App::later(function () use (&$sheet): void {
                $sheet?->close();
            });
        };
        $sheet = new Window(new WindowOptions(
            parent: $parent,
            modal: true,
            width: self::WIDTH,
            height: self::HEIGHT,
            disableResize: true,
            content: Content::view(static fn() => \Representable(static fn(Context $c) => self::build(
                $c,
                $state,
                $close,
                $parent,
            ), fills: true)),
        ));
    }

    private static function build(Context $c, object $s, \Closure $close, ?Window $parent): Node
    {
        $t = $c->theme;
        $root = $c->column(0, 8, 1)->padding(24, 24, 24, 24)->background(MediaPlayerSettings::colors($t)['page']);
        $c->text(MediaPlayerSettings::tr($c, '$PleaseSelectTheMediaTypes'), 13, $t->text);
        $c->checkbox(MediaPlayerSettings::iina($c, 'sidebar.video'), $s->video);
        $c->checkbox(MediaPlayerSettings::iina($c, 'sidebar.audio'), $s->audio);
        $c->checkbox(MediaPlayerSettings::tr($c, '$Playlist'), $s->playlist);
        $c->column()->grow(1);
        $c->end();
        $c->row(0, 8)->fillWidth()->justify(Node::END)->alignItems(Node::CENTER);
        if (
            MediaPlayerSettings::pushButton($c, MediaPlayerSettings::tr($c, '$Cancel'), false)
            || $c->shortcut(Key::ESCAPE)
        ) {
            $close();
        }
        $ok = $c
            ->row()
            ->height(24)
            ->paddingX(12)
            ->radius(8)
            ->alignItems(Node::CENTER)
            ->role(Role::BUTTON)
            ->label(MediaPlayerSettings::tr($c, '$OK'))
            ->background($t->accent);
        $c->text(MediaPlayerSettings::tr($c, '$OK'), 13, $t->accentText);
        $c->end();
        if ($c->clicked($ok) || $c->shortcut(Key::RETURN)) {
            $close();
            $exts = array_values(array_filter(\MyPHP\Native\DeepLink::extensions(), fn(string $e) => match (true) {
                in_array($e, self::PLAYLISTS, true) => $s->playlist,
                in_array($e, \MyPHP\Media\Playlist::AUDIO, true) => $s->audio,
                default => $s->video,
            }));
            $text = MediaPlayerSettings::iina($c, 'alert.set_default.success');
            \MyPHP\App::after(0, function () use ($exts, $text, $parent): void {
                try {
                    [$ok, $failed] = \MyPHP\Native\DefaultApp::set($exts);
                    Dialog::message(new MessageOptions(parent: $parent, message: sprintf($text, $ok, $failed)));
                } catch (\RuntimeException $e) {
                    Dialog::message(new MessageOptions(parent: $parent, type: 'warning', message: $e->getMessage()));
                }
            });
        }
        $c->end();
        $c->end();
        return $root;
    }
}
