# iOS Platform Support — MyPHP

Native iOS/iPadOS GPU UI support via Metal and CoreText, powered by an embedded static PHP 8.5 runtime and `ext-ffi`.

## Architecture

- **Toolchain & Runtime**:
  - `libffi.a`, `libssl.a`, `libcrypto.a`, `libcurl.a`, and `libxml2.a` cross-compiled for `arm64-apple-ios16.0` (device and simulator).
  - Embedded static `libphp.a` (PHP 8.5) with `ext-ffi`, `opcache`, `mbstring`, `zlib`, `curl`, `openssl`, `dom`, `xml`, targeting iOS SDK.
  - Native iOS launcher (`src/Platform/iOS/launcher/main.m`) initializes one PHP Embed request on the UIKit main thread. A requested frame unpauses `CADisplayLink` for one refresh. Main-queue events, socket readiness and one-shot deadlines resume PHP without a polling thread.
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

OPcache is enabled by default on iOS and iPadOS. Its lock lives in the app's own `TMPDIR`, not `/tmp`. The launcher sets `opcache.file_update_protection=0` so PHP files written at startup can enter the cache during MyPHP's single long-lived Embed request. Timestamp validation stays on, and hot reload invalidates the edited view script explicitly.

Both device and simulator runtimes build without PHP tracing JIT (`--disable-opcache-jit`) or PCRE JIT. Ordinary iOS apps cannot rely on permission to execute dynamically generated machine code; see [Apple Platform Security](https://support.apple.com/guide/security/security-of-runtime-process-sec15bfe098e/web). The macOS Hardened Runtime entitlement and running with a debugger are not a supported iOS distribution path for this feature.

Use `myphp run -d ios examples/jit-benchmark` on a stock iPhone/iPad, tap Run Benchmark, and inspect `opcache_loaded`, `opcache`, `script_cached`, `jit` and the `ini` fields in the benchmark status log. Repeat after an app restart. Simulator results do not qualify the device or the release package.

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
