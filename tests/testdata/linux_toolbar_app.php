<?php

declare(strict_types=1);

use MyPHP\{App, Logger, Menu, MenuItem, Window, WindowOptions};
use MyPHP\UI\Content;

require __DIR__ . '/../../src/autoload.php';

// Called on an isolated X11 display. A native grab must not prevent timers from running.
App::whenReady(static function (): void {
    $window = new Window(new WindowOptions(width: 320, height: 200, content: Content::view(fn() => Text('Owner'))));
    App::after(0.1, static function () use ($window): void {
        $gtk = FFI::cdef('void* gtk_grab_get_current(void); void gtk_menu_shell_deactivate(void*);', 'libgtk-3.so.0');
        $make = static fn() => new Menu([new MenuItem('Action')]);
        $returned = false;
        App::later(static function () use ($make, $window, &$returned): void {
            $make()->popupAt($window, 12, 12);
            $returned = true;
        });
        try {
            App::sleep(0.2);
            if (!$returned || $gtk->gtk_grab_get_current() === null) {
                throw new RuntimeException('GTK popup did not return to the UI loop');
            }
            $window->hide();
            App::sleep(0.1);
            if ($gtk->gtk_grab_get_current() !== null) {
                throw new RuntimeException('The hidden owner kept a menu grab');
            }
            $window->show();
            App::sleep(0.1);
            $dismissed = false;
            App::after(0.1, static function () use ($gtk, &$dismissed): void {
                if (($menu = $gtk->gtk_grab_get_current()) !== null) {
                    $gtk->gtk_menu_shell_deactivate($menu);
                    $dismissed = true;
                }
            });
            $make()->popupAt($window, 12, 12);
            if (!$dismissed || $gtk->gtk_grab_get_current() !== null) {
                throw new RuntimeException('A Fiber must resume only after dismissal');
            }
            Logger::info('PASS', 'toolbar');
        } finally {
            App::quit();
        }
    });
});
App::run();
