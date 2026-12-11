<?php
declare(strict_types=1);

namespace MyPHP\UI;

use Color;
use Font;
use HorizontalAlignment;
use MyPHP\UI\Declarative\View;
use Weight;

/** Reusable floating Toast pill view (SF symbol badge + message + optional subtitle) for any MyPHP app. */
final class ToastView
{
    public static function render(string $icon, string $text, ?string $subtitle = null, string $id = 'toast-view'): View
    {
        return HStack(spacing: 8)(
            Image(systemName: $icon)->font(Font::system(12, Weight::medium))->foregroundStyle(Color::primary)
                ->frame(width: 14, height: 14)->padding(4)->background(Color::primary->opacity(0.08))->cornerRadius(6),
            VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                Text(verbatim: $text)->font(Font::system(12, Weight::medium))->foregroundStyle(Color::primary),
                $subtitle !== null && $subtitle !== '' ? Text(verbatim: $subtitle)->font(Font::caption)->foregroundStyle(Color::secondary) : null,
            ),
        )->padding(10)->background(Color::secondarySystemBackground)->cornerRadius(12)
            ->overlay(RoundedRectangle(cornerRadius: 12)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false))
            ->shadow(Color::black->opacity(0.22), radius: 10, y: 4)->allowsHitTesting(false)->id($id);
    }
}
