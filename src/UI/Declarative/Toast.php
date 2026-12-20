<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Color;
use Font;
use HorizontalAlignment;
use MyPHP\UI\Context;
use MyPHP\UI\Node;
use Weight;

/**
 * Floating Toast notification view (SF symbol badge + title + optional subtitle).
 */
final class Toast extends View
{
    public function __construct(
        public readonly string $title,
        public readonly ?string $systemImage = null,
        public readonly ?string $subtitle = null,
    ) {}

    protected function build(Context $c, Env $env): ?Node
    {
        $view = \HStack(spacing: 8)(
            \Image(systemName: $this->systemImage ?? 'info.circle')
                ->font(Font::system(12, Weight::medium))
                ->foregroundStyle(Color::primary)
                ->frame(width: 14, height: 14)
                ->padding(4)
                ->background(Color::primary->opacity(0.08))
                ->cornerRadius(6),
            \VStack(alignment: HorizontalAlignment::leading, spacing: 2)(
                \Text(verbatim: $this->title)->font(Font::system(12, Weight::medium))->foregroundStyle(Color::primary),
                $this->subtitle !== null && $this->subtitle !== ''
                    ? \Text(verbatim: $this->subtitle)->font(Font::caption)->foregroundStyle(Color::secondary)
                    : null,
            ),
        )
            ->padding(10)
            ->background(Color::secondarySystemBackground)
            ->cornerRadius(12)
            ->overlay(
                \RoundedRectangle(cornerRadius: 12)->stroke(Color::primary->opacity(0.12), 1)->allowsHitTesting(false),
            )
            ->shadow(Color::black->opacity(0.22), radius: 10, y: 4)
            ->allowsHitTesting(false);
        return $view->render($c, $env);
    }
}
