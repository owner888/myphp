# MyPHP native architecture

MyPHP is a cross-platform native application framework and GPU-accelerated 2D/3D engine for PHP 8.4+ (PHP 8.5 recommended). Its public UI API uses SwiftUI-style declarative views, modifiers and automatic state observation. PHP applications run in a native application host, with direct access to system graphics, text engines and operating system services through standard FFI and, on Android, JNI. No custom PHP C extension or browser engine is required for native UI.

[View the native architecture diagram](https://myphp.ai/myphp/assets/myphp-native-architecture.svg).

## Architecture layers

- **Application:** PHP code owns business logic, state, navigation, persistence, networking and integration with system services.
- **Declarative UI:** `VStack`, `HStack`, `NavigationStack`, `NavigationSplitView`, `TabView`, `ListView`, `Form`, `Canvas`, `SpriteView` and `SceneView` compose the interface. View modifiers describe appearance, layout, interaction and animation.
- **UI engine:** the PHP framework builds and measures view trees, resolves input, shapes and lays out text, and records graphics into a display list. This engine draws the UI rather than using an HTML or DOM representation.
- **Platform backends:** native graphics APIs, window management, system input and services are implemented behind platform interfaces. A PHP app uses the same public APIs across platforms.
- **System integration:** native windows, menus, dialogs, clipboard, notifications, accessibility, file access and other available system services are exposed to PHP. Native controls and effects retain their platform appearance where the system draws them.

## Native graphics and platform backends

| Platform | GPU API | System interface | Text engine |
|---|---|---|---|
| macOS | Metal | AppKit | CoreText |
| iOS / iPadOS | Metal | UIKit | CoreText |
| Windows | Direct3D 11 | Win32 | DirectWrite |
| Linux | OpenGL 3.3 | GTK 3 | Pango |
| Android | OpenGL ES 3.0 | Android SDK / EGL | TextRunShaper |

The five platform backends share the framework's layout, state, interaction and rendering model. Desktop layouts follow macOS layout conventions, tablets adapt to iPadOS conventions, and phones use touch-friendly navigation, safe areas and controls.

For platform-specific setup, see [Windows](windows.md), [Android](android.md), [iOS](ios.md) and [mobile UI](mobile.md).

## Why ext-ffi and not an extension

PHP implements the framework and application-facing APIs. `ext-ffi` calls the C ABI of native libraries; Objective-C runtime bindings provide access to Apple frameworks, while the Android JNI bridge exposes Java platform APIs. Small native platform launchers provide the runtime host and lifecycle entry points. They are part of the framework, not application-specific native code that every developer must write.

This design lets the framework use the operating system's windowing, graphics, typography and media infrastructure, without requiring a custom PHP extension. The [binding generators](bindings.md) are available when an app needs additional C, Objective-C or Android JNI interfaces. See [native integration](native.md).

## Declarative UI and automatic observation

Views describe the UI for the current application state. Ordinary PHP objects can be observed automatically, without inheriting a framework base class or manually refreshing a control. Closure children retain independent subtrees, and `State<T>` and property hooks can provide more precise tracking when needed.

The public interface is declarative. `Context` is an internal intermediate representation used by the layout and paint engine; applications reach it through `Representable` when integrating a custom engine-level view. Stable `id()` values keep scroll positions, focus and animation state attached to dynamic content.

See [SwiftUI-style APIs](swiftui.md), [views and observation](ui/views.md), and [layout](ui/layout.md).

## Immediate-mode GPU rendering

The renderer runs on demand. On a frame, PHP builds the required view tree, computes layout, records positions for input and generates a display list. Platform GPU backends draw the resulting geometry, text and images using shaders. Text shaping uses native text APIs, while glyph and image atlases allow the renderer to reuse rasterized content. Effects that sample what is behind a view use a separate backdrop pass.

The framework avoids unnecessary work through cached text and images, retained subtrees, virtualized lists and tables, and on-demand frame scheduling. A virtualized list builds only the visible rows and a nearby buffer, rather than constructing a view for every record. The hot rendering path uses preallocated FFI buffers and PHP's copy-on-write values to reduce per-frame allocations.

See [rendering](ui/rendering.md), [performance](ui/performance.md) and [benchmarks](https://myphp.ai/benchmarks) for the measurement methodology and actual headless results.

## 2D and 3D graphics

`Canvas` provides custom drawing, `SpriteView` hosts 2D games, and `SceneView` embeds a hardware-rendered 3D scene inside the same declarative UI. The 3D engine provides meshes, cameras, lights, materials, instancing, shadows and animation. Native graphics backends implement the corresponding GPU rendering passes on all five platforms.

See [drawing](ui/drawing.md), [2D games](plugins/game.md) and [3D scenes](ui/scene3d.md).

## Event loop, input and system services

The native application lifecycle and event loop drive frame requests, pointer and touch input, keyboard focus and text composition. PHP application callbacks are scheduled on the application's event loop; Fibers allow asynchronous operations without blocking UI updates. System dialogs, menus and other native services use the corresponding platform backend.

The five platforms share one scheduler, not another event loop. A backlog
of timers or deferred tasks is split across turns, without preempting
individual callbacks. The PHP HTTP transport uses the same scheduling
interface on all five platforms. Socket readiness comes from the main
dispatch queue on macOS and iOS, GLib sources on Linux, Winsock messages
on Windows and the main Looper on Android. See [App](app.md#one-thread)
for the compatibility cases.

The OS dispatches input and owns the display clock. MyPHP queues tasks, suspends Fibers for native replies and arms only the earliest delayed callback. Each window has at most one delayed frame request; an intervening frame or window close cancels it. Native presentation stays with the platform.

On Android and iOS the system main thread owns a single long-lived Embed request. Notifications and one-shot deadlines deliver nonblocking turns; only requested `AChoreographer` / `CADisplayLink` refreshes present frames. A Fiber can suspend a task, not the UI loop. Native decoders may use system-managed workers; they do not enter PHP.

See [app lifecycle](app.md), [input](ui/input.md), [text input](ui/text-input.md), and [menus](menus.md).

## Data, networking and media

The framework includes cross-platform HTTP, WebSocket, files, audio and media APIs. SwiftData-style persistence (`ModelContainer`, `ModelContext`, `Query`, `#[Model]`) uses SQLite and provides model identity, change tracking and transactions. Applications can use native media capabilities through the PHP API without making platform-specific media code part of every app.

See [data](data.md), [audio](audio.md), [video](ui/video.md) and [WebSocket](plugins/websocket.md).

## Optional WebView

A native MyPHP interface does not require HTML, CSS, JavaScript, Electron or Chromium. If an app needs web content, it can embed the operating system's WebView within the native hierarchy. The system WebView remains the default; a separately enabled Chromium engine is an experimental restricted macOS arm64 preview, not a required dependency or a production browser runtime.

See [WebView](ui/web-view.md).

## Packaging and distribution

The `myphp` CLI creates, runs, tests and builds projects using the same workflow. Deployable applications include a PHP runtime appropriate to their platform, together with application code, resources and required native libraries. Native packaging produces macOS `.app`/`.dmg`, Windows standalone applications and installers, Linux packages, Android APK/AAB and iOS IPA, subject to platform toolchain and signing requirements.

See [CLI](cli.md), [configuration](configuration.md) and [distribution](distribution.md).

## What a stock phone refuses (v1.203)

Mobile validation must include stock devices, since a permissive custom Android ROM or an iOS Simulator may hide restrictions enforced on a user's device.

- Android's enforcing SELinux policy can reject OPcache locks on anonymous shared-memory files. The bundled runtime and launcher use an app-private writable lock location. Verify on an enforcing `user` image or physical device.
- iOS uses its own application container and writable temporary directory, not a desktop `/tmp` or home directory layout. Declare required permission usage descriptions in the app configuration.
- iOS does not support arbitrary subprocess launching; installing downloaded native code on a phone is subject to platform signing and distribution requirements.
- The Android PHP runtime is 64-bit. Android TV is not a supported UI target because directional focus navigation is not implemented.

See [Android](android.md), [iOS](ios.md) and [mobile UI](mobile.md) for the current platform requirements and testing workflow.

## Version-matched agent API knowledge

The bundled `myphp-app` skill includes generated API references matched to the framework version. The generator reflects real SDK declarations, and CI checks the generated signatures and runnable usage examples. Use the bundled references rather than assuming that every SwiftUI API has a PHP equivalent. Headless tests verify behavior and layout; real devices and native windows are needed to validate platform rendering and integration.

See [agent development](agents.md) and [project workflow](project-workflow.md).

## Further reading

The [engineering notes on GitHub](https://github.com/owner888/myphp/blob/main/docs/architecture.md) retain the detailed implementation decisions, historical experiments, measurements and regression investigations. The official website describes the current architecture; the repository records how it evolved.
