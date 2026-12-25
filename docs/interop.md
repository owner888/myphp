# Native Interop (`ffigen` & `jnigen`)

MyPHP apps run across macOS, Windows, Linux, Android and iOS, and reach host
operating system APIs or third-party native libraries directly and
synchronously through `ext-ffi` — with zero asynchronous message-channel
serialization overhead.

Inspired by Flutter 3.50's native interop architecture, MyPHP provides two
built-in code generators in `bin/myphp` so you never have to write `FFI::cdef`
boilerplate, look up Objective-C `objc_msgSend` type letters, or write custom
C JNI glue by hand:

- **`myphp ffigen`**: Parses **C header files (`.h`)** and **Apple Objective-C
  `@interface` headers (macOS & iOS)** to generate type-safe PHP 8.5 wrapper
  classes over `FFI::cdef()` and `MyPHP\Native\ObjC`.
- **`myphp jnigen`**: Inspects **Android SDK classes (`android.jar`)** or any
  **Java / Kotlin `.jar` / `.class`** via `javap` to generate type-safe PHP 8.5
  wrapper classes over `MyPHP\Native\Jni`.

---

## 1. C Header Bindings (`myphp ffigen`)

Given a C header file (e.g. `audio.h`):

```c
#define AUDIO_SAMPLE_RATE 44100

int audio_init(int sample_rate, int channels);
double audio_get_latency(void *handle);
void audio_shutdown(void);
```

Run `myphp ffigen`:

```sh
myphp ffigen -class AudioFfi -namespace App\\Native -lib libaudio.dylib -out src/Native/AudioFfi.php audio.h
```

`myphp ffigen` extracts `#define` constants, `enum` values, `struct`
definitions, and function prototypes into a ready-to-call PHP class with full
IDE autocomplete. On Windows headers (`.h` for `.dll` / Win32 APIs) and Linux system headers
(GLib / GTK / glibc `.so`), it automatically strips `__declspec(dllexport|dllimport)`,
`WINAPI`, `__stdcall`, SAL annotations (`_In_`, `_Out_opt_`),
`__attribute__((...))`, `GDK_AVAILABLE_IN_*`, `GLIB_AVAILABLE_IN_*`, `G_GNUC_*`,
and `__THROW`, and injects standard Win32 (`HWND`, `HANDLE`, `DWORD`, `LPCWSTR`,
`HRESULT`) and Linux GLib/GTK (`gboolean`, `gint`, `guint`, `gchar`, `gpointer`,
`GtkWidget`) typedefs.

---

### Packaging an app library

Use `myphp ffigen -class Probe -lib probe -out Probe.php probe.h` with a **bare stem** and a small C ABI header. Regenerate existing wrappers to get phone resolution. Paths below are relative to `myphp.json`; choose the actual target architecture. Supply only the binaries your project needs, once, without listing them again in `resources`.

| Target | Input for `probe` | How PHP loads it |
|---|---|---|
| macOS | `resources/darwin-arm64/libprobe.dylib` | Signed bundle resources |
| Windows | `resources/windows-amd64/probe.dll` | App directory beside the launcher |
| Linux | `resources/linux-arm64/libprobe.so` | Installed app directory |
| Android | `android/jniLibs/arm64-v8a/libprobe.so` | `libprobe.so` through the Android linker, not a PHP asset |
| iOS device / simulator | `ios/lib/iphoneos/libprobe.a` / `ios/lib/iphonesimulator/libprobe.a` | `myphp_ext_*` symbols in the linked executable |

On desktop, bundle any non-system dependencies for the same target and configure their loader paths at link time. For a universal Mac, provide matching arm64 and amd64 inputs. On Android, use the NDK and 16 KB aligned ELF load segments. The packager rejects incompatible ARM64 inputs and conflicts with the runtime. A matching filename alone does not guarantee OS or ABI compatibility. On iOS, build separately for each SDK; both can be ARM64. See [iOS native code](ios.md). Repackage after changing native code; hot reload only replaces PHP.

**Go is optional.** Build one cgo library outside the app tree (`CGO_ENABLED=1`, `go build -buildmode=c-shared`, or `-buildmode=c-archive` for iOS) with the target compiler and SDK. Copy the binary, not Go's generated header, to the location above. Expose a small C header such as `typedef int (*probe_callback)(int value); int myphp_ext_probe(int value, probe_callback callback);`. The [test library](https://github.com/owner888/myphp/tree/main/tests/testdata/ffi-go) uses a C entry point: call Go, then invoke PHP on the original thread after Go returns. Keep the module loaded for the life of the process (the Windows probe pins its own DLL); releasing an FFI handle does not stop Go workers. Do not combine several copies of the Go runtime in one process.

Call PHP only on the app thread while the PHP request is active. Keep callbacks alive until native code has finished with them. Never let a PHP exception cross the C boundary. For work on another thread or goroutine, queue plain results in native code and drain them on the app loop; do not pass PHP closures to workers.

---

## 2. Apple Objective-C & Framework Bindings (`myphp ffigen -objc`)

To call an iOS or macOS Objective-C class (such as `AVAudioSession`,
`MTLTextureDescriptor`, or `UIDevice`), pass `-objc <ClassName>` and
`-framework <FrameworkName>`:

```sh
myphp ffigen -objc AVAudioSession -framework AVFAudio -out src/Native/AVAudioSession.php AVAudioSession.h
```

The generated PHP class automatically:
- Calls `ObjC::boot(['AVFAudio'])`;
- Maps Objective-C types (`instancetype`, `NSString*`, `BOOL`, `NSInteger`,
  `NSUInteger`, `CGFloat`, `NSRect`, `CGPoint`, `CGSize`) to `ObjC::msg('ret:args', ...)`
  register-safe ARM64 signatures;
- Converts PHP `string` arguments to `NSString*` (`ObjC::str()`) and converts
  returned `NSString*` pointers back to PHP `string` (`ObjC::phpStr()`).

---

## 3. Android Java / Kotlin Bindings (`myphp jnigen` & `MyPHP\Native\Jni`)

On Android, `MyPHP\Native\Jni` provides direct synchronous JNI access from PHP
over `ext-ffi` (`FindClass`, `GetMethodID`, `NewObjectA`, `Call*MethodA`).

To generate a type-safe PHP wrapper for any Android SDK class or third-party
`.jar`:

```sh
# Generate a PHP wrapper for android.os.BatteryManager from the Android SDK
myphp jnigen -out src/Native/BatteryManager.php android.os.BatteryManager

# Or from a custom .jar library
myphp jnigen -cp libs/my-sdk.jar -out src/Native/MySdk.php com.example.sdk.MySdk
```

Call the generated class directly from PHP on Android:

<!-- no-test -->
```php
use App\Native\Android\BatteryManager;

$bm = new BatteryManager($serviceHandle);
$charging = $bm->isCharging(); // bool, synchronous JNI call
$bm->release();               // release JNI global reference when done
```

---

## 4. Config-Driven Batch Generation (`myphp.json` + `myphp generate`)

You can also declare `ffigen` and `jnigen` targets in `myphp.json` so
`myphp generate` and `myphp dev` keep them up to date automatically:

```json
{
  "name": "MyApp",
  "ffigen": [
    {
      "header": "ios/UIDevice.h",
      "objc": "UIDevice",
      "framework": "UIKit",
      "namespace": "App\\Native",
      "out": "src/Native/UIDevice.php"
    }
  ],
  "jnigen": [
    {
      "class": "android.os.BatteryManager",
      "namespace": "App\\Native",
      "out": "src/Native/BatteryManager.php"
    }
  ]
}
```