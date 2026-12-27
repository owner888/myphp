<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\UI\{Context, Node};

/**
 * TabView, as SwiftUI's: its Tabs, the one whose value $selection is
 * shown, chosen in a tab bar across the bottom on a phone and a tablet, as
 * tabs across the top on a Mac (automatic). With
 * tabViewStyle(.sidebarAdaptable), one view for every screen, as SwiftUI's
 * on iOS 18 and macOS 15: the tab bar across the bottom on a phone, tabs
 * across the top on a tablet held upright, and on a tablet on its side and
 * on the desktop a NavigationSplitView of the tabs — the sidebar of their
 * titles, icons and badges, which its button hides, beside the chosen
 * one's views, their navigationTitle and toolbar in the window's title bar.
 * Each tab keeps its NavigationStack's history as another shows.
 */
final class TabView extends View
{
    /** @var list<Tab> */
    private array $tabs = [];
    /** The tabs in the groups they were given in, a group with a title (TabSection) or without: [title, list of indices into $tabs]. @var list<array{0: string, 1: list<int>}> */
    private array $groups = [];
    private mixed $selection;
    private \TabViewStyle $style = \TabViewStyle::automatic;

    /** How the tabs show: automatic, across the top on a desktop; sidebarAdaptable, a sidebar there, as SwiftUI's. */
    public function tabViewStyle(\TabViewStyle $style): static
    {
        $this->style = $style;
        return $this;
    }

    private \TabBarMinimizeBehavior $minimize = \TabBarMinimizeBehavior::automatic;

    /** Whether a phone's tab bar shrinks to the chosen tab as the page scrolls down (onScrollDown) or up, as iOS 26's; a tap on it, or the page back at its top, brings it back. */
    public function tabBarMinimizeBehavior(\TabBarMinimizeBehavior $behavior): static
    {
        $this->minimize = $behavior;
        return $this;
    }

    private ?\Closure $accessory = null;

    /**
     * An accessory view for the tabs: floating centered just above a phone's tab bar (as iOS 26's
     * tabViewBottomAccessory and Telegram's update capsule), or pinned at the bottom of the sidebar on the desktop
     * (as Arc's update pill): TabView(…)(…)->bottomAccessory(fn() => UpdateCapsule(…)).
     */
    public function bottomAccessory(?\Closure $content): static
    {
        $this->accessory = $content;
        return $this;
    }

    public function __construct(mixed &$selection)
    {
        $this->selection = &$selection;
    }

    public function __invoke(Tab|TabSection ...$items): static
    {
        $this->tabs = [];
        $this->groups = [];
        foreach ($items as $item) {
            if ($item instanceof TabSection) {
                $at = count($this->tabs);
                array_push($this->tabs, ...$item->tabs);
                if ($item->tabs !== []) {
                    $this->groups[] = [$item->title, range($at, count($this->tabs) - 1)];
                }
            } else {
                $this->tabs[] = $item;
                $last = count($this->groups) - 1;
                if ($last >= 0 && $this->groups[$last][0] === '') {
                    $this->groups[$last][1][] = count($this->tabs) - 1;
                } else {
                    $this->groups[] = ['', [count($this->tabs) - 1]];
                }
            }
        }
        return $this;
    }

    protected function build(Context $c, Env $env): ?Node
    {
        $paged =
            $this->style === \TabViewStyle::page
            || $this->style === \TabViewStyle::pageAlways
            || $this->style === \TabViewStyle::pageNever;
        $touch = $c->runtime?->touch ?? false;
        if (
            $this->accessory === null
            || $paged
            || $touch && $c->tabsPlacement() === \MyPHP\UI\Context::TABS_BOTTOM
            || $this->style === \TabViewStyle::sidebarAdaptable && !$touch
        ) {
            return $this->buildTabs($c, $env); // a phone's bar or the desktop's sidebar carries it itself
        }
        // no bar across the bottom (tablet top/split, or desktop top tabs): the accessory floats over the page's bottom
        $wrap = $c->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))->fill();
        $inner = $this->buildTabs($c, $env);
        $v = ($this->accessory)();
        if ($v instanceof View) {
            $row = $c
                ->open(new Node(Node::CONTAINER, Node::ROW))
                ->absolute()
                ->bottom(16.0 + $c->safeArea[2])
                ->start(0)
                ->end(0)
                ->justify($touch ? Node::CENTER : Node::START)
                ->alignItems(Node::CENTER);
            if (!$touch) {
                $row->padding(0, 16);
            }
            $row->floats = true;
            View::renderAll($c, $env->along(Node::ROW), [$v]);
            $c->end();
            if ($row->kids === []) {
                $row->gone = true;
            }
        }
        $c->end();
        return $inner === null ? null : $wrap;
    }

    private function barItems(Env $env): array
    {
        return array_map(static fn(Tab $t) => [
            $t->icon($t->imageSize),
            Localized::string($t->title, $env),
            $t->role === \TabRole::prominent,
            $t->action,
            $t->role === \TabRole::prominentInline,
            $t->imageSize,
            $t->showsBackground,
            $t->lift,
        ], $this->tabs);
    }

    private function buildTabs(Context $c, Env $env): ?Node
    {
        $index = array_find_key($this->tabs, fn(Tab $t) => $t->action === null && $t->value === $this->selection)
            ?? array_find_key($this->tabs, static fn(Tab $t) => $t->action === null);
        if ($index === null && $this->tabs !== []) {
            throw new \LogicException('TabView needs a selectable tab');
        }
        $index ??= 0;
        if (
            $this->style === \TabViewStyle::page
            || $this->style === \TabViewStyle::pageAlways
            || $this->style === \TabViewStyle::pageNever
        ) {
            if (array_any($this->tabs, static fn(Tab $t) => $t->action !== null)) {
                throw new \LogicException('A paged TabView has no bar for TabAction');
            }
            return $this->paged($c, $env, $index);
        }
        $prevTheme = $c->theme;
        if ($env->tint !== null) {
            $tinted = clone $prevTheme;
            $tinted->accent = $env->tint->rgb($env);
            [$tinted->accentHover, $tinted->accentPressed] = $tinted->shades($tinted->accent); // its shades with it: the theme's are its own accent's
            $c->theme = $tinted;
            $env = $env->with(['theme' => $tinted]);
        }
        try {
            if ($this->style === \TabViewStyle::automatic && !($c->runtime?->touch ?? false)) {
                return $this->desktop($c, $env, $index);
            }
            $touch = $c->runtime?->touch ?? false;
            $placement = $c->tabsPlacement();
            if ($this->style === \TabViewStyle::sidebarAdaptable && $placement !== \MyPHP\UI\Context::TABS_BOTTOM) {
                $host = $c
                    ->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))
                    ->alignSelf(Node::STRETCH)
                    ->alignItems(Node::STRETCH);
                $kept = $c->runtime?->local($host->id, static fn() => new class {
                    public ?\NavigationSplitViewVisibility $sidebar = null;
                }, null, 'sidebar');
                $wantSidebar =
                    !$touch
                    || (
                        $kept?->sidebar !== null
                            ? $kept->sidebar !== \NavigationSplitViewVisibility::detailOnly
                            : $placement === \MyPHP\UI\Context::TABS_SIDEBAR
                    );
                if ($wantSidebar) {
                    $this->split($c, $env->along(Node::COLUMN), $kept);
                    $c->end();
                    View::takeRoom($host, $env->axis, View::FLEX_X | View::FLEX_Y);
                    return $host;
                }
                $onShowSidebar = $kept !== null
                    ? static function () use ($kept, $c): void {
                        $kept->sidebar = \NavigationSplitViewVisibility::all;
                        $c->runtime?->changed();
                    }
                    : null;
                $items = $this->barItems($env);
                $backdrop = new Backdrop();
                $chosenAtStart = $this->selection;
                $minimize = match ($this->minimize) {
                    \TabBarMinimizeBehavior::onScrollDown => 1,
                    \TabBarMinimizeBehavior::onScrollUp => -1,
                    default => 0,
                };
                $n = $c->tabView(
                    $items,
                    $index,
                    function (int $i) use ($c, $env, $backdrop): void {
                        if ($i < 0) {
                            $this->moreList($c, $env, $backdrop);
                            return;
                        }
                        $c->key('tab' . $i);
                        $c->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))->alignSelf(Node::STRETCH);
                        View::renderAll(
                            $c,
                            $env->along(Node::COLUMN)->with(['backdrop' => $backdrop]),
                            [self::stacked($this->tabs[$i]->content)],
                        );
                        $c->end();
                    },
                    $minimize,
                    $backdrop,
                    $this->accessory === null
                        ? null
                        : function () use ($c, $env): void {
                            $v = ($this->accessory)();
                            if ($v instanceof View) {
                                View::renderAll($c, $env->along(Node::ROW), [$v]);
                            }
                        },
                    \MyPHP\UI\Context::TABS_TOP,
                    $onShowSidebar,
                    $env->androidBarGlass,
                );
                if ($backdrop->color !== null) {
                    $n->background($backdrop->color);
                }
                if ($this->selection === $chosenAtStart) {
                    $this->selection = $this->tabs[$index]->value ?? $this->selection;
                }
                $c->end();
                View::takeRoom($host, $env->axis, View::FLEX_X | View::FLEX_Y);
                return $host;
            }
            $items = $this->barItems($env);
            $backdrop = new Backdrop();
            $chosenAtStart = $this->selection;
            $minimize = match ($this->minimize) {
                \TabBarMinimizeBehavior::onScrollDown => 1,
                \TabBarMinimizeBehavior::onScrollUp => -1,
                default => 0,
            };
            $n = $c->tabView(
                $items,
                $index,
                function (int $i) use ($c, $env, $backdrop): void {
                    if ($i < 0) {
                        $this->moreList($c, $env, $backdrop);
                        return;
                    } // a phone's "More": the tabs its bar has no room for
                    $c->key('tab' . $i); // each tab its own nodes, which keep their state (a stack's history) by it
                    $c->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))->alignSelf(Node::STRETCH);
                    View::renderAll(
                        $c,
                        $env->along(Node::COLUMN)->with(['backdrop' => $backdrop]),
                        [self::stacked($this->tabs[$i]->content)],
                    );
                    $c->end();
                },
                $minimize,
                $backdrop,
                $this->accessory === null
                    ? null
                    : function () use ($c, $env): void {
                        $v = ($this->accessory)();
                        if ($v instanceof View) {
                            View::renderAll($c, $env->along(Node::ROW), [$v]);
                        }
                    },
                androidBarGlass: $env->androidBarGlass,
            );
            if ($backdrop->color !== null) {
                $n->background($backdrop->color);
            } // the floating tab bar over the page's color, as iOS's
            // What the page chose while it was built (a button that says: go to that tab) stays: only a selection nobody moved takes the tab shown
            if ($this->selection === $chosenAtStart) {
                $this->selection = $this->tabs[$index]->value ?? $this->selection;
            }
            return $n;
        } finally {
            $c->theme = $prevTheme;
        }
    }

    /**
     * A tab's views as a page of a phone's or a tablet's tabs: in a NavigationStack, unless they are one, as a
     * SwiftUI app puts each tab's — its bar out of the status bar's way, its navigationTitle in it — so that a tab
     * written once for every screen (its title in the window's title bar on the desktop) has its bar there too.
     * @param list<mixed> $content
     */
    private static function stacked(array $content): View
    {
        $views = array_values(array_filter($content, fn($v) => $v !== null));
        if (count($views) === 1 && $views[0] instanceof NavigationStack) {
            return $views[0];
        }
        return new NavigationStack()(...$views);
    }

    /** The list of the tabs from $backdrop->moreFrom on, as iOS's "More" tab shows them: a row each, grouped as the TabSections were; a tap names the tab in $backdrop->morePick. */
    private function moreList(Context $c, Env $env, Backdrop $backdrop): void
    {
        $from = $backdrop->moreFrom ?? count($this->tabs);
        $rows = function (array $indices) use ($backdrop): array {
            return array_map(function (int $i) use ($backdrop): View {
                $t = $this->tabs[$i];
                $icon = $t->image !== null
                    ? new ImageView($t->image)
                    : ($t->systemImage !== null ? new ImageView(null, $t->systemImage) : null);
                return \Button(action: $t->action ?? function () use ($backdrop, $i): void {
                    $backdrop->morePick = $i;
                }, label: \HStack(\VerticalAlignment::center, 12)(
                    $icon,
                    \Text(verbatim: $t->title),
                    \Spacer(),
                    \Image(systemName: 'chevron.right'),
                ))->buttonStyle(\ButtonStyle::plain);
            }, $indices);
        };
        $sections = [];
        foreach ($this->groups as [$title, $indices]) {
            $overflow = array_values(array_filter($indices, fn(int $i) => $i >= $from));
            if ($overflow !== []) {
                $sections[] = \Section($title)(...$rows($overflow));
            }
        }
        $c->key('tabmore');
        $c->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))->alignSelf(Node::STRETCH);
        View::renderAll($c, $env->along(Node::COLUMN)->with(['backdrop' => $backdrop]), [\NavigationStack()(
            \ListView()(...$sections)
                ->navigationTitle($c->texts()->get('more'))
                ->navigationBarTitleDisplayMode(\TitleDisplayMode::large),
        )]);
        $c->end();
    }

    /** The tabs as a NavigationSplitView, as sidebarAdaptable's where there is room: a Label of each in the sidebar, choosing it, beside its views. */
    private function split(Context $c, Env $env, ?object $kept = null): ?Node
    {
        $chosen = new Binding(get: fn() => $this->selection, set: function ($v) {
            $this->selection = $v;
        });
        $sidebar = new ListView(null, null, $chosen, true);
        $label = static function (Tab $t): View {
            $label = new Label($t->title, $t->systemImage, $t->image)->badge($t->badgeValue);
            return $t->action === null ? $label->tag($t->value) : \Button(action: $t->action, label: $label);
        };
        $sidebar(...array_map(
            fn(array $g) => $g[0] === ''
                ? array_map(fn(int $i) => $label($this->tabs[$i]), $g[1])
                : new Section($g[0])(...array_map(fn(int $i) => $label($this->tabs[$i]), $g[1])),
            $this->groups,
        ));
        $shown = array_find($this->tabs, fn(Tab $t) => $t->action === null && $t->value === $this->selection)
            ?? array_find($this->tabs, static fn(Tab $t) => $t->action === null);
        $kept ??= $c->runtime?->local($c->upcomingId(), static fn() => new class {
            public ?\NavigationSplitViewVisibility $sidebar = null;
        }, null, 'sidebar');
        $visibility = $kept?->sidebar ?? \NavigationSplitViewVisibility::all;
        $split = new NavigationSplitView(
            $sidebar,
            $shown === null
                ? []
                : (
                    count($shown->content) === 1 && $shown->content[0] instanceof View
                        ? $shown->content[0]
                        : $shown->content
                ),
            $visibility,
            true,
        )
            ->bottomAccessory(!($c->runtime?->touch ?? false) ? $this->accessory : null);
        $n = $split->render($c, $env);
        if ($kept !== null) {
            $kept->sidebar = $visibility;
        }
        return $n;
    }

    /** A paged carousel of the tabs (TabViewStyle::page), with swipe left/right and page indicator dots at the bottom. */
    private function paged(Context $c, Env $env, int $index): Node
    {
        $count = count($this->tabs);
        $showDots = $this->style !== \TabViewStyle::pageNever && $count > 1;
        $accent = $env->tint?->rgb($env) ?? $env->theme->accent;
        $muted = $env->theme->border;

        $n = $c
            ->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))
            ->alignSelf(Node::STRETCH)
            ->alignItems(Node::STRETCH);
        $viewport = $c->column(grow: 1)->alignSelf(Node::STRETCH)->clip();
        $width = $c->layoutBounds($viewport)[2];
        $position = (float) $index;
        if (($rt = $c->runtime) !== null && $count > 1 && !$env->disabled) {
            $viewport->draggable = true;
            $viewport->dragAxes = Node::HORIZONTAL;
            $turn = $rt->local($viewport->id, static fn() => new PageTurn(), PageTurn::class);
            $position = $turn->update($rt, $viewport, $width, $index, $count - 1);
        }
        $this->selection = $this->tabs[$index]->value ?? $index;
        $column = $env->along(Node::COLUMN);
        // Keep the selected page in flow; the exposed neighbor neither
        // resizes the viewport nor changes identity when it becomes selected.
        $span = $viewport->rtl ? -$width : $width;
        $this->pageContent($c, $column, $index, ($index - $position) * $span);
        $step = $position <=> $index;
        if ($step !== 0 && isset($this->tabs[$index + $step])) {
            $this->pageContent($c, $column, $index + $step, ($index + $step - $position) * $span, true);
        }
        $c->end();
        if ($showDots) {
            $c->key('page-dots')
                ->open(new Node(Node::CONTAINER, Node::ROW, 8, 8))
                ->alignSelf(Node::CENTER)
                ->alignItems(Node::CENTER)
                ->justify(Node::CENTER);
            for ($i = 0; $i < $count; $i++) {
                $active = $i === $index;
                $dot = $c
                    ->attach(
                        new Node(
                            Node::BOX,
                            0,
                            0,
                            0,
                            $active ? 8 : 7,
                            $active ? 8 : 7,
                            0,
                            null,
                            $active ? $accent : $muted,
                        ),
                    )
                    ->radius(4)
                    ->cursor(\MyPHP\UI\Cursor::Pointer);
                if (!$env->disabled && $c->clicked($dot)) {
                    $this->selection = $this->tabs[$i]->value ?? $i;
                }
            }
            $c->end();
        }
        $c->end();
        View::takeRoom($n, $env->axis, View::FLEX_X | View::FLEX_Y);
        return $n;
    }

    private function pageContent(Context $c, Env $env, int $index, float $x, bool $neighbor = false): void
    {
        $page = $c->key('page' . $index)->column(grow: 1)->alignSelf(Node::STRETCH)->clip();
        if ($neighbor) {
            $page->absolute()->left(0)->right(0)->top(0)->bottom(0)->ignoreInput();
        }
        if ($x != 0) {
            $page->translate($x, 0);
        }
        View::renderAll($c, $env, $this->tabs[$index]->content ?? []);
        $c->end();
    }

    /** The tabs across the top, as a Mac's TabView: the chosen one's content under them. */
    private function desktop(Context $c, Env $env, int $index): Node
    {
        $n = $c->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 8))->alignItems(Node::STRETCH);
        $previous = $index;
        $c->tabs(array_map(fn(Tab $t) => Localized::string($t->title, $env), $this->tabs), $index);
        if (($action = $this->tabs[$index]->action ?? null) !== null) {
            $index = $previous;
            \MyPHP\App::go($action);
        }
        $c->key('tab' . $index); // each tab its own nodes, which keep their state by it
        $c->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))->alignSelf(Node::STRETCH);
        View::renderAll($c, $env->along(Node::COLUMN), $this->tabs[$index]->content ?? []);
        $c->end();
        $c->end();
        $this->selection = $this->tabs[$index]->value ?? $this->selection;
        View::takeRoom($n, $env->axis, View::FLEX_X | View::FLEX_Y);
        return $n;
    }
}
