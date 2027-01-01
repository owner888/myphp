<?php

// Real User32 windows without a swap chain; the desktop fixture exercises D3D separately.
declare(strict_types=1);

use MyPHP\Logger;
use MyPHP\Native\Mem;
use MyPHP\Platform\Windows\{Dialogs, OwnedSheet, Win32};

require __DIR__ . '/../../src/autoload.php';

function verifySheet(bool $ok, string $step): void
{
    if (!$ok) {
        throw new RuntimeException($step);
    }
    Logger::info($step, 'sheets');
}

Logger::setLevel(Logger::INFO);
Logger::console(true);
$u = Win32::user32();
$f = Dialogs::formFfi();
$u->SetProcessDpiAwarenessContext(-4);
Win32::registerClass('SheetOwner');
$make = static fn(int $x) => Win32::createWindow('SheetOwner', 'Document', 0xcf0000, 0, static fn() => null,
    $x, 40, 580, 400);
$owner = $make(40);
$other = $make(640);
$u->ShowWindow($other, 4); // The first ShowWindow may use STARTF_USESHOWWINDOW.
$u->ShowWindow($owner, 5);
verifySheet(($u->GetWindowLongPtrW($owner, -16) & 0x10000000) !== 0, 'Owner has WS_VISIBLE');
$f->SetActiveWindow($owner);
$field = $u->CreateWindowExW(0, Win32::wide('EDIT'), Win32::wide('Title'), 0x50000000, 0, 0, 240, 30,
    $owner, null, Win32::instance(), null);
$u->SetFocus($field);
$token = new stdClass();
$weak = WeakReference::create($token);
$handler = static function (int $msg) use ($token): ?int {
    return $msg === Win32::WM_DESTROY ? 0 : null;
};
$child = Win32::createWindow('SheetOwner', 'Edit', 0xc80000, 0, $handler, 0, 0, 520, 380, $owner);
unset($handler, $token);
$sheet = new OwnedSheet($owner, $child);
$sheet->fit(320, 180);
verifySheet($sheet->present() && !$f->IsWindowEnabled($owner) && $f->IsWindowEnabled($other),
    'Only the owner disabled');
verifySheet(Mem::addr($f->GetActiveWindow()) === Mem::addr($child), 'Owned window active');
$blocked = new OwnedSheet($owner, $child);
verifySheet(!$blocked->present(), 'Already disabled owner rejected');
$blocked->end();
verifySheet(!$f->IsWindowEnabled($owner), 'No unearned enable');
$r = $u->new('RECT');
foreach ([320, 420, 280] as $width) {
    $sheet->fit($width, 180);
    $u->GetClientRect($child, FFI::addr($r));
    $scale = $u->GetDpiForWindow($owner) / 96;
    verifySheet($r->right === (int) round($width * $scale) && $r->bottom === (int) round(180 * $scale),
        "Client $width x 180 pt");
}
$sheet->end();
verifySheet((bool) $f->IsWindowEnabled($owner), 'Enabled before destroy');
$u->DestroyWindow($child);
verifySheet(Mem::addr($f->GetActiveWindow()) === Mem::addr($owner) && Mem::addr($u->GetFocus()) === Mem::addr($field),
    'Restored edit focus');
verifySheet($weak->get() === null, 'Consumed WM_DESTROY released route');
$f->SetActiveWindow($other);
$child = Win32::createWindow('SheetOwner', 'Background', 0xc80000, 0, static fn() => null, 0, 0, 320, 180, $owner);
$sheet = new OwnedSheet($owner, $child);
verifySheet($sheet->present() && Mem::addr($f->GetActiveWindow()) === Mem::addr($other), 'Background stays inactive');
$sheet->end();
$u->DestroyWindow($child);
verifySheet(Mem::addr($f->GetActiveWindow()) === Mem::addr($other), 'No focus theft on withdrawal');
$u->DestroyWindow($other);
$u->DestroyWindow($owner);
Logger::info('PASS', 'sheets');
