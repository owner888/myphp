# iOS Platform Support — MyPHP

Native iOS/iPadOS GPU UI support via Metal and CoreText, powered by an embedded static PHP 8.5 runtime and `ext-ffi`.

## Architecture

- **Toolchain & Runtime**:
  - `libffi.a`, `libssl.a`, `libcrypto.a`, `libcurl.a`, and `libxml2.a` cross-compiled for `arm64-apple-ios16.0` (device and simulator).
  - Embedded static `libphp.a` (PHP 8.5) with `ext-ffi`, `opcache`, `mbstring`, `zlib`, `curl`, `openssl`, `dom`, `xml`, targeting iOS SDK.
  - Native iOS launcher (`src/Platform/iOS/launcher/main.m`) initializes PHP embed SAPI on a dedicated background thread and drives full-screen `UIWindow`.
- **GPU Rendering**:
  - Full reuse of Metal rendering pipeline (`MyPHP\Native\Metal`) and CoreText font shaping engine (`MyPHP\Native\CoreText`).
- **Platform Layer (`src/Platform/iOS/`)**:
  - `Backend`: iOS event loop and service dispatch.
  - `Window`: Full-screen single window constraint.
  - `Clipboard`: Integrated with `UIPasteboard`.
  - `Dialogs`: System alerts via `UIAlertController`.
  - `Shell`: External URL handling via `UIApplication.sharedApplication`.
  - `Power`: Screen wake lock via `idleTimerDisabled`.
  - `Theme`: System dark/light mode via `UITraitCollection`.
  - `Screen`: Display metrics via `UIScreen.mainScreen`.

## OPcache and JIT

Both iOS device and simulator runtimes are built with OPcache (`--enable-opcache`) but without PHP tracing JIT (`--disable-opcache-jit`) or PCRE JIT. The launcher places OPcache's lock in the app's own `TMPDIR`, not `/tmp`. A compiled-in extension does not prove that it is active or that PHP scripts have entered its cache.

Use `myphp run -d ios examples/jit-benchmark` on a stock iPhone/iPad, tap Run Benchmark, and inspect `opcache_loaded`, `opcache`, `script_cached`, `jit` and the `ini` fields in the benchmark status log. These distinguish extension availability, actual script caching, timestamp/file-update protection, and JIT status. Repeat after an app restart; simulator measurements are not evidence of device behavior. The iOS production runtime deliberately does not require dynamically generated executable code permissions; do not use development-only JIT permissions as a distribution assumption.

## Building

```bash
# Package an iOS release application (.app and .ipa): compiles all PHP into the executable's __TEXT,__const segment (zero .php source files in the bundle)
myphp build -platform ios/arm64 examples/counter-native
```

## Running in Simulator or Device

```bash
# Build, install, launch and stream logs on iOS Simulator or physical iPhone/iPad
myphp run -d ios examples/counter-native
```

An iPhone needs the app signed with your Apple Development certificate and a provisioning profile, which `myphp` finds as Xcode's automatic signing does (`ios` in `myphp.json`, `configuration.md`; how, `mobile.md`).
