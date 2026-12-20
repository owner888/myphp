<?php

// A menu item whose shortcut does not repeat (MenuItem::$repeats): only the press chooses it, the key's repeats are
// taken before the menu bar, which does not flash, as Chrome's ⌘Q.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Menu;
use MyPHP\MenuItem;
use MyPHP\Platform\Darwin\Menus;

same(
    [true, false],
    [
        Menu::snapshotItem(new MenuItem('Quit', accelerator: 'CmdOrCtrl+Q'))->repeats,
        Menu::snapshotItem(new MenuItem('Quit', accelerator: 'CmdOrCtrl+Q', repeats: false))->repeats,
    ],
    'an item repeats unless it says not, and its backend is told',
);

[$key, $mask] = Menus::keyEquivalent('CmdOrCtrl+Q');
$once = [7 => [1, $key, $mask]];
same(
    [true, false, false, false, true],
    [
        Menus::takesRepeat($once, true, 'q', Menus::MOD_CMD),
        Menus::takesRepeat($once, false, 'q', Menus::MOD_CMD), // the press itself chooses it
        Menus::takesRepeat($once, true, 'q', Menus::MOD_CMD | Menus::MOD_SHIFT), // another shortcut
        Menus::takesRepeat($once, true, 'w', Menus::MOD_CMD),
        Menus::takesRepeat($once, true, 'Q', Menus::MOD_CMD | (1 << 16)), // Caps Lock and the device bits are not modifiers
    ],
    'macOS takes the repeats of a key that does not repeat, and only those',
);
same(false, Menus::takesRepeat([], true, 'q', Menus::MOD_CMD), 'no such item, every repeat goes on');
