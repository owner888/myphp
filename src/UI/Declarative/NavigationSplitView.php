<?php

declare(strict_types=1);

namespace MyPHP\UI\Declarative;

use MyPHP\UI\{Context, Font, Image, Node, Role, Router};

/**
 * NavigationSplitView, as SwiftUI's: a sidebar beside the detail. The
 * sidebar is a ListView(selection:) of Labels and Texts tagged with what
 * they choose, in Sections that fold, or any list, of the app's data
 * (ListView($items, id:, selection:)), with a search field over it; the
 * detail the view of the choice,
 * taking the rest of the room. Up, Down and typing choose in the sidebar
 * while it has the focus. On a phone, or any screen too narrow for two
 * columns, it collapses as SwiftUI's does on an iPhone: the sidebar is a
 * NavigationStack's root, choosing pushes the detail, and going back
 * chooses nothing.
 */
final class NavigationSplitView extends View
{
    /** What a binding of NavigationSplitView() not given holds. @internal */
    public const UNBOUND = "\0unbound";

    private mixed $visibility = null;
    private bool $hasVisibility = false;
    private ?\Closure $accessory = null;

    /**
     * A view pinned at the bottom of the sidebar on the desktop (Arc's update pill), or floating centered over the
     * detail's bottom on a regular touch screen. A compact stack pins it below the sidebar list.
     */
    public function bottomAccessory(?\Closure $content): static
    {
        $this->accessory = $content;
        return $this;
    }

    /** $columnVisibility, bound: whether the sidebar shows (NavigationSplitViewVisibility), which a button by the window controls toggles, as SwiftUI's sidebar toggle. */
    public function __construct(
        public readonly ListView $sidebar,
        public readonly View|array $detail,
        mixed &$columnVisibility = null,
        bool $hasVisibility = false,
    ) {
        if ($hasVisibility) {
            $this->visibility = &$columnVisibility;
            $this->hasVisibility = true;
        }
    }

    protected function build(Context $c, Env $env): ?Node
    {
        if ($env->navigationSplitViewCollapsed()) {
            return $this->collapsed($c, $env);
        }
        $t = $env->theme;
        $asList = $this->asList($sidebarContent); // a list keeps its own selection, if it has one: a list of a search finding nothing has none
        if (!$asList) {
            $selection = &$this->sidebar->selection();
        }
        $chosen = $asList ? '' : (string) ($selection ?? ''); // the sidebar's items are keyed by their tags as strings
        $chosenBefore = $chosen; // what the sidebar's items choose changes it; a view of the sidebar choosing in its own action changes the selection itself
        $touch = $c->runtime?->touch ?? false;
        if (!$touch) {
            $c->runtime?->askWindow('splitChrome', true);
        }
        [$safeTop, $safeRight, $safeBottom, $safeLeft] = $c->safeArea;
        $vibrant = $c->vibrancy(); // the window's material shows through the sidebar, as a Mac's
        // An explicit app-owned background on the split spans both columns.
        // The system's usual chrome is unchanged when none was requested.
        $customBackground = array_any($this->mods, static fn(array $m) => in_array(
            $m[0],
            ['background', 'gradient'],
            true,
        ));
        $bar = $c->titleBar(); // a hidden title bar: the content goes under it, the window controls over the sidebar
        $inset = $bar['height'] > 0;
        $showToggle = $this->hasVisibility;
        $barH = $inset
            ? (($bar['controls'] ?? 0) > 0 ? 2 * $bar['controls'] : $bar['height'])
            : ($touch || $showToggle ? 44.0 : 0.0); // 44pt unified toolbar row on Windows, Linux, iPadOS & Android Pad
        $topOffset = $inset ? 0.0 : $safeTop;
        $width = $this->sidebar->columnWidth ?? ($touch ? 260.0 : 220.0); // iPadOS primary column width (260pt at 17pt UIKit text) vs macOS 220pt
        $button = $touch ? 36.0 : 28.0;
        $iconSz = $touch ? 18 : 16;
        // The compact stack above owns its own navigation bar. In a regular
        // split, explicit sidebar actions belong in the column on touch too.
        $sidebarToolbar = $this->sidebar->sets['toolbar'] ?? null;
        // A sidebar-owned toolbar needs the full remaining title-band width.
        // Place its native 28pt toggle immediately after the traffic lights,
        // rather than reserving the separate detail-toolbar gap twice.
        $closed = ($inset ? $bar['left'] : $safeLeft) + ($sidebarToolbar !== null ? 6 : 12);
        $open = $sidebarToolbar !== null ? $closed : $width - 12 - $button;
        $n = $c->open(new Node(Node::CONTAINER, Node::ROW))->alignItems(Node::STRETCH);
        $visible = !$this->hasVisibility || $this->visibility !== \NavigationSplitViewVisibility::detailOnly;
        $shown = $c->animate($n, 'sidebar', $visible ? 1 : 0, 0.25);
        $w = $width * $shown; // it slides out to the left as it hides
        $c->open(new Node(Node::CONTAINER, Node::ROW))->size($w, 0)->shrink(0)->alignItems(Node::STRETCH)->clip();
        $side = $c
            ->open(new Node(Node::CONTAINER, Node::COLUMN))
            ->size($width, 0)
            ->shrink(0)
            ->margin(0, 0, 0, $w - $width);
        $fade = null;
        $quiet = false;
        $unread = false; // a source list's opacity(), allowsHitTesting(false) and accessibilityHidden()
        if (!$vibrant && !$customBackground) {
            $side->background($t->dark ? \MyPHP\UI\Theme::mix($t->background, $t->surface, 0.55) : $t->surface);
        }
        $sideTop = $inset ? $barH : ($showToggle ? $topOffset + $barH : $topOffset);
        if ($sidebarToolbar !== null && !$inset && !$showToggle) {
            $sideTop = $topOffset + 44;
        }
        if ($sideTop > 0) {
            if ($sidebarToolbar !== null) {
                // A sidebar's own toolbar lives beside the window controls;
                // reserve the toggle's space just after the traffic lights.
                $lead = $closed + ($showToggle ? $button + 4 : 4);
                $hdr = $c
                    ->open(new Node(Node::CONTAINER, Node::ROW))
                    ->size(0, $sideTop)
                    ->fillWidth()
                    ->shrink(0)
                    ->alignItems(Node::CENTER)
                    ->padding($inset ? 0 : $topOffset, 4, 0, $lead);
                if ($inset) {
                    $hdr->dragWindow();
                }
                $c
                    ->toolbar(
                        function () use ($c, $env, $sidebarToolbar, $touch): void {
                            // Sidebar controls share a narrow band with the toggle.
                            $base = $touch
                                ? Font::preferred(Font::FOOTNOTE, true, $env->theme->textScale())[0]
                                : $env->symbolBase;
                            View::renderAll(
                                $c,
                                $env->along(Node::ROW)->with([
                                    'buttonStyle' => \ButtonStyle::borderless,
                                    'labelStyle' => Label::inToolbar($env),
                                    'symbolBase' => $base,
                                ]),
                                $sidebarToolbar,
                            );
                        },
                        padding: 0,
                        gap: 2,
                    )
                    ->grow(1)
                    ->minWidth(0)
                    ->justify(Node::END);
                $c->end();
            } else {
                $hdr = $c
                    ->attach(new Node(Node::BOX, 0, 0, 0, 0, $sideTop))
                    ->fillWidth()
                    ->shrink(0);
                if ($inset) {
                    $hdr->dragWindow();
                } // under the window controls: the window moves by it
            }
        }
        if ($asList) { // a list of the app's data, or one with modifiers (searchable, contextMenu): the ListView itself in the sidebar, as SwiftUI's
            // On a Mac its rows are the source list's (SwiftUI's sidebar list style): rounded, inset from the column's
            // edges, no separators, the choice filled with the accent; a phone's are cells.
            $pad = $touch ? 0.0 : $t->space(2.5);
            $c
                ->open(new Node(Node::CONTAINER, Node::COLUMN, 0, $touch ? 0 : $t->space(2.5), 0, 0, 1))
                ->alignSelf(Node::STRETCH)
                ->minHeight(0)
                ->padding(0, $pad, $safeBottom + $pad, $safeLeft + $pad);
            $list = $this->sidebar->render($c, $env->along(Node::COLUMN)->with([
                'toolbarTaken' => $sidebarToolbar !== null,
            ] + ($touch ? [] : ['inSidebar' => true, 'listStyle' => \ListStyle::plain])));
            $c->end();
            if ($list !== null) {
                $list->color = null;
            }
        } else {
            // Preserve native tagged-row choice with SwiftUI's safeAreaInset
            // headers/footers; the pinned content is not part of the list.
            $insets = array_column(
                array_filter($this->sidebar->wraps, static fn(array $w): bool => $w[0] === 'safeAreaInset'),
                1,
            );
            self::sidebarInsets($c, $env, $insets, 0);
            $list = $c->sidebar(
                $chosen,
                function () use ($c, $env, $sidebarContent): void {
                    self::items($c, $env, $sidebarContent);
                },
                $width,
            )->grow(1);
            $list->color = null;
            // The source list's modifiers: offset() slides its rows; opacity() and allowsHitTesting() are the column's
            // (below), which is what shows of the sidebar here.
            $slideX = 0.0;
            foreach ($this->sidebar->mods as [$mName, $mArgs]) {
                if ($mName === 'offset') {
                    $slideX += (float) ($mArgs[0] ?? 0.0);
                }
                if ($mName === 'opacity') {
                    $fade = ($fade ?? 1.0) * max(0.0, min(1.0, (float) ($mArgs[0] ?? 1.0)));
                }
            }
            if (abs($slideX) > 0.05) {
                $list->left($slideX);
            }
            foreach ($this->sidebar->events as $ev) {
                if ($ev[0] === 'hit') {
                    $quiet = !$ev[1];
                }
                if ($ev[0] === 'accessHidden') {
                    $unread = $ev[1];
                }
            }
            if ($safeBottom > 0 || $safeLeft > 0) {
                $list->padding(
                    $t->space(2.5),
                    $t->space(2.5),
                    $t->space(2.5) + $safeBottom,
                    $t->space(2.5) + $safeLeft,
                );
            }
            self::sidebarInsets($c, $env, $insets, 2);
        }
        // On touch, gestures over pinned content belong to that content.
        // A full ListView already installs its handler when rendered; the
        // tagged source list needs it on the rows, not the whole column.
        if ($this->sidebar->scrollWheelAction !== null && (!$touch || !$asList)) {
            $wheel = $this->sidebar->scrollWheelAction;
            ($touch ? $list : $side)->handleInput(
                static fn(\MyPHP\UI\InputEvent $e): bool => (
                    $e->kind === \MyPHP\UI\InputEvent::SCROLL
                    && (bool) $wheel($e->dx, $e->dy, $e->precise, $e->momentum, $e->phase)
                ),
            );
        }
        if ($this->accessory !== null && !$touch) { // desktop: pinned at the bottom of the sidebar, as Arc's update pill
            $acc = ($this->accessory)();
            if ($acc instanceof View) {
                $c->key('sidebar accessory');
                $foot = $c
                    ->open(new Node(Node::CONTAINER, Node::COLUMN))
                    ->alignSelf(Node::STRETCH)
                    ->shrink(0)
                    ->padding(4, 8, 8 + $safeBottom, 8 + $safeLeft);
                View::renderAll($c, $env->along(Node::COLUMN), [$acc]);
                $c->end();
                if ($foot->kids === []) {
                    $foot->padding(0)->gone = true;
                }
            }
        }
        $c->end();
        // A source list faded or made to take no pointer is so as a column: its toolbar, the views pinned over and
        // under its rows, the rows, the accessory and, below, its toggle, together. The fade is a pose, as any
        // view's opacity(): withAnimation and animation(_:value:) take it there.
        $pose = $fade === null ? null : new \MyPHP\UI\Pose(fade: 1.0 - $fade);
        $poseWith = $env->animation ?? Transaction::current($c) ?? self::instant();
        if ($pose !== null) {
            $side->animatePose($pose, $poseWith);
        }
        if ($quiet) {
            $side->ignoreInput();
        }
        if ($unread) {
            $side->accessHidden = true;
        }
        $c->end();
        // Chosen by the sidebar's items, the tag itself (an int id stays an int, as SwiftUI's Hashable): before the detail, whose
        // actions may choose too. Only when they chose: a view of the sidebar (a row of the app's, its onTapGesture) choosing in
        // its action, while the sidebar was built, keeps its choice, which the items show from the next frame.
        if (!$asList && $chosen !== $chosenBefore && $chosen !== (string) ($selection ?? '')) {
            $selection = self::tagOf($sidebarContent, $chosen) ?? $chosen;
            $this->sidebar->commitBinding();
        }
        if ($w > 0 && !$customBackground) {
            $c->attach(new Node(Node::BOX, 0, 0, 0, 1, 0, 0, null, $t->dark ? 0x000000 : $t->border));
        }
        $detail = $c
            ->open(new Node(Node::CONTAINER, Node::COLUMN, 0, 0, 0, 0, 1))
            ->minWidth(0)
            ->minHeight(0)
            ->alignSelf(Node::STRETCH);
        $views = is_array($this->detail) ? $this->detail : [$this->detail];
        $title = count($views) === 1 && $views[0] instanceof View ? $views[0]->sets['title'] ?? null : null;
        $toolbar = count($views) === 1 && $views[0] instanceof View ? $views[0]->sets['toolbar'] ?? null : null; // the detail's toolbar, at the end of the window's toolbar, as SwiftUI's on a Mac / iPad
        // Items placed at the start (ToolbarItem('navigation'), 'leading') go before the title, as SwiftUI's .navigation
        // on a Mac: System Settings' Back and Forward; the others at the end.
        $leading = $toolbar === null
            ? []
            : array_values(array_filter($toolbar, static fn($i) => $i instanceof Group && $i->isLeading()));
        $trailing = $toolbar === null
            ? []
            : array_values(array_filter($toolbar, static fn($i) => !($i instanceof Group && $i->isLeading())));
        $render = static fn(array $list): \Closure => static function () use ($c, $env, $list): void {
            View::renderAll(
                $c,
                $env->along(Node::ROW)->with([
                    'buttonStyle' => \ButtonStyle::borderless,
                    'labelStyle' => Label::inToolbar($env),
                ]),
                $list,
            );
        };
        $items = $trailing === [] ? null : $render($trailing);
        $leadItems = $leading === [] ? null : $render($leading);
        // A background of the detail reaches under the title bar too, as SwiftUI's backgrounds go into the safe area.
        $bg = null;
        if (count($views) === 1 && $views[0] instanceof View) {
            foreach ($views[0]->mods as [$name, $m]) {
                if ($name === 'background') {
                    $bg = $m[0];
                }
            }
        }
        if ($bg !== null) {
            if ($bg->alphaIn($env) > 0) {
                $detail->background($bg->rgb($env), $bg->alphaIn($env));
            }
        } elseif ($vibrant && !$customBackground) {
            $detail->background($t->background);
        }
        $hideDetailBar = false;
        if (count($views) === 1 && $views[0] instanceof View) {
            foreach ($views[0]->wraps as [$kind, $args]) {
                if ($kind === 'toolbarVisibility' && $args[1] === \ToolbarPlacement::navigationBar) {
                    $hideDetailBar = $args[0] === \Visibility::hidden;
                }
            }
        }
        $hasDetailBar = !$hideDetailBar && ($inset || $showToggle || $touch && ($title !== null || $items !== null));
        if ($hasDetailBar) { // macOS hiddenInset unified toolbar or iPadOS UISplitViewController detail navigation bar
            $leadBase = $inset ? $bar['left'] : $safeLeft;
            $leadPad = 20 + ((1 - $shown) * ($showToggle ? $closed + $button + 12 - 20 : $leadBase));
            $trailPad = ($inset ? $bar['right'] : $safeRight) + 20;
            $hdrRow = $c
                ->open(new Node(Node::CONTAINER, Node::ROW))
                ->size(0, $topOffset + $barH)
                ->fillWidth()
                ->shrink(0)
                ->alignItems(Node::CENTER)
                ->padding($topOffset, $trailPad, 0, $leadPad);
            if ($inset) {
                $hdrRow->dragWindow();
            }
            if ($leadItems !== null) {
                $c->toolbar($leadItems, padding: 0)->shrink(0)->margin(0, 12, 0, 0);
            }
            if ($title !== null) {
                ($title instanceof Text ? $title : new Text($title))
                    ->font($touch ? \Font::headline : \Font::title3)
                    ->bold()
                    ->lineLimit(1)
                    ->render($c, $env->along(Node::ROW));
            }
            if ($items !== null) {
                $c->toolbar($items)->grow(1)->minWidth(0)->justify(Node::END);
            }
            $c->end();
        } elseif (!$hideDetailBar && ($title !== null || $items !== null || $leadItems !== null)) { // a title bar of the system's: the detail's title and toolbar a row under it
            $c
                ->open(new Node(Node::CONTAINER, Node::ROW))
                ->size(0, 44)
                ->fillWidth()
                ->shrink(0)
                ->alignItems(Node::CENTER)
                ->padding(0, 20, 0, 20);
            if ($leadItems !== null) {
                $c->toolbar($leadItems, padding: 0)->shrink(0)->margin(0, 12, 0, 0);
            }
            if ($title !== null) {
                ($title instanceof Text ? $title : new Text($title))
                    ->font(\Font::title3)
                    ->bold()
                    ->lineLimit(1)
                    ->render($c, $env->along(Node::ROW));
            }
            if ($items !== null) {
                $c->toolbar($items)->grow(1)->minWidth(0)->justify(Node::END);
            }
            $c->end();
        }
        $savedSafe = $c->safeArea;
        if ($hasDetailBar || $hideDetailBar && $inset && $w > 0) {
            $c->safeArea[0] = 0.0;
        }
        if ($w > 0) {
            $c->safeArea[3] = 0.0;
        }
        View::renderAll(
            $c,
            $env->along(Node::COLUMN)->with(['toolbarTaken' => $toolbar !== null || $hideDetailBar]),
            $views,
        );
        $c->safeArea = $savedSafe;
        if ($this->accessory !== null && $touch) { // tablet: floating centered over the detail's bottom
            $acc = ($this->accessory)();
            if ($acc instanceof View) {
                $c->key('detail accessory');
                $row = $c
                    ->open(new Node(Node::CONTAINER, Node::ROW))
                    ->absolute()
                    ->bottom(16.0 + $safeBottom)
                    ->start(0)
                    ->end(0)
                    ->justify(Node::CENTER)
                    ->alignItems(Node::CENTER);
                $row->floats = true;
                View::renderAll($c, $env->along(Node::ROW), [$acc]);
                $c->end();
                if ($row->kids === []) {
                    $row->gone = true;
                }
            }
        }
        $c->end();
        if ($showToggle) { // position the toggle in the split, not its parent's padding box
            $label = Localized::string($visible ? 'Hide Sidebar' : 'Show Sidebar', $env);
            $c->key('sidebar toggle');
            $toggle = $c
                ->open(new Node(Node::CONTAINER, Node::ROW))
                ->center()
                ->focusable()
                ->shrink(0)
                ->role(Role::BUTTON)
                ->absolute()
                ->left($closed + (($open - $closed) * $shown))
                ->top($topOffset + (($barH - $button) / 2))
                ->size($button, $button)
                ->radius($touch ? $button / 2 : 6)
                ->label($label)
                ->tooltip($label)
                ->center();
            $toggle->floats = true;
            if ($pose !== null) {
                $toggle->animatePose($pose, $poseWith);
            }
            if ($quiet) {
                $toggle->ignoreInput();
            }
            if ($unread) {
                $toggle->accessHidden = true;
            }
            $hovered = $c->hovered($toggle);
            if ($hovered) {
                $pressed = $c->runtime?->input->mouseDown ?? false;
                $toggle->background(
                    $t->dark ? 0xffffff : 0x000000,
                    $pressed ? ($t->dark ? 0.13 : 0.10) : ($t->dark ? 0.08 : 0.05),
                );
            }
            $sym = Image::symbol(
                'sidebar.left',
                $touch ? $iconSz : 15,
                $touch ? $t->accent : ($hovered ? $t->text : $t->textMuted),
                \MyPHP\UI\Font::symbolWeight(500),
                $c->scale,
            );
            $c->image($sym, $sym->w / $c->scale, $sym->h / $c->scale);
            $c->end();
            if ($c->clicked($toggle)) {
                $this->visibility = $visible
                    ? \NavigationSplitViewVisibility::detailOnly
                    : \NavigationSplitViewVisibility::all;
                $c->runtime?->changed();
            }
        }
        $c->end();
        View::takeRoom($n, $env->axis, View::FLEX_X | View::FLEX_Y);
        return $n;
    }

    /** One column, as SwiftUI's on an iPhone: a NavigationStack of the sidebar, the detail pushed while something is chosen. */
    private function collapsed(Context $c, Env $env): ?Node
    {
        $make = static fn() => new class {
            public Router $path;
            public bool $pushed = false;

            public function __construct()
            {
                $this->path = new Router('/');
            }
        };
        $kept = $c->runtime?->local($c->upcomingId(), $make, null, 'pushed') ?? $make();
        if ($this->sidebar->selects()) {
            $selection = &$this->sidebar->selection();
            $chosen = $selection !== null && $selection !== [];
            if ($kept->pushed && $kept->path->isEmpty()) { // gone back: the detail went, and the choice with it
                $selection = is_array($selection) ? [] : null;
                $this->sidebar->commitBinding();
                $kept->pushed = false;
            } elseif ($chosen && !$kept->pushed) {
                $kept->path->append('/detail');
                $kept->pushed = true;
            } elseif (!$chosen && $kept->pushed) { // the app chose nothing (it deleted what was shown)
                $kept->path->removeLast();
                $kept->pushed = false;
            }
        }
        $detail = is_array($this->detail) ? new Group()(...array_values($this->detail)) : $this->detail;
        $root = $this->sidebar;
        if (!$kept->pushed && $root->items === null && $root->selects()) {
            // Grouped ListView rows have no data source to write selection for them.
            // Leave the original split intact for the next regular-width frame.
            $root = (clone $root)(...$this->compactRows($root->content()));
        }
        if (!$kept->pushed && $this->accessory !== null) {
            // Keep actions on the source screen only. Do not accumulate
            // insets on the caller's ListView across builds or resizes.
            $root = (clone $root)->safeAreaInset(\Edge::bottom, content: $this->accessory);
        }
        return new NavigationStack($kept->path)($root)
            ->navigationDestination(for: '/detail', destination: static fn() => $detail)
            ->render($c, $env);
    }

    /** Keep the sidebar's sections and actions; only tagged content chooses a detail.
     * @param array<mixed> $content @return list<View> */
    private function compactRows(array $content): array
    {
        $rows = [];
        foreach (ListView::flat($content) as $row) {
            if ($row instanceof Section) {
                $row = (clone $row)(...$this->compactRows($row->content()));
            } elseif ($row->hasTag && !$row instanceof Button && !$row instanceof NavigationLink) {
                $tag = $row->tagValue;
                $sidebar = $this->sidebar;
                $row = new Button(
                    '',
                    static function () use ($sidebar, $tag): void {
                        $selection = &$sidebar->selection();
                        $selection = is_array($selection) ? [$tag] : $tag;
                        $sidebar->commitBinding();
                    },
                    label: $row,
                )
                    ->id($row->identity ?? (string) $tag)
                    ->disabled($row->sets['disabled'] ?? false)
                    ->buttonStyle(\ButtonStyle::plain);
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** Render fixed safeAreaInset content outside the native sidebar rows. */
    private static function sidebarInsets(Context $c, Env $env, array $insets, int $edge): void
    {
        foreach ($insets as $i => [$side, $view]) {
            if ($side !== $edge) {
                continue;
            }
            $c->key('sidebar inset ' . $i);
            $c->open(new Node(Node::CONTAINER, Node::COLUMN))->alignSelf(Node::STRETCH)->shrink(0);
            View::renderAll($c, $env->along(Node::COLUMN)->with(['toolbarTaken' => true]), [$view]);
            $c->end();
        }
    }

    /** The sidebar's rows of $content: Sections fold, Labels and Texts are items choosing their tags. @param array<mixed> $content */
    /**
     * Whether the sidebar is drawn as its ListView rather than as AppKit's source list of tagged Labels and Texts: a list
     * of data (ListView($items, id:, selection:)(fn($item) => …), rows of any views), or one with modifiers of its own
     * (searchable, contextMenu…), as SwiftUI's sidebar takes any List.
     */
    private function asList(?array &$flat = null): bool
    {
        // offset, opacity, allowsHitTesting and accessibilityHidden move, fade, silence or hide the source list as they would SwiftUI's List: no reason to draw it as another list
        $nonWheelEvents = array_filter(
            $this->sidebar->events,
            static fn(array $e): bool => $e[0] !== 'scrollWheel' && $e[0] !== 'hit' && $e[0] !== 'accessHidden',
        );
        $nonOffsetMods = array_filter(
            $this->sidebar->mods,
            static fn(array $m): bool => $m[0] !== 'offset' && $m[0] !== 'opacity',
        );
        if ($this->sidebar->items !== null || $nonWheelEvents !== [] || $nonOffsetMods !== []) {
            $flat = [];
            return true;
        }
        $flat = ListView::flat($this->sidebar->content());
        $any = static fn(View $v): bool => (
            !$v instanceof Section
            && !$v instanceof Divider
            && !$v instanceof Button
            && !$v instanceof TextField
            && !$v instanceof Stack
            && (!($v instanceof Label || $v instanceof Text) || !$v->hasTag)
        );
        // A row of any view a Section holds, tagged (an HStack of an icon and a name, System Settings'), makes it a list too.
        $inSections = array_merge([], ...array_map(static fn(View $v): array => (
            $v instanceof Section ? ListView::flat($v->content()) : []
        ), $flat));
        return (
            array_any($flat, $any)
            || array_any(
                $inSections,
                static fn(View $v): bool => $v->hasTag && !($v instanceof Label || $v instanceof Text),
            )
        );
    }

    /** The tag of the item of $content keyed $key, null for none. @param array<mixed> $content */
    private static function tagOf(array $content, string $key): mixed
    {
        foreach (ListView::flat($content) as $v) {
            if ($v instanceof Section) {
                $t = self::tagOf($v->content(), $key);
                if ($t !== null) {
                    return $t;
                }
                continue;
            }
            if ($v->hasTag && (string) $v->tagValue === $key) {
                return $v->tagValue;
            }
        }
        return null;
    }

    private static function items(Context $c, Env $env, array $content): void
    {
        foreach (ListView::flat($content) as $v) {
            if ($v instanceof Divider || $v instanceof Button || $v instanceof TextField || $v instanceof Stack) {
                // Actions, separators and inline editors in a native sidebar are
                // not selectable data rows; keep them in the same scrolling list.
                $v->render($c, $env->along(Node::COLUMN));
                continue;
            }
            if ($v instanceof Section) {
                $make = static fn() => new class {
                    public bool $open = true;
                };
                $own = $c->runtime?->local($c->upcomingId(), $make) ?? $make();
                $open = $own->open;
                $c->sidebarSection(Localized::string($v->header, $env), $open, function () use ($c, $env, $v): void {
                    self::items($c, $env, $v->content());
                });
                $own->open = $open;
                continue;
            }
            if (!$v->hasTag) {
                throw new \LogicException(
                    'a sidebar item takes a tag(), what it chooses: Label(\'Inbox\', systemImage: \'tray\')->tag(\'inbox\')',
                );
            }
            [$title, $icon] = match (true) {
                $v instanceof Label => [
                    $v->text ?? $v->title,
                    $v->image
                        ?? (
                            $v->systemImage === null
                                ? null
                                : static fn(int $rgb) => Image::symbol($v->systemImage, 16, $rgb)
                        ),
                ],
                $v instanceof Text => [$v, null], // said as the Text says it: Text(verbatim:) as it is
                default => throw new \LogicException('a sidebar item is a Label or a Text, not ' . get_debug_type($v)),
            };
            $badge = $v->badgeValue === null
                ? null
                : static fn() => $c->badge(
                    is_int($v->badgeValue) ? number_format($v->badgeValue) : Localized::string($v->badgeValue, $env),
                );
            $rowEnv = $v->sets === [] ? $env : $env->with($v->sets);
            $actions = $v->sidebarTrailingContent;
            $trailing = $actions === null
                ? $badge
                : static function (bool $hovered) use ($c, $badge, $actions, $env): void {
                    if ($badge !== null) {
                        $badge();
                    }
                    View::renderAll($c, $env->along(Node::ROW), $actions($hovered));
                };
            // Tagged labels retain native choice, but their declared row
            // geometry and content typography still apply to that row.
            $style =
                $v->mods === [] && $rowEnv->font === null && $rowEnv->weight === null && $rowEnv->color === null
                    ? null
                    : static function (Node $row, Node $text, ?Node $iconNode) use ($v, $rowEnv): void {
                        $rowEnv->font?->apply($text);
                        if ($rowEnv->weight !== null) {
                            $text->fontWeight($rowEnv->weight->value);
                        }
                        if ($rowEnv->color !== null) {
                            $text->textColor($rowEnv->color->rgb($rowEnv), $rowEnv->color->alphaIn($rowEnv));
                        }
                        foreach ($v->mods as [$kind, $args]) {
                            if ($kind === 'frame' && $args[1] !== null) {
                                $row->size(0, $args[1]);
                            } elseif ($kind === 'radius') {
                                $row->radius($args[0])->clip();
                            } elseif ($kind === 'opacity') {
                                $text->opacity($args[0]);
                                $iconNode?->opacity($args[0]);
                            } elseif ($kind === 'padding') {
                                [$edges, $l] = $args;
                                [$pt, $pr, $pb, $ps] = $row->sides();
                                $row->padding(
                                    $edges->top() ? $pt + $l : $pt,
                                    $edges->trailing() ? $pr + $l : $pr,
                                    $edges->bottom() ? $pb + $l : $pb,
                                    $edges->leading() ? $ps + $l : $ps,
                                );
                            } elseif ($kind === 'border' && $args[0]->alphaIn($rowEnv) > 0) {
                                $row->border($args[1], $args[0]->rgb($rowEnv), $args[0]->alphaIn($rowEnv));
                            }
                        }
                    };
            $item = $c->sidebarItem(
                (string) $v->tagValue,
                Localized::string($title, $env),
                $icon,
                $trailing,
                $rowEnv->tint?->rgb($rowEnv),
                $v->identity === null ? null : (string) $v->identity,
                $style,
                small: $rowEnv->controlSize === \ControlSize::small,
            );
            foreach ($v->events as [$kind, $a]) {
                if ($kind === 'help') {
                    $item->tooltip(Localized::string($a, $env));
                } elseif ($kind === 'menu') {
                    $item->contextMenu(static fn(\MyPHP\UI\Menu $m) => Menu::items($m, $a, $env));
                } elseif ($kind === 'dragGesture') {
                    self::dragGesture($c, $item, $a);
                }
            }
        }
    }
}
