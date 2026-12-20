<?php

// More of the reference implementation's tests of input (paste_test.go TestOnPaste, richtext_test.go
// TestMeasureTextAgain, gridview_test.go TestGridViewResizes): a paste the
// app takes or leaves, by the keys and the menus, and what undo makes of
// it; text measured again the same; a grid view widened, its columns and
// keys.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\Context;
use MyPHP\UI\GridState;
use MyPHP\UI\Key;
use MyPHP\UI\Span;
use MyPHP\UI\TextState;

require_once __DIR__ . '/SelectionTest.php';

// A paste: left, it inserts; taken, by Cmd+V or the menus, nothing changes and the selection stays; nothing to undo; an empty clipboard seen too.
$text = new TextState('hello world');
$seen = [];
$attached = 0;
$text->onPaste = function (string $s) use (&$seen, &$attached): bool {
    $seen[] = $s;
    if (strlen($s) > 5) {
        $attached++;
        return true;
    }
    return false;
};
$h = new Headless(
    function (Context $c) use ($text, &$attached): void {
        $c->column();
        $c->text("$attached attached");
        $c->textarea($text, '', 200)->label('draft');
        $c->end();
    },
    300,
    200,
);
$h->frame();
$h->clickLabel('draft');
$h->key(Key::DOWN, 'moveToEndOfDocument:', Key::COMMAND);
setClip($h, '!');
$h->input->push(['edit', 'paste']);
$h->frame(); // Cmd+V: the Edit menu's Paste
same('hello world!', $text->text, 'a paste left inserts');
setClip($h, 'a large block');
$h->input->push(['edit', 'paste']);
$h->frame();
check($h->byText('1 attached') !== null && $text->text === 'hello world!', 'taken by Cmd+V: nothing inserted');
$edit = function (string $command) use ($h): void {
    $h->input->push(['edit', $command]);
    $h->frame();
}; // the Edit menu's, as Cmd+A, Cmd+V and Cmd+Z go
$edit('selectAll');
$edit('paste');
check($h->byText('2 attached') !== null && $text->text === 'hello world!', 'taken by the menu');
$edit('delete');
same('', $text->text, 'the selection it left stayed');
$edit('undo');
same('hello world!', $text->text, 'undone');
$edit('undo');
same('hello world', $text->text, 'undone twice: the paste taken left nothing to undo');
setClip($h, '');
$h->input->push(['edit', 'paste']);
$h->frame();
same(['!', 'a large block', 'a large block', ''], $seen, 'what it saw, an empty clipboard too');

// Measured again, the same; longer, wider; bolder and bigger, wider.
$h = new Headless(function (Context $c): void {}, 100, 100);
$h->frame();
$c = new Context($h->metrics, $h->rt, 100, 100, $h->theme);
[$short] = $c->measureText(0, new Span('000'));
[$long] = $c->measureText(0, new Span('000000'));
[$bold] = $c->measureText(0, new Span('000', size: 30, weight: 800));
[$again] = $c->measureText(0, new Span('000'));
check($again == $short && $long > $short && $bold > $short, json_encode([$short, $long, $bold, $again]));

// A grid view widened: its columns from its width, and Down moves by them.
$s = new GridState();
$s->selects = true;
$s->selected = 13;
$h = new Headless(
    function (Context $c) use ($s): void {
        $c->column(0, 0, 1);
        $c->gridView($s, 100, 100, 80, fn(int $i) => $c->text("Item $i"))->grow = 1;
        $c->end();
    },
    448,
    300,
);
$h->frame();
same(4, $s->cols, '4 columns in 448');
$h->w = 664;
$h->frame();
same(6, $s->cols, '(664 + 8) / 108: 6 columns');
$h->clickText('Item 13');
$h->down();
same(19, $s->selected, 'Down from 13 in 6 columns');

// A list's rows of buttons reorder by a drag from a button, which a press that does not move clicks.
$items = ['a', 'b', 'c', 'd'];
$moves = [];
$clicked = '';
$ls = new \MyPHP\UI\ListState();
$ls->reorder = function (array $rows, int $to) use (&$moves): void {
    $moves[] = [...$rows, $to];
};
$h = new Headless(
    function (Context $c) use ($ls, $items, &$clicked): void {
        $c->column(0, 0, 1);
        $c->list($ls, count($items), function (int $i) use ($c, $items, &$clicked): void {
            $b = $c->buttonBase()->padding(8);
            $c->text($items[$i]);
            $c->end();
            if ($c->clicked($b)) {
                $clicked .= $items[$i];
            }
        })->height(200);
        $c->end();
    },
    300,
    400,
);
$h->frame();
$rb = $h->rect($h->byText('b'));
$rd = $h->rect($h->byText('d'));
$h->hover($rb[0], $rb[1] + ($rb[3] / 2));
$h->press($rb[0], $rb[1] + ($rb[3] / 2));
for ($k = 1; $k <= 4; $k++) {
    $h->drag($rb[0], $rb[1] + ($rb[3] / 2) + ((($rd[1] + $rd[3] + 8 - $rb[1] - ($rb[3] / 2)) * $k) / 4));
}
$h->release($rd[0], $rd[1] + $rd[3] + 8);
check(
    $moves === [[1, 4]] && $clicked === '',
    'b dragged from its button below d: to the end, no click: ' . json_encode($moves),
);
$h->clickText('a');
check($clicked === 'a' && count($moves) === 1, 'a press that does not move clicks the button');

// The wheel a handler leaves goes to the handlers around it: an editor scrolls under what shields its presses;
// a handler around a scrolling container sees it before the container moves.
$wheeled = [];
$zoom = false;
$h = new Headless(
    function (Context $c) use (&$wheeled, &$zoom): void {
        $c
            ->column()
            ->size(300, 200)
            ->label('editor')
            ->handleInput(function (\MyPHP\UI\InputEvent $e) use (&$wheeled): bool {
                if ($e->kind !== \MyPHP\UI\InputEvent::SCROLL) {
                    return false;
                }
                $wheeled[] = 'editor';
                return true;
            });
        $c
            ->column()
            ->size(100, 40)
            ->label('annotation')
            ->handleInput(fn(\MyPHP\UI\InputEvent $e): bool => $e->kind === \MyPHP\UI\InputEvent::POINTER_DOWN); // takes its presses, not the wheel
        $c->end();
        $c->end();
        $c
            ->column()
            ->size(300, 200)
            ->label('canvas')
            ->handleInput(function (\MyPHP\UI\InputEvent $e) use (&$wheeled, &$zoom): bool {
                if ($e->kind !== \MyPHP\UI\InputEvent::SCROLL || !$zoom) {
                    return false;
                }
                $wheeled[] = 'canvas';
                return true;
            });
        $c->scroll()->size(300, 200)->label('scroller');
        for ($i = 0; $i < 30; $i++) {
            $c->text("line $i")->height(20);
        }
        $c->end();
        $c->end();
    },
    400,
    500,
);
$h->frame();
[$x, $y] = $h->middle($h->byLabel('annotation'));
$h->input->push(['scroll', $x, $y, 0, -30]);
$h->frame();
same(['editor'], $wheeled, 'the wheel over what takes only presses: the handler around it scrolls');
[$x, $y] = $h->middle($h->byLabel('scroller'));
$zoom = true;
$h->input->push(['scroll', $x, $y, 0, -30]);
$h->frame();
same(['editor', 'canvas'], $wheeled, 'a handler around a scrolling container takes the wheel first');
same(0.0, $h->byLabel('scroller')->scroll->y, 'and the container stays');
$zoom = false;
$h->input->push(['scroll', $x, $y, 0, -30]);
$h->frame();
check($h->byLabel('scroller')->scroll->y > 0, 'left by it: the container scrolls');

// A touchpad's swipe stays with the handler that took it, as AppKit keeps a gesture's scrolling with the view it began
// over: moved from under the pointer by the swipe itself, or made to take the pointer no more, it hears the rest of
// the swipe and its momentum. The next swipe, and a wheel's notch, go to what is under the pointer.
$heard = [];
$at = 0.0;
$quiet = false;
$leave = false;
$gone = false;
$h = new Headless(
    function (Context $c) use (&$heard, &$at, &$quiet, &$leave, &$gone): void {
        if (!$gone) {
            $pager = $c
                ->key('pager')
                ->column()
                ->absolute()
                ->at($at, 0)
                ->size(100, 100)
                ->label('pager')
                ->handleInput(function (\MyPHP\UI\InputEvent $e) use (&$heard, &$at, &$leave): bool {
                    if ($e->kind !== \MyPHP\UI\InputEvent::SCROLL) {
                        return false;
                    }
                    $heard[] = 'pager ' . $e->phase . ($e->momentum ? ' momentum' : '');
                    if ($leave) {
                        return false;
                    }
                    $at += $e->dx;
                    return true;
                });
            if ($quiet) {
                $pager->ignoreInput();
            }
            $c->end();
        }
        $c
            ->key('other')
            ->column()
            ->absolute()
            ->at(300, 0)
            ->size(100, 100)
            ->label('other')
            ->handleInput(function (\MyPHP\UI\InputEvent $e) use (&$heard): bool {
                if ($e->kind !== \MyPHP\UI\InputEvent::SCROLL) {
                    return false;
                }
                $heard[] = 'other ' . $e->phase;
                return true;
            });
        $c->end();
    },
    400,
    100,
);
$h->frame();
$swipe = function (float $x, int $phase, float $dx = 0.0, bool $momentum = false) use ($h): bool {
    $took = $h->input->push(['scroll', $x, 50.0, $dx, 0.0, true, $momentum, $phase]);
    $h->frame();
    return $took;
};
$swipe(50, \MyPHP\UI\InputEvent::PHASE_BEGAN);
$swipe(50, \MyPHP\UI\InputEvent::PHASE_CHANGED, -150);
same(150.0, $h->rect($h->byLabel('pager'))[0], 'the swipe moved its handler from under the pointer');
$swipe(50, \MyPHP\UI\InputEvent::PHASE_CHANGED, -10);
$quiet = true;
$h->frame();
$swipe(50, \MyPHP\UI\InputEvent::PHASE_CHANGED, -10);
$swipe(50, \MyPHP\UI\InputEvent::PHASE_ENDED);
$swipe(50, 0, -5, true);
same(
    ['pager 1', 'pager 4', 'pager 4', 'pager 4', 'pager 8', 'pager 0 momentum'],
    $heard,
    'the handler that took the swipe hears all of it, and its momentum',
);
$heard = [];
$quiet = false;
$h->frame();
check(
    !$swipe(50, \MyPHP\UI\InputEvent::PHASE_BEGAN) && $heard === [],
    'the next swipe begins with what is under the pointer: nothing there',
);
$swipe(350, \MyPHP\UI\InputEvent::PHASE_BEGAN);
$swipe(350, \MyPHP\UI\InputEvent::PHASE_CHANGED, -10);
$h->input->push(['scroll', 200.0, 50.0, -10.0, 0.0, false]);
$h->frame();
same(
    ['other 1', 'other 4', 'pager 0'],
    $heard,
    'a wheel\'s notch goes to what is under the pointer, whoever took the swipe before',
);
$heard = [];
$at = 250.0;
$h->frame(); // the pager under where the other is not, the other swipe begins on the pager
$swipe(260, \MyPHP\UI\InputEvent::PHASE_BEGAN);
$leave = true;
$swipe(350, \MyPHP\UI\InputEvent::PHASE_CHANGED, -10);
same(
    ['pager 1', 'pager 4', 'other 4'],
    $heard,
    'what the handler holding the swipe leaves goes to those under the pointer, and to it once',
);
// The view that took a swipe gone when its momentum comes (a panel the swipe shut): the momentum is nobody's, and what
// is under the pointer by then does not scroll with it. The next swipe is its own.
$heard = [];
$leave = false;
$at = 0.0;
$h->frame();
$swipe(50, \MyPHP\UI\InputEvent::PHASE_BEGAN);
$swipe(50, \MyPHP\UI\InputEvent::PHASE_CHANGED, -1);
$swipe(50, \MyPHP\UI\InputEvent::PHASE_ENDED);
$gone = true;
$h->frame();
check($swipe(350, 0, -5, true) && $swipe(350, 0, -3, true), 'the momentum of a swipe whose taker is gone is taken');
same(
    ['pager 1', 'pager 4', 'pager 8'],
    $heard,
    'and heard by nothing else, though the pointer is over another handler by then',
);
$swipe(350, \MyPHP\UI\InputEvent::PHASE_BEGAN);
same('other 1', array_last($heard), 'the next swipe begins with what is under the pointer');

// The Edit menu's Paste, which takes Command+V before the window sees it, runs the window's Cmd+V where no field has the
// focus, and pastes into one that does.
$typed = new TextState('');
$pastes = 0;
$h = new Headless(
    function (Context $c) use ($typed, &$pastes): void {
        $c->input($typed)->width(200)->label('field');
        if ($c->shortcut('v', Key::COMMAND)) {
            $pastes++;
        }
    },
    300,
    100,
);
$h->frame();
$h->input->push(['edit', 'paste']);
$h->frame();
same(1, $pastes, 'the menu\'s Paste, no field focused: the window\'s Cmd+V');
$h->clickLabel('field');
setClip($h, 'hi');
$h->input->push(['edit', 'paste']);
$h->frame();
same(['hi', 1], [$typed->text, $pastes], 'a field focused: pasted into it, the shortcut not run');
