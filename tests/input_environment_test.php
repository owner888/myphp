<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\UI\{Context, Node};
use MyPHP\UI\Declarative\{Env, View};

$probe = new class extends View {
    public array $hovers = [];
    public array $positions = [];
    public int $clicks = 0;
    public ?Env $env = null;

    protected function build(Context $c, Env $env): ?Node
    {
        $this->env = $env;
        return Button('Action', action: fn() => $this->clicks++)
            ->onHover(fn(bool $inside) => $this->hovers[] = $inside)
            ->onContinuousHover(fn($phase) => $this->positions[] = $phase->location !== null)
            ->render($c, $env);
    }
};
$h = new Headless(fn() => $probe, 800, 600);
$h->rt->touch = true;
$h->rt->touchMode = true;
$h->frame();
[$x, $y] = $h->middle($h->byLabel('Action'));
$h->hover($x, $y);
$h->click($x, $y);
same(1, $probe->clicks, 'a finger can still activate the control');
same([], $probe->hovers, 'a finger is not a hovering pointer');
same([], $probe->positions, 'touch coordinates do not enter continuous hover');
check($probe->env->supportsTouch && !$probe->env->pointerActive, 'touch window without a pointer');
$h->rt->touchMode = false;
$h->hover($x, $y);
check($probe->env->supportsTouch && $probe->env->pointerActive, 'touch and a pointer can coexist');
$h->hover($x, $y);
$h->rt->touchMode = true;
$h->frame(2);
same([true, false], $probe->hovers, 'changing modality ends hover once without motion');
same([true, false], $probe->positions, 'continuous hover shares the same transition');
$desktop = new Headless(fn() => $probe, 800, 600);
$desktop->frame();
$desktop->hover($x, $y);
check(!$probe->env->supportsTouch && $probe->env->pointerActive, 'a second window owns its input environment');
check($probe->env->prefersAuxiliaryWindow(), 'a desktop utility can have its own window');
$h->rt->touchMode = false;
$h->w = 1300;
$h->hover($x, $y);
check(!$probe->env->prefersAuxiliaryWindow(), 'a pointer in a wide tablet scene keeps sheet presentation');
$h->w = 375;
$h->frame();
check(!$probe->env->prefersAuxiliaryWindow(), 'a compact scene keeps sheet presentation');
$desktop->frame();
$desktop->input->mouseInside = false;
$desktop->frame();
check(!$probe->env->pointerActive, 'leaving a window is not a hardware disconnection test');
