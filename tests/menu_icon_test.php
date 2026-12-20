<?php

// Icons on menu items (the reference implementation's menu_icon_test.go, 6a95d8f): a PNG image
// made into an icon once, shared by the items showing the same image, set
// and taken away; anything else refused; on macOS, the NSMenuItem's image,
// fit to 16 points, a template one tinted.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\{Menu, MenuIcon, MenuItem};

/** A PNG of $w × $h pixels of one color, made by hand. */
function tinyPng(int $w, int $h, int $rgba = 0xff0000ff): string
{
    $chunk = fn(string $type, string $data) => (
        pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data))
    );
    $row = "\0" . str_repeat(pack('N', $rgba), $w);
    return (
        "\x89PNG\r\n\x1a\n"
        . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 6, 0, 0, 0))
        . $chunk('IDAT', gzcompress(str_repeat($row, $h)))
        . $chunk('IEND', '')
    );
}

$png = tinyPng(32, 24);
$a = MenuIcon::of($png);
check($a === MenuIcon::of($png), 'the same image: one icon');
check($a !== MenuIcon::of($png, true), 'a template of it another');
check($a !== MenuIcon::of(tinyPng(32, 24, 0x00ff00ff)), 'another image another');
$threw = false;
try {
    MenuIcon::of('GIF89a not a png');
} catch (\InvalidArgumentException) {
    $threw = true;
}
check($threw, 'what is no PNG is refused');
$it = new MenuItem('Open', icon: $a);
same($a, $it->icon, 'an item shows it');
$it->setIcon(null);
same(null, $it->icon, 'and no longer');
if (PHP_OS_FAMILY === 'Darwin') {
    \MyPHP\Native\ObjC::boot(['Foundation', 'AppKit']);
    $flag = new MenuItem('Flag', icon: $a);
    $tmpl = new MenuItem('Template', icon: MenuIcon::of($png, true));
    $menu = new Menu([$flag, $tmpl, new MenuItem('Plain')]);
    $menus = \MyPHP\App::backend()->menus();
    $ns = $menus->build($menu->snapshot(), 'Test', $menus->newOwner());
    $native = fn(int $i) => \MyPHP\Native\ObjC::msg('p:l', $ns, 'itemAtIndex:', $i);
    $img = \MyPHP\Native\ObjC::msg('p:', $native(0), 'image');
    check($img !== null, 'on macOS, the item\'s image');
    $size = \MyPHP\Native\ObjC::msg('z:', $img, 'size');
    same([16.0, 12.0], [$size->w, $size->h], 'fit to 16 points, its aspect kept');
    check(
        !\MyPHP\Native\ObjC::msg('b:', $img, 'isTemplate')
        && \MyPHP\Native\ObjC::msg('b:', \MyPHP\Native\ObjC::msg('p:', $native(1), 'image'), 'isTemplate'),
        'a template image tinted',
    );
    if (\MyPHP\Native\ObjC::msg(
        'b:p',
        $native(0),
        'respondsToSelector:',
        \MyPHP\Native\ObjC::sel('preferredImageVisibility'),
    )) {
        same(
            [1, 0],
            [
                \MyPHP\Native\ObjC::msg('l:', $native(0), 'preferredImageVisibility'),
                \MyPHP\Native\ObjC::msg('l:', $native(2), 'preferredImageVisibility'),
            ],
            'on macOS 27+, an item with an icon asks to show it (Visible = 1), one without stays Automatic (0)',
        );
    }
    $flag->setIcon(null);
    \MyPHP\App::backend()->updateMenuItem(Menu::snapshotItem($flag, false)); // as setIcon has it once the app runs
    same(null, \MyPHP\Native\ObjC::msg('p:', $native(0), 'image'), 'taken away');
    if (\MyPHP\Native\ObjC::msg(
        'b:p',
        $native(0),
        'respondsToSelector:',
        \MyPHP\Native\ObjC::sel('preferredImageVisibility'),
    )) {
        same(
            0,
            \MyPHP\Native\ObjC::msg('l:', $native(0), 'preferredImageVisibility'),
            'and returns to Automatic (0) when the icon is removed',
        );
    }
}
