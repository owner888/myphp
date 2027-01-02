# Android build and distribution

MyPHP renders its native UI to an Android `SurfaceView` through EGL and OpenGL ES. It does not use a WebView for the app interface unless you explicitly embed one or choose an HTML-only window.

## Run and package an app

Use `myphp devices` to see the available devices and emulators. During development, use `myphp run -d android`. For a standalone APK, run `myphp build -platform android/arm64`.

For Google Play, build an Android App Bundle:

```sh
myphp build -platform android/arm64 -format aab -channel play
```

The command writes `<out>/<name>.aab`; the default output directory is `dist/`. The Play channel removes `REQUEST_INSTALL_PACKAGES` and turns off the updater's APK installation path. Use a release upload key, not the default debug key. Set `ANDROID_KEYSTORE_PATH`, `ANDROID_KEYSTORE_PASS`, `ANDROID_KEY_ALIAS`, and `ANDROID_KEY_PASS` through your environment or build secret store.

The Android runtime ships for `arm64-v8a` only. It does not support Android devices limited to 32-bit ARM. MyPHP builds with the Android SDK tools, without requiring Gradle; `bundletool validate` can separately validate the resulting AAB.

## Touch scrolling

Once a touch drag is recognized as scrolling, the ongoing touches do not simulate mouse hover. This lets unchanged rows keep their existing layout and hit records without changing gesture thresholds, displacement, or control dragging. No app flag is required. Compare ordinary APKs on the device; see [Android system frame traces](cli.md#android-system-frame-traces) to inspect a development package.

On Android, the renderer can use a bounded GPU clear for the first visible opaque, pixel-aligned rectangular background. If rounding the window size in points makes the fill larger than the render target, the clear stops at the target edges. A smaller fill leaves uncovered edge pixels intact. Masks, rounded corners, transparency and backdrop effects keep their normal drawing path. No view changes are needed. Rebuild the APK so the GLES bridge and framework ship together.

On GPUs with `GL_EXT_color_buffer_float`, repeated pixel-aligned outer box shadows can reuse a full-resolution, single-channel float mask. The page is allocated on demand (up to 16 MiB per renderer). Each draw still applies its own color, opacity, cutout and clip. Unsupported devices and ineligible shapes draw normally. There is no application setting.

The box edges must align with device pixels, but the three-sigma margin may be fractional. Only the mask allocation rounds outward; do not change the shadow radius for a particular screen density. For fully covered backgrounds, the renderer compares the snapped fill and clip in the same precision as the draw buffer. A visible strip as narrow as one pixel must remain visible.

Fills, text, images and boxes are drawn by small GPU programs; glass, materials and custom shaders use the full one. The picture is the same. The first frames of a drag, when the GPU is still at its resting clock, take less of it. If a driver cannot compile a small program, the log says so once and the full program draws instead.

A frame equal to the one on screen is neither drawn nor swapped, as when a finger goes down and nothing looks pressed yet. What waits for the frame still runs. Do not count swaps to prove that a view was built.

When touch scrolling hands off to inertia, unchanged lazy descriptions can survive the last finger movement and the first momentum delta. Android estimates release velocity from recent, continuous touch samples. If it batches a short flick into a few moves, MyPHP uses the historical points in them too; they do not move the list a second time. Slowing down before lifting can stop the list without a long coast. Faster swipes travel farther, with a finite deceleration curve sampled at the display's actual frame times. The renderer reserves the next tick before drawing a continuing fling.

A drag or a fling moves a list by whole device pixels and carries the remainder to the next step, so that its edges and text move in the same frame. The distance is unchanged.

A retained row that moved is drawn again as it was. Text, images, backgrounds, shadows and rounded clips qualify. Glass, custom shaders, turned or scaled parts and native views are painted in each frame. No modifier is needed.

A touch on a moving list stops the fling without opening the row under the finger. Keep dragging to reverse, or tap again to activate the row. While the finger holds the list still, Android can refill the offscreen margin gradually and reuse unchanged row structure for hit testing. A lift beyond the drag threshold can start a scroll even when no intermediate move was delivered. During a pan the active virtual list keeps prepared rows and can postpone building additional offscreen rows. Do not depend on an exact prefetch count.

**Rebuild the Android APK with the matching launcher.** Frame callbacks now carry nanoseconds, not integer milliseconds. Updating only PHP files on an older launcher is not supported. No new PHP runtime is required.

## Cold-start splash

Android 12+ uses the system splash with the launcher's foreground
(`resources/icon_foreground.png`, otherwise `resources/icon.png` or the
built-in artwork). To match your first screen, set an opaque background
in `myphp.json`, then rebuild the APK or AAB:

```json
{
  "android": {
    "iconBackground": "#E0E7FF",
    "splashBackground": "#153657"
  }
}
```

The splash and window share `android.splashBackground`. If omitted,
MyPHP uses an opaque hex `android.iconBackground`, otherwise white.
The native window waits for the first successful EGL swap, not a fixed
delay. A visible HTML-only main WebView does not require EGL. Returning
to the same Activity does not rearm the splash.

After five seconds without a frame, the UI loop releases the splash
and covers the empty surface with the same color until a frame arrives.
This cannot interrupt a blocked main thread or shorten startup. Defer
nonessential work rather than blocking the first frame.

## Start-up time

An installed package keeps what PHP compiled: the bytecode of the files that
ran and the code of the shaders. It is in the app's code cache folder, which
Android empties when the app or the system is updated. The first start after
that compiles everything again; later ones load it. Nothing needs to be set.
An app of 360 PHP files keeps 19 MB. What the compiler warns of is logged at
that first start only.

The JIT counts from the first line which code runs often and begins to compile
it once the first frame is shown, or after three seconds in an app that draws
none. So the first frame does not wait for the JIT.

To measure a start, install an ordinary package (`myphp run` installs one that
compiles every time), open it once, leave it for a few seconds and then read
`TotalTime` of several cold starts:

```sh
adb shell am start -S -W -n com.example.myapp/com.owner888.myphp.MyphpActivity
```

Rebuild the APK to get this: it needs the launcher and the PHP runtime of the
same MyPHP version.

## Light and dark

System dialogs, sheets and the icons of the status and navigation bars are
light or dark as the app's theme is, also one fixed with `App::setTheme()`
while the phone is in the other mode. Their colors stay the system's.
Rebuild the APK with the matching launcher.

## Native audio output

Android uses AAudio through FFI for the shared PHP audio mixer. Synthesized PCM, WAV and Ogg Vorbis sounds use the regular `MyPHP\Audio` API without additional permissions or a Java/Swift helper. The app loop feeds 48 kHz stereo floats with nonblocking writes. `examples/piano` demonstrates the output and a compact octave selector. For system MP3/AAC and video playback use [AVPlayer](ui/video.md). Capture uses AAudio input or MediaRecorder; declare `RECORD_AUDIO` only in apps that need it. See [Audio](audio.md).

## Embedded web views

Android supports `Window::newWebView()` in a native window and `WebView($view)` in its declarative content. Create and load the page from `App::whenReady()`; native page operations and changed placements run in order on the main Looper thread's native stack. Embedded views are rectangular system overlays clipped to the visible native layout rectangle without resizing the browser viewport. The activity pauses and resumes all of its WebViews, including embedded pages. A focused, visible browser receives hardware keys through Android's normal dispatch; touching the native surface returns focus to PHP. Native popovers over them are not supported yet.

### HTML-only main window

`new Window(new WindowOptions(html: $html))` or `new Window(new WindowOptions(url: $httpsURL))` now shows one system WebView in the activity's safe area without an EGL render surface. Android manages WebView keyboard input, history Back, and layout changes when the keyboard appears. See `examples/html-window` for a standalone HTML/CSS/JavaScript example. This mode does **not** expose native PHP IPC to web content; the JavaScript interface and local file/content access are disabled before the first load. Inline HTML and HTTP(S) URLs are supported; bundled frontend/file URLs, native bridge/preload scripts, PHP page navigation events and evaluation callbacks are not implemented for this mode yet.

## Keeping the display awake

Call `App::setIdleTimerDisabled(true)` in `App::whenReady()` for games or benchmarks, and set it to false when no longer needed. The Android window's `FLAG_KEEP_SCREEN_ON` applies while visible; no extra permission or global power setting is needed. See [Power](native.md#power).

## Main Looper

The Activity hosts one PHP request on the main Looper. Input, socket readiness and the next timer deadline wake it; drawing uses the same `Choreographer` as Android touch input. A batched move can reserve the animation phase of the current refresh. Input is processed before drawing, multiple requests share one callback, and a move below the drag threshold alone does not trigger a draw. This does not guarantee same-refresh display: GPU work and composition still follow. Framework JNI calls from a Fiber must switch back to the main stack. Use `MyPHP\Native\Jni::onMain($fn)` for a batch of raw JNI calls that must return a value or throw back into the task. For a short fire-and-forget call use `App::later()`. `Jni::ffi()` rejects direct access in a Fiber. Never invoke Java on a Fiber stack. A failed text JNI call is not a blank glyph: the renderer logs it, abandons that frame and requests one retry at the next refresh.

## System fonts and color emoji

`Image(systemName:)` maps `calendar`, `circle`, `exclamationmark` and `camera` to bundled Material Symbols. Use `circle.fill` or `camera.fill` for the filled variants.

Use `Text('中文')->bold()` or `Markdown('普通 **粗体** 😀')` without bundling a font.
Android chooses fallback fonts per glyph. MyPHP keeps those choices when
rasterizing, uses the requested weight on variable fonts, and asks Android
to synthesize bold when the selected static face lacks a heavier weight.
Color fonts use the image atlas rather than a tinted text mask. Available
glyphs and emoji designs depend on the device's system fonts.

Rebuild existing Android apps for the updated launcher and PHP text bridge;
hot reload alone cannot update either the Java classes or JNI signatures.

## Diagnose native text stack overflow

If a package logs `StackOverflowError` or fails to draw newly displayed text,
build the same app twice and reproduce the same steps on a stock device:

```sh
MYPHP_ANDROID_STACK_PROBE=1 myphp build -platform android/arm64 -o /tmp/myphp-stack-jit .
MYPHP_ANDROID_STACK_PROBE=1 MYPHP_ANDROID_JIT=0 myphp build -platform android/arm64 -o /tmp/myphp-stack-nojit .
```

Use `-debug` on both builds to compare debuggable packages. In the `MyPHP`
logcat tag, look for `Stack probe:` and any Java exception that follows. The
probe reads the existing UI thread stack bounds without changing its size.
It reports new minimum `remaining_bytes` at sampled boundaries and before
text shaping or rasterization, tagged with `build`, `toast`, `layout`,
`paint` or `other`; exceptions are always sampled. The number is the
distance to the native stack's low address at that sample, not free Java
stack (ART has its own reserve), peak stack usage, PHP heap or RSS.
`outside_pthread_stack=1` is a different result: the call was not on that
pthread's normal stack, as can happen when a PHP Fiber is active. The probe
logs no text or memory addresses. Omit the flag for normal packages.

## Back, Home, and quit

On Android, Back is offered to the keyboard, presented UI and current navigation
history first. In an HTML-only main window, Back follows the WebView history.
At the root, Back moves the task to the background like Home. The same PHP session
resumes if Android has kept the process alive. An explicit `App::quit()` still
ends the PHP session and process, so opening the app again starts a fresh session.

## PHP JIT (ARM64)

Tracing JIT is enabled by default for Android ARM64 (debug and release).
To disable it for a build or development run:

```sh
MYPHP_ANDROID_JIT=0 myphp build -platform android/arm64
MYPHP_ANDROID_JIT=0 myphp run -d android
```

The default runtime uses `build/android-jit` and the separate
`myphp-runtime-android-jit-arm64-php-<version>.tar.gz` prebuilt archive
(or the `MYPHP_PHONE_BUILD` / Composer cache equivalent). PHP 8.5.12 has a
[prebuilt JIT archive](https://github.com/owner888/myphp/releases/tag/runtime-php-8.5.12)
that `myphp build` downloads automatically if there is no cached runtime.
Other versions build from source if there is no published archive. The
non-JIT `android` runtime and its archive remain separate. The launcher requests a 64 MiB
JIT buffer before PHP Embed starts. Once the first frame is shown the app logs
`Android JIT status:` with the actual JIT status and a small calculation check.
Inspect the log on a stock Android device, including `jit.enabled`, `jit.on`,
and `sum` (expected 70000). To exercise a hot PHP file, include
`scripts/probe-opcache.php` in a test app and run it from the entry script.
Check FFI, Fiber, UI and lifecycle behavior on the actual release as well.
Use different output directories for the two APKs.
PCRE JIT and the iOS build remain unchanged. Both Android variants set
`opcache.file_update_protection=0`: APK assets are extracted before Embed
starts, and its long-lived request would otherwise exclude fresh scripts
from OPcache for the entire session. Timestamp validation remains enabled.

The `examples/jit-benchmark` app measures the same eight workloads in both
runtimes (integer, floating point, arrays, objects, fibers, FFI calls and
callbacks, and synthetic UI layout). Build from the framework checkout:

```sh
MYPHP_ANDROID_JIT=0 php bin/myphp build -platform android/arm64 -debug -o dist-stable examples/jit-benchmark
MYPHP_ANDROID_JIT=1 php bin/myphp build -platform android/arm64 -debug -o dist-jit examples/jit-benchmark
```

Install each APK in turn on the same device, with a fresh app process,
tap Run Benchmark, and collect `Android JIT benchmark` log lines. Each
case has two warm-up rounds and five measured rounds (median/min/max),
with checked results. The report includes `script_cached` and JIT buffer
space before and after running the actual PHP file; JIT initialization
alone does not prove that application code was compiled. Layout timing
does not include GPU rendering or OS text shaping. Both debug and release variants
have passed the benchmark on Android 12 with SELinux Enforcing. The asset
metadata reader uses buffered UTF-8 reads below API 33 to support Android 12;
newer systems retain `InputStream.readAllBytes()`.

Start Monitor (30s) repeats the same benchmark every 30 seconds after each completed run. Each `Android JIT monitor` JSON log records elapsed time, total median runtime, PHP heap/allocator/peak bytes, GC counters, OPcache memory and cached scripts, and JIT buffer status (null when unavailable). Stop Monitor cancels future samples. Only the latest report is retained by the benchmark; each monitor sample includes all eight timing rows in one log entry (rather than logging them again separately). Logger keeps its normal bounded log history, which contributes to PHP heap. Collect the logs externally for a time series. This measures PHP workloads, not FPS or process RSS.

For keyboard input, printable key releases do not commit text again after
an IME commit. Hardware arrow keys forwarded by the IME move the caret via
the same text navigation commands used by the desktop text systems.
Return from either hardware or the soft keyboard honors `onKeyPress` and
single-line `onSubmit`; hardware modifier flags support Shift+Return and
Shift+arrow selection. Query display-dependent `Device::type()` / `Device::isDesktop()`
inside `App::whenReady()`, as `examples/game3d` does for its virtual pad.

## Verify the release

- Google Play requires 16 KB page-size support for applicable submissions targeting Android 15 and later. Check both ELF load-segment alignment and the packaging of the native libraries; check any separately bundled native dependencies too. See the [Android page-size guide](https://developer.android.com/guide/practices/page-sizes) for the current requirements and verification tools.
- Test on a stock Android device or a `user` emulator image with SELinux enforcing. A permissive image can hide an OPcache lock failure that prevents the app from starting on stock devices. See [What a stock phone refuses](architecture.md#what-a-stock-phone-refuses-v1-203).
- Ship your PHP app and its runtime together. A release build packs the PHP sources into the installation bundle; this is not a reason to download executable updates outside Google Play. Consult the [Google Play policy](https://support.google.com/googleplay/android-developer/answer/9888379) before adding any runtime code-loading or update mechanism.

For additional build options and output formats, see [Building and distributing](distribution.md) and [the CLI](cli.md).
