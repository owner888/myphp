<?php

declare(strict_types=1);

namespace MyPHP\Tests;

(static function (): void {
    foreach ([false, true] as $touch) {
        $s = (object) ['show' => false, 'draft' => '', 'saved' => [], 'cancel' => 0];
        $t = new Headless(static fn() => Button('Rename', action: static fn() => $s->show = true)
            ->alert('Rename file', isPresented: $s->show, actions: [
                TextField('Name', $s->draft),
                Button('Save', action: static function () use ($s): void {
                    $s->saved[] = [$s->draft, $s->show];
                }),
                Button('Cancel', role: \ButtonRole::cancel, action: static fn() => $s->cancel++),
            ], message: 'Choose a new name.'), 390, 620);
        $t->rt->touch = $touch;
        $t->rt->nativeDialogs = true;
        $t->frame();
        $t->clickText('Rename');
        $t->frame();
        same(null, $t->rt->dialog, 'a button-only native host must not discard the bound input');
        $field = $t->byLabel('Name');
        check($field !== null && $t->focused() === $field, 'first field receives focus on presentation');
        check($field !== null && $field->w > 0 && $field->y < $t->byText('Save')->y, 'field above buttons');
        $t->type('Café');
        same('Café', $s->draft, 'binding updates while the alert is open');
        $t->enter();
        $t->frame();
        same([['Café', false]], $s->saved, 'Return closes first, then runs the non-cancel action exactly once');
        same(null, $t->byLabel('Name'), 'field removed on dismissal');
        $s->draft = '';
        $t->clickText('Rename');
        $t->frame();
        $t->type('temporary');
        $t->escape();
        $t->frame();
        same([false, 1, 1], [$s->show, $s->cancel, count($s->saved)], 'Escape invokes only cancel');
        $s->draft = '';
        $t->clickText('Rename');
        $t->frame();
        $t->type('report');
        $t->clickText('Save');
        $t->frame();
        same(['report', false], $s->saved[1] ?? null, 'button indices exclude the fields after reopening');
    }
    $s = (object) ['show' => true, 'name' => '', 'secret' => ''];
    $t = new Headless(static fn() => Text('Page')->alert('Sign in', isPresented: $s->show, actions: [
        TextField('Username', $s->name),
        SecureField('Password', $s->secret),
    ]), 400, 500);
    $t->frame();
    $t->type('Ada');
    $t->tab();
    $t->type('abc');
    same(['Ada', 'abc'], [$s->name, $s->secret], 'multiple fields keep their bindings in Tab order');
    check($t->byLabel('Password')->edit->password, 'password stays masked');
    $t->clickText('OK');
    same(false, $s->show, 'a field-only alert retains the implicit OK');

    $s->show = true;
    $t = new Headless(static function (\MyPHP\UI\Context $c) use ($s): void {
        $c->keyboard = 300;
        \MyPHP\UI\Content::render(static fn() => Text('Page')->alert('Contact', isPresented: $s->show, actions: [
            TextField('Phone', $s->name)->keyboardType(\KeyboardType::phonePad),
            Button('Done'),
        ]), $c);
    }, 375, 640);
    $t->rt->touch = true;
    $t->frame();
    $done = $t->byText('Done');
    check($done !== null && $done->y + $done->h < 340, 'keyboard leaves the action row visible');
    same(\KeyboardType::phonePad, $t->input->focus?->traits?->keyboard, 'phone field keeps its keyboard traits');
})();
