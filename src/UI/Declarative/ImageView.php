<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\UI\{Context, Direction, Image, Node, Painter, SVG, Theme};

/**
 * Image, as SwiftUI's: a picture (MyPHP\UI\Image, an SVG), a file's, or a
 * symbol of the system's (systemName: SF Symbols on Apple's systems), at
 * its size, or ->resizable() to the room ->frame() gives it.
 */
final class ImageView extends View
{
    private bool $resizable = false, $fit = false, $fill = false;
    private \ImageResizingMode $resizingMode = \ImageResizingMode::stretch;

    public function __construct(
        public readonly Image|SVG|null $image,
        public readonly ?string $systemName = null,
    ) {}

    /** Stretch into the available frame, or repeat a bitmap at its natural backing-pixel size with tile mode (SwiftUI Image.ResizingMode). */
    public function resizable(\ImageResizingMode $resizingMode = \ImageResizingMode::stretch): static
    {
        if (
            $resizingMode === \ImageResizingMode::tile
            && (!$this->image instanceof Image || $this->image->canvas !== null)
        ) {
            throw new \InvalidArgumentException('Tile mode requires a bitmap image.');
        }
        $this->resizable = true;
        $this->resizingMode = $resizingMode;
        return $this;
    }

    /** A resizable picture keeps its aspect ratio: as large as fits both proposed dimensions, as SwiftUI's scaledToFit. */
    public function scaledToFit(): static
    {
        $this->fit = true;
        $this->fill = false;
        return $this;
    }

    /** A resizable picture fills its room while keeping its aspect ratio, cropped where needed, as SwiftUI's scaledToFill. */
    public function scaledToFill(): static
    {
        $this->fill = true;
        $this->fit = false;
        return $this;
    }

    /** Sets the aspect ratio and content mode (.fit or .fill), as SwiftUI's aspectRatio(contentMode:). */
    public function aspectRatio(\ContentMode $contentMode = \ContentMode::fit): static
    {
        return $contentMode === \ContentMode::fill ? $this->scaledToFill() : $this->scaledToFit();
    }

    protected function hitTestable(): bool
    {
        return true;
    }

    protected function build(Context $c, Env $env): ?Node
    {
        if ($this->systemName !== null) {
            // A SwiftUI symbol with an explicit font uses that actual point
            // size/weight and the native aspect ratio, not a synthetic square.
            $explicit = $env->font?->size;
            $weight = $env->weight?->value ?? $env->font?->weight?->value ?? 400;
            if ($explicit === null && $env->font?->style !== null) {
                [$explicit, $preferredWeight] = \MyPHP\UI\Font::preferred(
                    $env->font->style,
                    $c->runtime?->touch ?? false,
                    $env->theme->textScale(),
                );
                $weight = $env->weight?->value ?? $env->font?->weight?->value ?? $preferredWeight;
            }
            $size = $explicit ?? (($env->symbolBase ?? $env->theme->fontSize) * 1.2); // preserve implicit control sizing
            if ($explicit === null && $env->theme->controlHeight > 0) {
                // A scaled implicit symbol must still fit the touch button with its two horizontal insets.
                $room = $env->theme->controlHeight - 2 * $env->theme->space(2);
                if ($room > 0 && $size > $room && $c->inToolbar()) {
                    $size = $room;
                }
            }
            $scale = $explicit === null ? 2.0 : $c->scale;
            // Resolve logical chevrons before the shared image cache. Physical left/right never mirror.
            $name = match ($this->systemName) {
                'chevron.backward' => $c->direction() === Direction::RightToLeft ? 'chevron.right' : 'chevron.left',
                'chevron.forward' => $c->direction() === Direction::RightToLeft ? 'chevron.left' : 'chevron.right',
                default => $this->systemName,
            };
            $img = Image::symbol(
                $name,
                $size,
                $env->color?->rgb($env) ?? $env->theme->text,
                \MyPHP\UI\Font::symbolWeight($weight),
                $scale,
            );
            $n = $c->attach(
                new Node(
                    Node::IMAGE,
                    0,
                    0,
                    0,
                    $explicit === null ? $size : $img->w / $scale,
                    $explicit === null ? $size : $img->h / $scale,
                ),
            );
            $n->image = $img;
            $n->alpha *= $env->color?->alphaIn($env) ?? 1.0; // the foreground's opacity too, not its color alone: foregroundStyle(Color::primary->opacity(0.7)), as SwiftUI's symbols
            return $n;
        }
        if ($this->image instanceof SVG && !$this->resizable) { // an icon, as a symbol: the font's size, the foreground color
            $svg = $this->image;
            $h = ($env->font?->size ?? $env->theme->fontSize) * 1.2;
            $color = $env->color?->rgb($env) ?? $env->theme->text;
            $n = $c->attach(new Node(Node::BOX, 0, 0, 0, ($h * $svg->w) / $svg->h, $h));
            $n->svg = $svg;
            $n->alpha *= $env->color?->alphaIn($env) ?? 1.0; // and its opacity, as a symbol's
            $n->draw(static function (Painter $p, array $r, Node $n) use ($svg, $color): void {
                $rgb = $n->ts?->color ?? $color;
                Painter::paintIcon(
                    $p->displayList(),
                    $p->textPainter(),
                    $svg,
                    $r[0],
                    $r[1],
                    $r[2],
                    $r[3],
                    $n->gray ? Theme::luminance($rgb) : $rgb,
                    $n->alpha,
                    $n->rotation,
                );
            });
            return $n;
        }
        $img = $this->image;
        if ($img instanceof SVG) {
            $n = $c->attach(new Node(Node::IMAGE, 0, 0, 0, $img->w, $img->h));
            $n->svg = $img;
        } else {
            $n = $c->attach(new Node(Node::IMAGE, 0, 0, 0, $img->w / $c->scale, $img->h / $c->scale));
            $n->image = $img;
        }
        if ($this->resizable) {
            [$w, $h] = [$n->fw, $n->fh];
            $n->size(0, 0); // its own size let go: the room's
            if ($this->resizingMode === \ImageResizingMode::tile) {
                $n->tileScale = $c->scale;
                View::takeRoom($n, $env->axis, View::FLEX_X | View::FLEX_Y);
            } elseif ($this->fit && $w > 0 && $h > 0) {
                $n->aspectRatio($w / $h)->fit(Node::CONTAIN);
                $n->fitsImage = true;
                View::takeRoom($n, $env->axis, View::FLEX_X);
            } elseif ($this->fill) {
                $n->fit(Node::COVER);
                View::takeRoom($n, $env->axis, View::FLEX_X | View::FLEX_Y);
            } else {
                $n->fit(Node::FILL_BOX);
                View::takeRoom($n, $env->axis, View::FLEX_X | View::FLEX_Y);
            }
        }
        return $n;
    }
}
