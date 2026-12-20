<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Plugins\Chromium\NamedProfileResetResult;
use MyPHP\Plugins\Chromium\Profile;
use MyPHP\Plugins\Chromium\ProfileDirectory;

// Chromium's current persistent backend runs on macOS; POSIX lock/symlink
// behavior is also testable headlessly on Linux. Never use an app profile.
if (PHP_OS_FAMILY === 'Windows') {
    return;
}
$base = sys_get_temp_dir() . '/myphp-profile-test-' . bin2hex(random_bytes(8));
mkdir($base, 0700);
$root = $base . '/Chromium';
file_put_contents($base . '/app-settings', 'keep');
$first = ProfileDirectory::open($root);
$named = Profile::newId();
check(
    Profile::validId($named) && !Profile::validId('../Default'),
    'profile IDs are opaque 32-character lowercase hex, not paths',
);
$first->prepareNamed($named);
check(is_dir($root . '/profile-' . $named), 'named storage is a dedicated direct child of the persistent root');
$linkedId = str_repeat('f', 32);
symlink($base, $root . '/profile-' . $linkedId);
$refused = false;
try {
    $first->prepareNamed($linkedId);
} catch (\RuntimeException) {
    $refused = true;
}
check($refused, 'named profile symlink is refused');
mkdir($root . '/Default');
file_put_contents($root . '/Default/Cookies', 'fixture');
symlink($base . '/app-settings', $root . '/external-file');
symlink($base, $root . '/external-directory');
$second = ProfileDirectory::open($root);
$refused = false;
try {
    $first->resetAfterShutdown();
} catch (\RuntimeException) {
    $refused = true;
}
check(
    $refused && is_file($root . '/Default/Cookies'),
    'active lifetime lock refuses reset and leaves the original profile intact',
);
$first->close();
$second->resetAfterShutdown();
$second->recordResetResult(true);
$refused = false;
try {
    ProfileDirectory::open($root);
} catch (\RuntimeException) {
    $refused = true;
}
check($refused && !file_exists($root), 'exclusive reset lock prevents recreation before cleanup finishes');
$second->close();
clearstatcache();
check(!file_exists($root) && !file_exists($root . '.reset-retired'), 'reset removes the complete detached profile');
same(
    'keep',
    file_get_contents($base . '/app-settings'),
    'reset never follows file or directory symlinks into application settings',
);
$next = ProfileDirectory::open($root);
same(true, $next->takeResetResult(), 'next launch consumes completed reset result');
same(null, $next->takeResetResult(), 'completion is one-shot');
same(['.', '..'], scandir($root), 'new profile directory is empty');
$next->recordResetResult(false);
same(false, $next->takeResetResult(), 'failed reset is not reported as complete');
// Simulate interruption after rename: an existing retired directory is
// reported incomplete and only another explicit reset removes it.
mkdir($root . '.reset-retired');
file_put_contents($root . '.reset-retired/fixture', 'retired');
same(false, $next->takeResetResult(), 'interrupted retirement is not a successful reset');
$next->resetAfterShutdown();
check(!file_exists($root . '.reset-retired'), 'explicit retry removes the reserved retired tree as well');
$next->close();
$next = ProfileDirectory::open($root);
symlink($base, $root . '.reset-retired');
$refused = false;
try {
    $next->resetAfterShutdown();
} catch (\RuntimeException) {
    $refused = true;
}
check($refused && is_dir($root) && is_file($base . '/app-settings'), 'substituted retired symlink refuses reset');
$next->close();
unlink($root . '.reset-retired');
rmdir($root);
symlink($base, $root);
$refused = false;
try {
    ProfileDirectory::open($root);
} catch (\RuntimeException) {
    $refused = true;
}
check($refused, 'symlink profile root is refused before CEF starts');
unlink($root);
unlink($root . '.myphp-lock');
symlink($base . '/app-settings', $root . '.myphp-lock');
$refused = false;
try {
    ProfileDirectory::open($root);
} catch (\RuntimeException) {
    $refused = true;
}
check($refused && file_get_contents($base . '/app-settings') === 'keep', 'substituted lock symlink is refused');
unlink($root . '.myphp-lock');
// Named operations must never retire the whole engine root or another ID.
$owner = ProfileDirectory::open($root);
$a = Profile::newId();
$b = Profile::newId();
$owner->prepareNamed($a);
$owner->prepareNamed($b);
$pathA = $root . '/profile-' . $a;
$pathB = $root . '/profile-' . $b;
file_put_contents($pathA . '/storage', 'a');
file_put_contents($pathB . '/storage', 'b');
mkdir($root . '/Default');
file_put_contents($root . '/Default/storage', 'default');
$request = new NamedProfileResetResult($a, Profile::newId(), false, false);
$other = ProfileDirectory::open($root);
$refused = false;
try {
    $owner->resetNamedAfterShutdown($request);
} catch (\RuntimeException) {
    $refused = true;
}
check(
    $refused && is_file($pathA . '/storage') && $owner->namedResetResult() === null,
    'competing lock prevents named reset before any mutation',
);
$owner->close();
$other->resetNamedAfterShutdown($request);
$other->close();
$owner = ProfileDirectory::open($root);
clearstatcache();
check(!file_exists($pathA) && is_dir($root) && !file_exists($pathA . '.reset-retired'), 'only named target is removed');
same(
    ['b', 'default'],
    [file_get_contents($pathB . '/storage'), file_get_contents($root . '/Default/storage')],
    'Default and other named store untouched',
);
$result = $owner->namedResetResult();
check(
    $result !== null && $result->completed && !$result->deleteIdentity && $result->id === $a,
    'successful named reset result retains identity',
);
same($result->token, $owner->namedResetResult()?->token, 'result persists until acknowledgement');
$refused = false;
try {
    $owner->ackNamedResetResult(Profile::newId());
} catch (\RuntimeException) {
    $refused = true;
}
check($refused && $owner->namedResetResult() !== null, 'wrong result token cannot acknowledge another operation');
$owner->ackNamedResetResult($result->token);
same(null, $owner->namedResetResult(), 'matching acknowledgement removes outcome');
$owner->prepareNamed($a);
check(is_dir($pathA) && !is_file($pathA . '/storage'), 'reset named identity reopens empty');
$delete = new NamedProfileResetResult($a, Profile::newId(), true, false);
$owner->resetNamedAfterShutdown($delete);
$owner->close();
$owner = ProfileDirectory::open($root);
$result = $owner->namedResetResult();
check($result?->completed && $result->deleteIdentity, 'delete outcome distinguishes metadata removal');
$refused = false;
try {
    $owner->prepareNamed($a);
} catch (\RuntimeException) {
    $refused = true;
}
check($refused && !is_dir($pathA), 'deleted identity cannot recreate disk store before catalog ack');
mkdir($pathA);
file_put_contents($pathA . '/reappeared', 'fixture');
check(
    !$owner->namedResetResult()->completed,
    'a stale success with reappearing storage is downgraded before catalog deletion',
);
$owner->ackNamedResetResult($result->token);
$owner->prepareNamed($a);
rename($pathA, $pathA . '.reset-retired');
$failedRequest = new NamedProfileResetResult($a, Profile::newId(), true, false);
$owner->recordNamedResetResult($failedRequest);
check(!$owner->namedResetResult()->completed, 'interrupted deletion result never authorizes catalog removal');
$owner->ackNamedResetResult($failedRequest->token);
$refused = false;
try {
    $owner->prepareNamed($a);
} catch (\RuntimeException) {
    $refused = true;
}
check($refused, 'retired named data blocks reopening until explicit retry');
$owner->resetNamedAfterShutdown($failedRequest);
$owner->ackNamedResetResult($failedRequest->token);
check(!file_exists($pathA . '.reset-retired'), 'retry cleans retired named root');
symlink($base, $pathA);
$refused = false;
try {
    $owner->resetNamedAfterShutdown($failedRequest);
} catch (\RuntimeException) {
    $refused = true;
}
check(
    $refused && !$owner->namedResetResult()->completed && is_file($base . '/app-settings'),
    'named symlink refusal records incomplete outcome without following link',
);
$owner->ackNamedResetResult($failedRequest->token);
unlink($pathA);
$unused = new NamedProfileResetResult(Profile::newId(), Profile::newId(), true, false);
$owner->resetNamedAfterShutdown($unused);
check(
    $owner->namedResetResult()->completed && is_dir($pathB),
    'unused named identity can be deleted without touching other profiles',
);
$owner->ackNamedResetResult($unused->token);
$owner->resetAfterShutdown();
$owner->close();
unlink($root . '.myphp-lock');
unlink($base . '/app-settings');
rmdir($base);
