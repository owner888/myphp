<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use Closure;
use MyPHP\UI\Context;
use MyPHP\UI\Node;

/**
 * ControlGroup, as SwiftUI's: groups related controls visually in a compact
 * horizontal bar.
 */
final class ControlGroup extends View
{
    /** @var list<mixed> */
    private array $content = [];

    public function __construct(
        public readonly string $title = '',
    ) {}

    public function __invoke(View|Closure|array|null ...$content): static
    {
        $this->content = $content;
        return $this;
    }

    protected function build(Context $c, Env $env): ?Node
    {
        if ($c->inToolbar()) {
            return $this->capsule($c, $env);
        }
        $n = $c
            ->open(new Node(Node::CONTAINER, Node::ROW, 2, 2))
            ->alignItems(Node::CENTER)
            ->radius(8)
            ->background($env->theme->surface)
            ->border(1, $env->theme->border);
        if ($this->title !== '') {
            $n->label(Localized::string($this->title, $env));
        }
        View::renderAll($c, $env->along(Node::ROW)->with(['buttonStyle' => \ButtonStyle::borderless]), $this->content);
        $c->end();
        return $n;
    }

    /** In a toolbar, as SwiftUI's on macOS 26: the controls in one capsule, a hairline between them (System Settings' Back and Forward). */
    private function capsule(Context $c, Env $env): Node
    {
        $t = $env->theme;
        $n = $c
            ->open(new Node(Node::CONTAINER, Node::ROW, 2, 0))
            ->alignItems(Node::CENTER)
            ->radius(16)
            ->background($t->dark ? 0xffffff : 0x000000, $t->dark ? 0.08 : 0.04)
            ->border(1, $t->border);
        if ($this->title !== '') {
            $n->label(Localized::string($this->title, $env));
        }
        $row = $env->along(Node::ROW)->with(['buttonStyle' => \ButtonStyle::borderless]);
        $first = true;
        foreach ($this->content as $item) {
            if ($item === null) {
                continue;
            }
            if (!$first) {
                $c->attach(new Node(Node::BOX, 0, 0, 0, 1, 16, 0, null, $t->border));
            }
            View::renderAll($c, $row, is_array($item) ? $item : [$item]);
            $first = false;
        }
        $c->end();
        return $n;
    }
}
