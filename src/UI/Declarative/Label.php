<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\UI\Context;
use MyPHP\UI\Image;
use MyPHP\UI\Node;
use MyPHP\UI\SVG;

/**
 * Label, as SwiftUI's: an icon (a system symbol, or an SVG) and a title, side by side. Its title is the key of its
 * translation, or a Text: Label(Text(verbatim: $document->name), systemImage: 'doc') shows what the user wrote as it is.
 */
final class Label extends View
{
    /** The title's key; of a Text, its text. */
    public readonly string $title;
    /** The title when a Text gives it, shown and said as that Text is. */
    public readonly ?Text $text;

    public function __construct(
        string|Text $title,
        public readonly ?string $systemImage = null,
        public readonly SVG|Image|null $image = null,
    ) {
        $this->text = $title instanceof Text ? $title : null;
        $this->title = $title instanceof Text ? $title->text : $title;
    }

    protected function build(Context $c, Env $env): ?Node
    {
        $style = $env->labelStyle ?? \LabelStyle::automatic;
        $icon =
            $this->image !== null
            || $this->systemImage !== null && \MyPHP\App::backend()->symbols()->exists($this->systemImage); // a symbol the system has
        $showIcon = $style !== \LabelStyle::titleOnly;
        $showTitle = $style !== \LabelStyle::iconOnly || !$icon; // its icon alone, where there is one: else its title
        $n = $c->open(new Node(Node::CONTAINER, Node::ROW, 0, 6))->alignItems(Node::CENTER);
        if ($showIcon && $this->systemImage !== null && ($icon || !$showTitle)) {
            new ImageView(null, $this->systemImage)->render($c, $env->along(Node::ROW));
        }
        if ($showIcon && $this->image !== null) {
            $size = $env->theme->fontSize * 1.2;
            if ($this->image instanceof Image) {
                $c->image($this->image, $size, $size)->role(\MyPHP\UI\Role::NONE);
            } else {
                $c->icon($this->image, $size, $env->color?->rgb($env) ?? $env->theme->text);
            }
        }
        if ($showTitle) {
            ($this->text ?? new Text($this->title))->render($c, $env->along(Node::ROW));
        }
        $c->end();
        $said = Localized::string($this->text ?? $this->title, $env);
        $n->label($said);
        if (!$showTitle) {
            $n->tooltip($said);
        } // its title on hover, as a toolbar's icon says it
        return $n;
    }

    /** The style of the Labels of a toolbar's items: their icons alone, as SwiftUI's toolbar, unless the app chose one. @internal */
    public static function inToolbar(Env $env): \LabelStyle
    {
        return $env->labelStyle !== null && $env->labelStyle !== \LabelStyle::automatic
            ? $env->labelStyle
            : \LabelStyle::iconOnly;
    }
}
