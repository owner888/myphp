<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\UI\Context;
use MyPHP\UI\Node;

/** A color as a view, as SwiftUI's Color in a stack: it fills the room it is given. */
final class ColorView extends View
{
    public function __construct(
        public readonly ColorValue $color,
    ) {}

    protected function hitTestable(): bool
    {
        return $this->color->alpha > 0;
    } // Color.clear takes none, as SwiftUI's

    protected function build(Context $c, Env $env): ?Node
    {
        $n = $c->attach(
            new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1, null, $this->color->rgb($env)),
        )->alignSelf(Node::STRETCH);
        $n->background(...self::movingColor(
            $c,
            $n,
            'color',
            $this->color->rgb($env),
            $this->color->alphaIn($env),
            $env->animation ?? Transaction::current($c),
        )); // its color goes over to another under an animation
        return $n;
    }
}
