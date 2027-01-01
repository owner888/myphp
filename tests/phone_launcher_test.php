<?php

declare(strict_types=1);

namespace MyPHP\Tests;

use MyPHP\{App, Window};
use MyPHP\Platform\Android\{Page, Window as AndroidWindow};
use MyPHP\UI\Content;

// These cross-language contracts are checked headlessly; the Activity and ART paths need the device checks.
$root = dirname(__DIR__);
$android = (string) file_get_contents("$root/src/Platform/Android/launcher/myphp_launcher.c");
$ios = (string) file_get_contents("$root/src/Platform/iOS/launcher/main.m");
$activity = (string) file_get_contents("$root/bin/template/android/src/com/owner888/myphp/MyphpActivity.java");
foreach (['Android' => $android, 'iOS' => $ios] as $platform => $launcher) {
    $backend = (string) file_get_contents("$root/src/Platform/$platform/Backend.php");
    $dialogs = (string) file_get_contents("$root/src/Platform/$platform/Dialogs.php");
    $host = (string) file_get_contents("$root/src/Platform/$platform/Window.php");
    preg_match('/public function close\(\): void\s*\{(.*?)^    \}/ms', $host, $close);
    $body = $close[1] ?? '';
    $retired = $platform === 'Android'
        ? preg_match('/if \(\$this->owner === null\) \{\s*\$this->sheet\?->dismiss\(\);\s*self::\$instance = null;'
            . '\s*\} else \{\s*\$this->destroySurface\(\);\s*\}/', $body)
        : str_contains($body, 'unset(self::$instances[$this->scene]);');
    check(
        $retired && str_contains($body, '$this->cancelLongPress();')
        && preg_match('/\$this->frame = null;\s*\$this->w->closed\(\);/', $body)
        && !str_contains($body, '::quit('),
        "$platform: closing a native-only window retires the right host and acknowledges quit without recursion",
    );
    check(
        !str_contains($launcher, 'pthread_create')
        && !str_contains($launcher, 'pthread_detach')
        && str_contains($launcher, 'phone_started()')
        && str_contains($backend, 'PhoneHost::start(')
        && !str_contains($backend, 'while ($this->running)')
        && !str_contains($backend, 'usleep('),
        "$platform: one Embed request, no worker or polling loop",
    );
    check(
        !str_contains($dialogs, '->step(') && str_contains($dialogs, 'RunLoop::await('),
        "$platform: dialog waits suspend, not reenter",
    );
}
$decoder = (string) file_get_contents("$root/src/Platform/Android/launcher/image_decoder.c");
check(!str_contains($decoder, 'pthread_create') && str_contains($decoder, 'submit_decode(job)'), 'Android: no thread per image');
check(str_contains($android, 'ALooper_forThread()') && !str_contains($android, 'ALooper_pollOnce')
    && !str_contains($android, 'AChoreographer')
    && str_contains($activity, 'Choreographer.getInstance().postFrameCallback(frameCallback);'),
    'Android: use the existing Looper and the same Choreographer as ViewRoot input');
check(str_contains($activity, 'if (action == MotionEvent.ACTION_MOVE) postFrame();')
    && str_contains($activity, 'private static native void nativeFrame(long frameTimeNanos);')
    && str_contains($android, 'MyphpActivity_nativeFrame(JNIEnv *env, jclass clazz, jlong frameTimeNanos)')
    && str_contains($android, 'ui_turn(frameTimeNanos, -1);'),
    'Android: MOVE reserves an animation callback and VSYNC passes through in nanoseconds');
$window = (string) file_get_contents("$root/src/Platform/Android/Window.php");
$fling = strpos($window, 'if ($this->fling !== null &&');
$reserve = strpos($window, "Jni::callStatic('com/owner888/myphp/MyphpActivity', 'postFrame', '()V');");
$buildList = strpos($window, '$list = $this->gl->nextList();');
check($fling !== false && $reserve !== false && $buildList !== false && $fling < $reserve && $reserve < $buildList
    && str_contains($activity, 'if (framePosted) return;'),
    'Android: continuing inertia reserves the next tick before rendering; the normal request coalesces with it');
check(str_contains($android, 'GetStaticMethodID(env, clazz, "postFrame", "()V")')
    && preg_match('/phone_turn\(frame_ns, socket_fd\);\s+if \(g_post_frame && !phone_busy && !atomic_load.*?CallStaticVoidMethod\(env, g_activity_class, g_mid_post_frame\)/s', $android) === 1,
    'Android: a request surviving the turn is posted from the main stack after PHP returns');
check(!str_contains($ios, 'dispatch_sync(dispatch_get_main_queue()') && str_contains($ios, 'link.paused = YES;')
    && str_contains($ios, 'phone_turn((int64_t)(link.timestamp'), 'iOS: no sync to self and display link sleeps after a frame');
check(str_contains($android, 'if (g_activity_class) {') && substr_count($android, 'start_php();') === 1,
    'Android: Activity re-creation reuses the live request');
check(str_contains($android, 'if (!jpix)') && str_contains($android, '"reading rasterizeGlyph pixels") ? -1'),
    'Android: JNI failure differs from a glyph without ink');

$build = (string) file_get_contents("$root/scripts/build-android-launcher.sh");
check(
    str_contains($build, '-DMYPHP_ANDROID_STACK_PROBE="${MYPHP_ANDROID_STACK_PROBE:-0}"')
    && str_contains($android, "#if MYPHP_ANDROID_STACK_PROBE\n    stack_probe_init();")
    && str_contains($android, 'here < stack_low || here >= stack_high'),
    'Android: the optional launcher probe measures against actual pthread bounds',
);

$ffi = (string) file_get_contents("$root/src/Native/Android.php");
$nativeWindow = (string) file_get_contents("$root/src/Platform/Android/Window.php");
check(
    str_contains($activity, 'mMainWebView.canGoBack()') && str_contains($activity, 'mMainWebView.goBack()'),
    'Android: the main WebView uses its history before sending Back to PHP',
);

// Exercise both root routes up to the queued native call, without loading Android FFI.
$window = new \ReflectionClass(Window::class)->newInstanceWithoutConstructor();
$host = new \ReflectionClass(AndroidWindow::class)->newInstanceWithoutConstructor();
new \ReflectionProperty(Window::class, 'native')->setValue($window, $host);
$untaken = new \ReflectionMethod(Window::class, 'backUntaken');
$stage = new \ReflectionProperty(Window::class, 'backStage');
$later = new \ReflectionProperty(\MyPHP\RunLoop::class, 'later');
$savedLater = $later->getValue();
$queued = [static fn() => null]; // already signaled
$later->setValue(null, $queued);
try {
    $untaken->invoke($window);
    same($queued, $later->getValue(), 'a mouse Back at the root does not background the task');
    $stage->setValue($window, 2);
    $untaken->invoke($window);
    same(0, $stage->getValue($window), 'Android: an unhandled system Back resets the chain');
    same('backgroundTask', new \ReflectionFunction($later->getValue()[1])->getName(), 'native root Back does not quit');

    $later->setValue(null, $queued);
    $page = new \ReflectionClass(Page::class)->newInstanceWithoutConstructor();
    new \ReflectionProperty(AndroidWindow::class, 'mainPage')->setValue($host, $page);
    $host->onBack();
    same(
        'backgroundTask',
        new \ReflectionFunction($later->getValue()[1])->getName(),
        'WebView root Back does not quit',
    );
} finally {
    $later->setValue(null, $savedLater);
}
check(
    str_contains($nativeWindow, 'Android::ffi()->myphp_move_task_to_back();')
    && str_contains($ffi, 'void myphp_move_task_to_back(void);')
    && str_contains($android, 'GetStaticMethodID(env, clazz, "backgroundTask", "()V")')
    && str_contains($activity, 'public static void backgroundTask()')
    && str_contains($activity, 'activity.moveTaskToBack(true);'),
    'Android: root Back has a complete PHP → C → Java background bridge',
);
check(
    str_contains(
        $android,
        "atomic_store(&g_php_stopping, 1);\n    JNIEnv *env = get_jni_env();\n    php_embed_shutdown();\n    finish_php_process(env);",
    )
    && str_contains($android, 'if (atomic_load(&g_php_stopping)) return;')
    && preg_match(
        '/public static void finishActivity\(\).*?finishAndRemoveTask\(\);.*?finally.*?killProcess\(/s',
        $activity,
    ) === 1,
    'Android: Embed shutdown blocks another init, then the UI thread removes the task and ends the process',
);

check(
    preg_match(
        '/get_jni_env\(void\).*?EG\(current_fiber_context\) != EG\(main_fiber_context\).*?return NULL;.*?->GetEnv/s',
        $android,
    ) === 1,
    'Android: raw FFI rejects the wrong stack before calling ART',
);

foreach (['shapeText' => 'NewString', 'rasterizeGlyph' => 'NewIntArray'] as $method => $allocation) {
    check(
        preg_match(
            '/clear_jni_exception\(env, "pending before '
            . $method
            . '"\);\s+[^\n]+->'
            . $allocation
            . '\(env, [^\n]+\);\s+if \(clear_jni_exception/',
            $android,
        ) === 1
        && str_contains($android, 'if (clear_jni_exception(env, "in ' . $method . '")'),
        "Android: $method checks JNI exceptions at entry, after allocation and after the Java call",
    );
}
check(
    str_contains($android, "->ExceptionDescribe(env);\n    (*env)->ExceptionClear(env);"),
    'Android: JNI exceptions leave diagnostics before being cleared',
);

$fixture = __DIR__ . '/fixtures/android-stack-probe';
require_once "$fixture/src/ProbeState.php";
$state = new \ProbeState();
$view = Content::file("$fixture/view.php", $state)->view;
$probe = new Headless(
    static function (\MyPHP\UI\Context $c) use ($view): void {
        $view($c);
        $c->toasts();
    },
    390,
    600,
);
$probe->frame();
check($probe->byText('中文 中文  ! ข  😀') !== null, 'Android probe renders a mixed-script row');
$probe->clickText('192');
$probe->frame();
same(192, $state->depth, 'stack fixture: deepest case renders');
$probe->clickText('Show fresh text');
$probe->frame();
same(1, $state->sample, 'stack fixture: one tap switches to new text');
check($probe->byText('深层文字 丁 #1') !== null, 'stack fixture: changed leaf text renders at depth 192');
check($probe->byText('新提示 倁 #1') !== null, 'stack fixture: a new toast appears outside the deep subtree');
