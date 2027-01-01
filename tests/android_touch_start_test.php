<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Native\Android;
use MyPHP\Platform\Android\Window as Phone;
use MyPHP\UI\{FrameCounters, Node, Theme};
use MyPHP\Window;

require_once __DIR__ . '/RunLoopHost.php';

// Drive the real Android recognizer, not synthetic scroll events. Only the
// launcher and EGL boundary are stubbed. Headless supplies display ticks.
if (!in_array(PHP_OS_FAMILY, ['Darwin', 'Linux'], true) || !shell_exec('command -v cc')) {
    return;
}

(static function (): void {
    $lib = tempnam(sys_get_temp_dir(), 'density-');
    $binding = new \ReflectionProperty(Android::class, 'f');
    $saved = $binding->getValue();
    try {
        $flag = PHP_OS_FAMILY === 'Darwin' ? '-dynamiclib' : '-shared';
        $code = <<<'C'
            int posted, draws;
            float myphp_get_density(void) { return 2.625f; }
            void myphp_frame_pending(int pending) { posted = pending; }
            void *myphp_get_native_window(void) { draws++; return 0; }
            C;
        exec('echo ' . escapeshellarg($code) . " | cc -fPIC $flag -x c - -o " . escapeshellarg($lib) . ' 2>&1', $lines, $status);
        same(0, $status, 'density stub: ' . implode("\n", $lines));
        if ($status !== 0) {
            return;
        }
        $ffi = \FFI::cdef('extern int posted, draws; float myphp_get_density(void);
            void myphp_frame_pending(int); void *myphp_get_native_window(void);', $lib);
        $binding->setValue(null, $ffi);
        $state = (object) ['taps' => 0, 'pager' => false, 'page' => 'a'];
        $h = new Headless(static function () use ($state) {
            $rows = [];
            foreach (range(0, 15) as $i) {
                $rows[] = Button("Row $i", action: static fn() => $state->taps++)->frame(height: 50);
            }
            $list = ScrollView()(LazyVStack(spacing: 0)(...$rows));
            return $state->pager ? TabView($state->page)(
                Tab('First', value: 'a')($list),
                Tab('Second', value: 'b')(Text('Next')),
            )->tabViewStyle(\TabViewStyle::page) : $list;
        }, 320, 320);
        $h->theme = Theme::phone(false);
        $h->rt->touch = $h->rt->touchMode = $h->paints = true;
        $h->frame(3);
        $window = new \ReflectionClass(Window::class)->newInstanceWithoutConstructor();
        new \ReflectionProperty($window, 'input')->setValue($window, $h->input);
        new \ReflectionProperty($window, 'runtime')->setValue($window, $h->rt);
        $phone = new \ReflectionClass(Phone::class)->newInstanceWithoutConstructor();
        new \ReflectionProperty($phone, 'w')->setValue($phone, $window);
        $touch = static fn(int $action, float $x, float $y, int $ms) => $phone->onTouch($action, $x * 2.625, $y * 2.625, $ms);
        withRunLoop(static function () use ($h, $touch, $phone, $state, $ffi): void {
            // Stop before EGL. Count attempts, not displayed frames.
            $frame = new \ReflectionProperty($phone, 'frame');
            $frame->setValue($phone, static function (): void {});
            $touch(Android::ACTION_DOWN, 120, 160, 10);
            same(1, $ffi->posted, 'down requests a callback when no frame is in progress');
            $phone->onFrame(12);
            $h->frame(1);
            same([0, 1], [$ffi->posted, $ffi->draws], 'draw consumes the pending request');
            $touch(Android::ACTION_MOVE, 120, 158, 20);
            $phone->onFrame(20);
            same([0, 1], [$ffi->posted, $ffi->draws], 'reserved tick below threshold skips EGL');
            $touch(Android::ACTION_MOVE, 120, 148, 28);
            $touch(Android::ACTION_MOVE, 120, 146, 28);
            $phone->onFrame(28);
            $h->frame(1);
            same([0, 2], [$ffi->posted, $ffi->draws], 'multiple moves before animation consume one draw without a trailing request');
            $phone->onPause();
            $phone->requestFrame();
            $phone->onFrame(36);
            same([0, 2], [$ffi->posted, $ffi->draws], 'pause consumes the outstanding callback without drawing');
            $phone->onResume();
            same(1, $ffi->posted, 'resume explicitly requests a new callback');
            $touch(Android::ACTION_CANCEL, 120, 146, 40);
            $phone->onFrame(44);
            $h->frame(2);
            $frame->setValue($phone, null);
            [$x, $y] = $h->middle($h->byText('Row 3'));
            $touch(Android::ACTION_DOWN, $x, $y, 100);
            $h->frame(1);
            $touch(Android::ACTION_MOVE, $x, $y - 6, 108);
            same([], $h->input->events, 'at the threshold the press is still a tap');
            $touch(Android::ACTION_UP, $x, $y - 6, 110);
            $h->frame(2);
            same(1, $state->taps, 'tap delivered once');

            // The platform can deliver a fast swipe as DOWN/UP with no intermediate MOVE.
            foreach ([false, true] as $drawDown) {
                [$x, $y] = $h->middle($h->byText('Row 3'));
                $touch(Android::ACTION_DOWN, $x, $y, 120);
                if ($drawDown) {
                    $h->frame(1);
                    $touch(Android::ACTION_MOVE, $x, $y - 4, 126);
                }
                $touch(Android::ACTION_UP, $x, $y - 19, 142);
                same(['scroll', 'scrollEnd'], array_column($h->input->events, 0), 'lift can be the first sample past slop');
                same(-13.0, $h->input->events[0][4] ?? null, 'a late crossing consumes slop only once');
                $h->frame(2);
                same(1, $state->taps, 'a swipe with no crossing MOVE never activates the row');
            }

            $start = $h->byText('Row 3')->y;
            $touch(Android::ACTION_DOWN, $x, $y, 200);
            $h->frame(1);
            $touch(Android::ACTION_MOVE, $x, $y - 4, 204);
            $touch(Android::ACTION_MOVE, $x, $y - 18.5, 208);
            $c = $h->rt->frameCounters = new FrameCounters();
            $h->frame(1);
            same(1, $c->scrollInputs, 'crossing is already a nonzero scroll sample');
            same(12.5, $start - $h->byText('Row 3')->y, 'first draw moves by the excess in points');
            check(!$h->input->mouseInside, 'crossing cancels hover as well as the press');
            $touch(Android::ACTION_MOVE, $x, $y - 22.5, 216);
            check(!$h->input->mouseInside, 'an already-owned scroll move does not bring hover back');
            $h->frame(1);
            same(16.5, $start - $h->byText('Row 3')->y, 'later moves do not pay the threshold again');
            $touch(Android::ACTION_MOVE, $x, $y - 20.5, 224);
            check(!$h->input->mouseInside, 'reversing an active scroll does not bring hover back');
            $h->frame(1);
            same(14.5, $start - $h->byText('Row 3')->y, 'reverse immediately');
            $touch(Android::ACTION_UP, $x, $y - 20.5, 225);
            $h->frame(1);
            same(1, $state->taps, 'release after scrolling is not a tap');
            $fling = new \ReflectionProperty($phone, 'fling')->getValue($phone);
            same([0.0, 0.0], $fling->step(230_000_000), 'pending finger displacement is not doubled at release');
            check(abs($fling->vy - 901.319296) < 1e-6, 'raw samples include the reversal before lift, not just the net drag');

            // The first tap inside the moving list stops it. A fresh one may click.
            [$x, $y] = $h->middle($h->byText('Row 3'));
            $touch(Android::ACTION_DOWN, $x, $y, 240);
            check($h->rt->movedTouchScroll !== null && $h->rt->heldTouchScroll === $h->rt->movedTouchScroll, 'hold the stopped container');
            $h->frame(1);
            $touch(Android::ACTION_UP, $x, $y, 256);
            same(null, $h->rt->heldTouchScroll, 'lifting ends the hold');
            $h->frame(2);
            same(1, $state->taps, 'catching inertia does not click a passing row');
            $touch(Android::ACTION_DOWN, $x, $y, 260);
            $touch(Android::ACTION_UP, $x, $y, 282);
            $h->frame(2);
            same(2, $state->taps, 'next deliberate tap is not blocked by a timeout');

            // Interrupt and reverse without lifting. Only the moving container may take a stop.
            $active = new \ReflectionProperty($phone, 'fling');
            $active->setValue($phone, $fling);
            check(!$h->rt->catchesScroll(400, $y, null), 'a tap outside the moving list is not intercepted');
            check(!$h->rt->catchesScroll($x, $y, -999), 'a target outside the list is not intercepted');
            $touch(Android::ACTION_DOWN, $x, $y, 284);
            $touch(Android::ACTION_MOVE, $x, $y + 15, 292);
            same(null, $h->rt->heldTouchScroll, 'reversing ends the hold before the next tick');
            same(['scroll'], array_column($h->input->events, 0), 'a stopping finger can immediately reverse');
            same(9.0, $h->input->events[0][4], 'reverse pan consumes only one slop');
            $touch(Android::ACTION_UP, $x, $y + 15, 296);
            $h->frame(2);
            same(2, $state->taps, 'catch then reverse never clicks');

            foreach (['cancel', 'pause'] as $reason) {
                $active->setValue($phone, $fling);
                $touch(Android::ACTION_DOWN, $x, $y, 298);
                check($h->rt->heldTouchScroll !== null, "hold before $reason");
                if ($reason === 'pause') {
                    $phone->onPause();
                    $phone->onResume();
                } else {
                    $touch(Android::ACTION_CANCEL, $x, $y, 299);
                }
                same(null, $h->rt->heldTouchScroll, "$reason ends the hold");
            }

            // The down and both moves can all arrive before the display tick.
            $touch(Android::ACTION_DOWN, 80, 140, 300);
            same(null, new \ReflectionProperty($phone, 'fling')->getValue($phone), 'a fresh touch stops inertia immediately');
            $touch(Android::ACTION_MOVE, 86, 148, 305);
            $touch(Android::ACTION_MOVE, 88, 151, 308);
            same(1, count($h->input->events), 'pending press cancelled and deltas coalesced');
            check(!$h->input->mouseInside, 'the last move in a coalesced scroll batch cannot restore hover');
            [$name, $sx, $sy, $dx, $dy] = $h->input->events[0];
            same(['scroll', 80.0, 140.0], [$name, $sx, $sy], 'route through the original hit');
            check(abs($dx - 4.4) < 1e-6 && abs($dy - 6.2) < 1e-6, 'diagonal keeps direction and consumes six points in total');
            $touch(Android::ACTION_CANCEL, 88, 151, 309);
            same('scrollCancel', $h->input->events[1][0], 'pinch cancellation ends the scroll without a lift');
            $h->frame(1);
            $touch(Android::ACTION_MOVE, 88, 200, 315);
            same([], $h->input->events, 'cancelled touch cannot continue');

            $state->pager = true;
            $h->frame(3);
            [$x, $y] = $h->middle($h->byText('Row 3'));
            same(Node::HORIZONTAL, $h->rt->dragAxesAt($x, $y), 'press starts inside the horizontal pager');
            $touch(Android::ACTION_DOWN, $x, $y, 330);
            $touch(Android::ACTION_UP, $x, $y - 12, 355);
            same(['scroll', 'scrollEnd'], array_column($h->input->events, 0), 'pager yields to an across-axis lift');
            same(-4.0, $h->input->events[0][4], 'late crossing honors the pager threshold');
            $h->frame(2);
            $touch(Android::ACTION_DOWN, $x, $y, 360);
            $touch(Android::ACTION_UP, $x - 12, $y, 380);
            same(['down', 'drag', 'up'], array_column($h->input->events, 0), 'along-axis lift remains a pager drag');
            $h->frame(2);
            same(2, $state->taps, 'a late axis decision is never a tap');
            $touch(Android::ACTION_DOWN, $x, $y, 400);
            $h->frame(1);
            $touch(Android::ACTION_MOVE, $x, $y - 8, 408);
            same([], $h->input->events, 'axis lock waits through eight points');
            $touch(Android::ACTION_MOVE, $x, $y - 11, 416);
            same(-3.0, $h->input->events[0][4], 'scroll receives only the excess across the pager axis');
            $h->frame(1);
            $touch(Android::ACTION_UP, $x, $y - 11, 520);
            $h->frame(1);
            $touch(Android::ACTION_DOWN, $x, $y, 600);
            $touch(Android::ACTION_MOVE, $x - 15, $y - 1, 608);
            same(['down', 'drag'], array_column($h->input->events, 0), 'horizontal swipe still belongs to the pager');
            check($h->input->mouseInside, 'a control drag keeps its pointer state');
            $h->frame(1);
            $touch(Android::ACTION_CANCEL, $x - 15, $y - 1, 610);
        });
    } finally {
        $binding->setValue(null, $saved);
        @unlink($lib);
    }
})();