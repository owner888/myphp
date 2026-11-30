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

## Verify the release

- Google Play requires 16 KB page-size support for applicable submissions targeting Android 15 and later. Check both ELF load-segment alignment and the packaging of the native libraries; check any separately bundled native dependencies too. See the [Android page-size guide](https://developer.android.com/guide/practices/page-sizes) for the current requirements and verification tools.
- Test on a stock Android device or a `user` emulator image with SELinux enforcing. A permissive image can hide an OPcache lock failure that prevents the app from starting on stock devices. See [What a stock phone refuses](architecture.md#what-a-stock-phone-refuses-v1-203).
- Ship your PHP app and its runtime together. A release build packs the PHP sources into the installation bundle; this is not a reason to download executable updates outside Google Play. Consult the [Google Play policy](https://support.google.com/googleplay/android-developer/answer/9888379) before adding any runtime code-loading or update mechanism.

For additional build options and output formats, see [Building and distributing](distribution.md) and [the CLI](cli.md).
