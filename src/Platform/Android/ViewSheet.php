<?php

declare(strict_types=1);

namespace MyPHP\Platform\Android;

use MyPHP\{Logger, Window as CoreWindow, WindowOptions};
use MyPHP\Native\Jni;
use MyPHP\UI\{Content, Context, Runtime};
use MyPHP\UI\Declarative\{Presentation, View};

/** One Activity-owned dialog. The PHP child can outlive its Java window across pause/resume. @internal */
final class ViewSheet
{
    private const ACTIVITY = 'com/owner888/myphp/MyphpActivity';
    private static int $serial = 0;
    public private(set) int $token = 0;
    private ?CoreWindow $child = null;
    private ?array $options = null, $applied = null;

    public function __construct(private readonly CoreWindow $owner, private Presentation $request)
    {
        $child = $this->child = new CoreWindow(new WindowOptions(
            parent: $owner, modal: true, content: Content::engine($this->render(...)),
        ));
        $child->runtime->escape = $this->escape(...);
        $child->on('closed', $this->closed(...));
    }

    public function window(): ?Window
    {
        return $this->child?->native();
    }

    public function update(?Presentation $next): bool
    {
        if (!$next?->shown || !$this->child || !$this->request->sameController($next)) {
            return false;
        }
        if ($this->request !== $next) {
            $this->request = $next;
            $this->child->invalidate();
        }
        return true;
    }

    private function render(Context $c): void
    {
        if (!$this->request->shown) {
            return;
        }
        [$width, $height] = $this->owner->contentSize();
        $c->sheetCompactWidth = $width < 600;
        $c->sheetCompactHeight = $height < 500;
        $root = $this->request->renderSheet($c);
        $anchor = $this->owner->runtime->presentationAnchor($this->request);
        if ($this->request->kind === 'popover' && $anchor === null) {
            $this->request->shown = false;
            return;
        }
        $this->options = self::options($this->request, $root, $anchor, $this->owner->runtime->direction());
        if ($this->options['kind'] === 'sheet' && ($root?->sheetGrabber ?? count($this->options['detents']) > 1)) {
            $c->sheetHandle(true);
        }
    }

    /** Preserve the detent identities so window metrics and IME changes can resolve them again. */
    public static function options(Presentation $request, ?View $root, ?array $anchor, bool $rtl): array
    {
        $spec = ['kind' => $request->kind, 'locked' => $root?->dismissDisabled ?? false];
        if ($request->kind === 'popover') {
            return $spec + ['anchor' => $anchor, 'size' => $request->preferredSize,
                'edge' => $request->arrowEdge?->name, 'rtl' => $rtl];
        }
        if ($request->kind === 'sheet') {
            $spec['detents'] = [];
            foreach ($root?->sheetDetents ?? [] as $level) {
                [$kind, $value] = $level->specification();
                if (!is_finite($value) || $value <= 0 || ($kind === 'fraction' && $value > 1)) {
                    throw new \InvalidArgumentException('Sheet heights must be positive and fractions in (0, 1].');
                }
                $spec['detents'][] = [$kind, $value];
            }
        }
        return $spec;
    }

    /** The initial layout uses the owner's available size before the dialog has a Surface. */
    public function apply(): void
    {
        if (!$this->request->shown) {
            $this->dismiss();
            return;
        }
        if ($this->options === null || $this->applied === $this->options) {
            return;
        }
        if (!$this->token) {
            $this->token = ++self::$serial;
        }
        $ok = Jni::callStatic(self::ACTIVITY, 'configureModal', '(ILjava/lang/String;)Z',
            $this->token, json_encode($this->options, JSON_THROW_ON_ERROR));
        if (!$ok) {
            Logger::error('The Activity could not present the modal window', 'android');
            $this->dismiss();
            return;
        }
        $this->applied = $this->options;
        if ($window = $this->window()) {
            $window->corner = Jni::callStatic(self::ACTIVITY, 'modalCornerRadius', '()F');
        }
    }

    /** A top drag needs no scroll view. Elsewhere only a vertical scroller at its start hands off. */
    public static function offeredDrag(Runtime $runtime, float $x, float $y, float $dy, bool $captured = false): float
    {
        if ($captured) {
            return $dy; // The original hit can be outside the shrinking viewport.
        }
        $room = $runtime->scrollRoomAbove($x, $y);
        if ($room === INF) {
            return 0.0;
        }
        if ($y >= 0 && $y < 48) {
            return $dy; // Android's 48 dp top touch target
        }
        return match ($room) {
            null => 0.0,
            0.0 => $dy,
            default => max(0.0, $dy - $room),
        };
    }

    /** Use the last continuous direction, not the average of a pull and its reversal.
     * @param list<array{int, float, float}> $samples */
    public static function velocityStart(array $samples): array
    {
        $direction = 0;
        for ($i = count($samples) - 1; $i > 0; --$i) {
            $step = $samples[$i][2] <=> $samples[$i - 1][2];
            if ($step * $direction < 0) {
                break;
            }
            if ($step !== 0) {
                $direction = $step;
            }
        }
        return $samples[$i];
    }

    /** MotionEvent action; MOVE in pixels, UP in pixels/second. The host owns the current window bounds. */
    public function drag(int $action, float $value = 0.0): float
    {
        return $this->token ? Jni::callStatic(self::ACTIVITY, 'dragModal', '(IIF)F', $this->token, $action, $value) : 0.0;
    }

    private function escape(): void
    {
        if (!($this->options['locked'] ?? false)) {
            $this->request->shown = false;
        }
    }

    public function suspend(): void
    {
        $token = $this->token;
        $this->token = 0;
        $this->applied = null;
        $this->window()?->destroySurface();
        if ($token) {
            Jni::callStatic(self::ACTIVITY, 'dismissModal', '(I)V', $token);
        }
    }

    public function dismiss(): void
    {
        $this->child?->destroy();
    }

    private function closed(): void
    {
        $this->suspend();
        $this->child = null;
        $this->request->endController($this->owner->runtime->sheet);
        $this->owner->invalidate();
    }
}
