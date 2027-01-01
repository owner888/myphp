<?php

declare(strict_types=1);

namespace MyPHP\Platform\iOS;

use MyPHP\{Window as CoreWindow, WindowOptions};
use MyPHP\Native\iOS;
use MyPHP\UI\{Content, Context};
use MyPHP\UI\Declarative\{Presentation, View};

/** One presented UIKit controller. Its surface token is not a new UIWindowScene. @internal */
final class ViewSheet
{
    private ?CoreWindow $child = null;
    private ?array $options = null, $applied = null;
    private array $detents = [];
    private float $ownerHeight = 0;

    public function __construct(CoreWindow $owner, private Presentation $request, public readonly int $token)
    {
        $f = iOS::ffi();
        $before = $f->myphp_ios_current_scene();
        $f->myphp_ios_select_scene($token);
        try {
            $child = $this->child = new CoreWindow(new WindowOptions(
                parent: $owner,
                modal: true,
                content: Content::engine($this->render(...)),
            ));
            $child->native()->hostedSheet = $this;
            $child->on('closed', $this->closed(...));
        } catch (\Throwable $e) {
            $f->myphp_ios_end_sheet($token);
            throw $e;
        } finally {
            $f->myphp_ios_select_scene($before);
        }
    }

    public function update(?Presentation $next): bool
    {
        if (!$this->child || !$next?->shown || !$this->request->sameController($next)) {
            return false;
        }
        if ($this->request !== $next) {
            $this->request = $next;
            $this->child->invalidate();
        }
        return true;
    }

    public function poll(): void
    {
        $f = iOS::ffi();
        if (!$this->child || !$f->myphp_ios_select_scene($this->token)) {
            return;
        }
        $owner = $this->child->parent()->native()->scene;
        try {
            if (!$this->request->shown || $f->myphp_ios_sheet_dismissed()) {
                $this->dismiss();
            } else {
                $this->child->native()->pollEvents();
            }
        } finally {
            $f->myphp_ios_select_scene($owner);
        }
    }

    private function render(Context $c): void
    {
        if (!$this->request->shown) {
            return;
        }
        $f = iOS::ffi();
        $c->sheetCompactWidth = (bool) $f->myphp_ios_sheet_compact(1);
        $c->sheetCompactHeight = (bool) $f->myphp_ios_sheet_compact(0);
        if ($this->request->kind !== 'fullScreen') {
            $c->root->color = null; // UIKit owns the sheet or popover material.
        }
        $root = $this->request->renderSheet($c);
        if ($this->request->kind === 'fullScreen') {
            $this->options ??= ['locked' => true];
            return;
        }
        if ($this->request->kind === 'popover') {
            $anchor = $this->child->parent()->runtime->presentationAnchor($this->request);
            if ($anchor === null) {
                $this->request->shown = false;
                return;
            }
            $this->options = ['anchor' => $anchor, 'size' => $this->request->preferredSize,
                'edge' => $this->request->arrowEdge?->name, 'locked' => $root?->dismissDisabled ?? false];
            return;
        }
        $detents = $root?->sheetDetents ?? [];
        $height = $detents ? $this->child->parent()->bounds()->height : 0;
        if ($this->options !== null && $this->detents == $detents && $height == $this->ownerHeight
            && $this->options['locked'] === ($root?->dismissDisabled ?? false)
            && ($this->options['radius'] ?? null) === $root?->sheetCornerRadius
            && ($this->options['grabber'] ?? null) === $root?->sheetGrabber) {
            return;
        }
        $this->ownerHeight = $height;
        $this->detents = $detents;
        $this->options = self::options($root, $height);
    }

    /** Preserve system medium/large identities instead of baking in a screen height. */
    public static function options(?View $root, float $ownerHeight): array
    {
        $levels = $order = [];
        foreach ($root?->sheetDetents ?? [] as $detent) {
            [$kind, $value] = $detent->specification();
            if (!is_finite($value) || $value <= 0 || ($kind === 'fraction' && $value > 1)) {
                throw new \InvalidArgumentException('Sheet heights must be positive and fractions in (0, 1].');
            }
            $key = "$kind:$value";
            $levels[$key] = [$kind, $value];
            $order[$key] = $kind === 'large' ? INF : $detent->points($ownerHeight);
        }
        // SwiftUI accepts a set. UIKit requires increasing order and resolves custom values itself.
        asort($order, SORT_NUMERIC);
        $sorted = [];
        foreach ($order as $key => $_) {
            $sorted[] = $levels[$key];
        }
        $options = ['locked' => $root?->dismissDisabled ?? false, 'detents' => $sorted];
        if ($root?->sheetGrabber !== null) {
            $options['grabber'] = $root->sheetGrabber;
        }
        if ($root?->sheetCornerRadius !== null) {
            $options['radius'] = $root->sheetCornerRadius;
        }
        return $options;
    }

    /** Called after the last layout pass and Metal submission, never from a UIKit delegate. */
    public function presented(): bool
    {
        if (!$this->request->shown || $this->child === null) {
            $this->dismiss();
            return false;
        }
        if ($this->options !== $this->applied && $this->options !== null) {
            iOS::ffi()->myphp_ios_configure_sheet(json_encode($this->options, JSON_THROW_ON_ERROR));
            $this->applied = $this->options;
        }
        return true;
    }

    public function dismiss(): void
    {
        $this->child?->destroy();
    }

    private function closed(): void
    {
        $owner = $this->child->parent();
        $this->request->endController($owner->runtime->sheet);
        $this->child = null;
        iOS::ffi()->myphp_ios_end_sheet($this->token);
        $owner->invalidate();
    }
}
