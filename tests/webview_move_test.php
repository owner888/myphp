<?php

// WebView::moveTo: a web view and its page go to another window as they are, as a browser moves a tab's page between
// its windows: the new window holds and places it, the old one no longer does, the page and the calls from it are the
// new window's, and the window's frame is asked again on both sides. It refuses a window showing a page or closing,
// a web view whose window is closing, and one destroyed, leaving everything as it was.
declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\CallContext;
use MyPHP\Page;
use MyPHP\Platform;
use MyPHP\WebView;
use MyPHP\Window;

/** A class implementing $interface whose methods record their calls in $log and return what $returns gives for their name. */
$fake = static function (string $interface, array &$log, array $returns = []): object {
    static $made = [];
    $name = 'MoveFake' . md5($interface);
    if (!isset($made[$name])) {
        $made[$name] = true;
        $methods = '';
        foreach (new \ReflectionClass($interface)->getMethods() as $m) {
            // Untyped parameters take what the interface's do (contravariance); the return types stay as declared.
            $params = implode(', ', array_map(
                static fn(\ReflectionParameter $p): string => (
                    ($p->isPassedByReference() ? '&' : '')
                    . ($p->isVariadic() ? '...' : '')
                    . '$'
                    . $p->getName()
                    . ($p->isOptional() && !$p->isVariadic() ? ' = null' : '')
                ),
                $m->getParameters(),
            ));
            $type = $m->getReturnType();
            $ret = $type === null
                ? ''
                : ': '
                . preg_replace_callback(
                    '/[A-Za-z_][A-Za-z0-9_\\\\]*/',
                    static fn(array $x): string => in_array(
                        strtolower($x[0]),
                        [
                            'void',
                            'never',
                            'null',
                            'mixed',
                            'bool',
                            'int',
                            'float',
                            'string',
                            'array',
                            'object',
                            'callable',
                            'iterable',
                            'false',
                            'true',
                            'static',
                            'self',
                        ],
                        true,
                    )
                            ? $x[0]
                            : '\\' . ltrim($x[0], '\\'),
                    (string) $type,
                );
            $body =
                '$this->log[] = ['
                . var_export($m->getName(), true)
                . ', func_get_args()];'
                . (
                    (string) $type === 'void' || (string) $type === 'never'
                        ? ''
                        : ' return ($this->returns['
                        . var_export($m->getName(), true)
                        . '] ?? fn() => null)(...func_get_args());'
                );
            $methods .=
                ($m->isStatic() ? 'public static function ' : 'public function ')
                . $m->getName()
                . "($params)$ret { "
                . ($m->isStatic() ? '' : $body)
                . " }\n";
        }
        eval('namespace '
            . __NAMESPACE__
            . "; final class $name implements \\$interface { public array \$log; public array \$returns; $methods }");
    }
    $class = __NAMESPACE__ . '\\' . $name;
    $o = new \ReflectionClass($class)->newInstanceWithoutConstructor();
    $o->log = &$log;
    $o->returns = $returns;
    return $o;
};
$set = static function (object $o, array $props): void {
    foreach ($props as $k => $v) {
        new \ReflectionProperty($o, $k)->setValue($o, $v);
    }
};
$window = static function (int $id, array &$log, bool $nativeUI = true) use ($fake, $set): Window {
    $w = new \ReflectionClass(Window::class)->newInstanceWithoutConstructor();
    $set($w, [
        'native' => $fake(Platform\Window::class, $log),
        'id' => $id,
        'page' => null,
        'runtime' => $nativeUI ? new \ReflectionClass(\MyPHP\UI\Runtime::class)->newInstanceWithoutConstructor() : null,
    ]);
    return $w;
};
$made = static function (Window $in, array &$nativeLog, array &$pageLog, bool $bridge = true) use (
    $fake,
    $set,
): WebView {
    $v = new \ReflectionClass(WebView::class)->newInstanceWithoutConstructor();
    $p = new \ReflectionClass(Page::class)->newInstanceWithoutConstructor();
    $set($p, [
        'window' => $in,
        'webView' => $v,
        'web' => $fake(Platform\Page::class, $pageLog),
        'bridgeEnabled' => $bridge,
    ]);
    $set($v, ['host' => $in, 'page' => $p, 'native' => $fake(Platform\WebView::class, $nativeLog)]);
    $in->holdWebView($v);
    return $v;
};
$names = static fn(array $log) => array_column($log, 0);

$aLog = $bLog = $viewLog = $pageLog = [];
$a = $window(1, $aLog);
$b = $window(2, $bLog);
$v = $made($a, $viewLog, $pageLog);
$calls = new CallContext($a, $v->page());
$aLog = $bLog = [];
$v->moveTo($b);
same(
    [['moveTo', [new \ReflectionProperty($b, 'native')->getValue($b)]]],
    $viewLog,
    'the native web view moves into the new window\'s native one',
);
check($v->window() === $b && $v->page()->window() === $b, 'the web view and its page are the new window\'s');
same([[], [$v]], [$a->webViewList(), $b->webViewList()], 'the new window holds it, the old one no longer does');
check($calls->window() === $b, 'the calls from the page are the new window\'s');
same(
    [['evaluate', ['window.myphp&&(window.myphp.windowId=2)']]],
    $pageLog,
    'the page\'s window.myphp.windowId follows it',
);
check(
    in_array('requestFrame', $names($aLog), true) && in_array('requestFrame', $names($bLog), true),
    'both windows draw a frame again: one places it, the other stops',
);
check(
    !in_array('close', $names($viewLog), true) && !in_array('loadURL', $names($pageLog), true),
    'the page goes on as it was: not closed, not loaded again',
);

$viewLog = $pageLog = [];
$v->moveTo($b);
same([[], []], [$viewLog, $pageLog], 'moved to its own window, nothing happens');

$pLog = [];
$pageWindow = $window(3, $pLog, false);
$caught = null;
try {
    $v->moveTo($pageWindow);
} catch (\RuntimeException $e) {
    $caught = $e->getMessage();
}
check($caught !== null && str_contains($caught, 'native UI'), 'a window showing a page takes no web view');
check($v->window() === $b && $b->webViewList() === [$v] && $viewLog === [], 'and the web view stays where it was');

$cLog = [];
$closing = $window(4, $cLog);
$set($closing, ['deferredChromiumClose' => true]);
$caught = null;
try {
    $v->moveTo($closing);
} catch (\RuntimeException $e) {
    $caught = $e->getMessage();
}
check($caught !== null && $v->window() === $b, 'nor a closing window');
$set($b, ['deferredChromiumClose' => true]);
$caught = null;
try {
    $v->moveTo($a);
} catch (\RuntimeException $e) {
    $caught = $e->getMessage();
}
check(
    $caught !== null
    && str_contains($caught, 'move it before the window closes')
    && $v->window() === $b
    && $viewLog === [],
    'a web view whose window is closing stays to close with it',
);
$set($b, ['deferredChromiumClose' => false]);

$set($v, ['destroyed' => true]);
$caught = null;
try {
    $v->moveTo($a);
} catch (\RuntimeException $e) {
    $caught = $e->getMessage();
}
check($caught !== null && str_contains($caught, 'destroyed'), 'a destroyed web view does not move');

// A page without the bridge (a Chromium tab's) is told nothing.
$dLog = $eLog = $wLog = $qLog = [];
$d = $window(5, $dLog);
$e = $window(6, $eLog);
$w = $made($d, $wLog, $qLog, bridge: false);
$w->moveTo($e);
same([], $qLog, 'a page without the bridge runs no script');
check($w->page()->window() === $e, 'but is the new window\'s');
