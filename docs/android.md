# Android build and distribution

MyPHP renders its native UI to an Android `SurfaceView` through EGL and OpenGL ES. It does not use a WebView for the app interface unless you explicitly embed one.

## Run and package an app

Use `myphp devices` to see the available devices and emulators. During development, use `myphp run -d android`. For a standalone APK, run `myphp build -platform android/arm64`.

For Google Play, build an Android App Bundle:

```sh
myphp build -platform android/arm64 -format aab -channel play
```

The command writes `<out>/<name>.aab`; the default output directory is `dist/`. The Play channel removes `REQUEST_INSTALL_PACKAGES` and turns off the updater's APK installation path. Use a release upload key, not the default debug key. Set `ANDROID_KEYSTORE_PATH`, `ANDROID_KEYSTORE_PASS`, `ANDROID_KEY_ALIAS`, and `ANDROID_KEY_PASS` through your environment or build secret store.

The Android runtime ships for `arm64-v8a` only. It does not support Android devices limited to 32-bit ARM. MyPHP builds with the Android SDK tools, without requiring Gradle; `bundletool validate` can separately validate the resulting AAB.

## Experimental PHP JIT (ARM64)

JIT is off by default. To build a local test APK with Tracing JIT:

```sh
MYPHP_ANDROID_JIT=1 myphp build -platform android/arm64 -debug -o dist-jit
```

The first build compiles a separate Android runtime under `build/android-jit`
(or the `MYPHP_PHONE_BUILD` / Composer cache equivalent); it never downloads
or replaces the stable `android` runtime. The launcher requests a 64 MiB
JIT buffer before PHP Embed starts and logs `Android JIT status:` with the
actual OPcache/JIT status and a small calculation check. Inspect the log
on a stock Android device, including `jit.enabled`, `jit.on`, and `sum`
(expected 3500000). To exercise a hot PHP file, include
`scripts/probe-opcache.php` in a test app and run it from the entry script.
Check FFI, Fiber, UI and lifecycle behavior as well. Do not distribute the
experimental APK as a production release. Omit `MYPHP_ANDROID_JIT` to build
with the stable runtime; use different output directories for the two APKs.
PCRE JIT and the iOS build remain unchanged.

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
does not include GPU rendering or OS text shaping.

## Verify the release

- Google Play requires 16 KB page-size support for applicable submissions targeting Android 15 and later. Check both ELF load-segment alignment and the packaging of the native libraries; check any separately bundled native dependencies too. See the [Android page-size guide](https://developer.android.com/guide/practices/page-sizes) for the current requirements and verification tools.
- Test on a stock Android device or a `user` emulator image with SELinux enforcing. A permissive image can hide an OPcache lock failure that prevents the app from starting on stock devices. See [What a stock phone refuses](architecture.md#what-a-stock-phone-refuses-v1-203).
- Ship your PHP app and its runtime together. A release build packs the PHP sources into the installation bundle; this is not a reason to download executable updates outside Google Play. Consult the [Google Play policy](https://support.google.com/googleplay/android-developer/answer/9888379) before adding any runtime code-loading or update mechanism.

For additional build options and output formats, see [Building and distributing](distribution.md) and [the CLI](cli.md).
