<?php

declare(strict_types=1);

namespace MyPHP\Tests;

(static function (): void {
    $s = (object) ['count' => 0];
    foreach ([false, true] as $context) {
        $t = new Headless(static fn() => VStack()(static function () use ($context, $s) {
            $item = Button('One', action: static function () use ($s): void { $s->count++; });
            return $context ? Text('Open')->contextMenu($item) : Menu('T', label: Text('Open'))($item);
        }), 240, 150);
        $t->frame(5);
        $at = $t->middle($t->byText('Open'));
        $context ? $t->rightClick(...$at) : $t->click(...$at);
        $name = $context ? 'contextMenu' : 'Menu';
        same(['One'], $t->menuLabels(), "$name alone in a retained view opens");
        check($t->chooseMenuItem('One'), "$name offers its action");
        $t->frame(3);
        same($context ? 2 : 1, $s->count, "$name handles selection once");
    }
})();
