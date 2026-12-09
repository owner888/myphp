<?php
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\Plugins\Chromium\{Profile, ProfileDirectory};

// Chromium's current persistent backend runs on macOS; POSIX lock/symlink
// behavior is also testable headlessly on Linux. Never use an app profile.
if (PHP_OS_FAMILY === 'Windows') { return; }
$base = sys_get_temp_dir() . '/myphp-profile-test-' . bin2hex(random_bytes(8));
mkdir($base, 0700);
$root = $base . '/Chromium';
file_put_contents($base . '/app-settings', 'keep');
$first = ProfileDirectory::open($root);
$named = Profile::newId();
check(Profile::validId($named) && !Profile::validId('../Default'), 'profile IDs are opaque 32-character lowercase hex, not paths');
$first->prepareNamed($named);
check(is_dir($root . '/profile-' . $named), 'named storage is a dedicated direct child of the persistent root');
$linkedId = str_repeat('f', 32);
symlink($base, $root . '/profile-' . $linkedId);
$refused = false;
try { $first->prepareNamed($linkedId); } catch (\RuntimeException) { $refused = true; }
check($refused, 'named profile symlink is refused');
mkdir($root . '/Default');
file_put_contents($root . '/Default/Cookies', 'fixture');
symlink($base . '/app-settings', $root . '/external-file');
symlink($base, $root . '/external-directory');
$second = ProfileDirectory::open($root);
$refused = false;
try { $first->resetAfterShutdown(); } catch (\RuntimeException) { $refused = true; }
check($refused && is_file($root . '/Default/Cookies'), 'active lifetime lock refuses reset and leaves the original profile intact');
$first->close();
$second->resetAfterShutdown();
$second->recordResetResult(true);
$refused = false;
try { ProfileDirectory::open($root); } catch (\RuntimeException) { $refused = true; }
check($refused && !file_exists($root), 'exclusive reset lock prevents recreation before cleanup finishes');
$second->close();
clearstatcache();
check(!file_exists($root) && !file_exists($root . '.reset-retired'), 'reset removes the complete detached profile');
same('keep', file_get_contents($base . '/app-settings'), 'reset never follows file or directory symlinks into application settings');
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
try { $next->resetAfterShutdown(); } catch (\RuntimeException) { $refused = true; }
check($refused && is_dir($root) && is_file($base . '/app-settings'), 'substituted retired symlink refuses reset');
$next->close();
unlink($root . '.reset-retired');
rmdir($root);
symlink($base, $root);
$refused = false;
try { ProfileDirectory::open($root); } catch (\RuntimeException) { $refused = true; }
check($refused, 'symlink profile root is refused before CEF starts');
unlink($root);
unlink($root . '.myphp-lock');
symlink($base . '/app-settings', $root . '.myphp-lock');
$refused = false;
try { ProfileDirectory::open($root); } catch (\RuntimeException) { $refused = true; }
check($refused && file_get_contents($base . '/app-settings') === 'keep', 'substituted lock symlink is refused');
unlink($root . '.myphp-lock');
unlink($base . '/app-settings');
rmdir($base);
