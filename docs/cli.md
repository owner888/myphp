# The myphp CLI

`bin/myphp` creates, runs and packages apps. It is plain PHP, with no
dependencies: `myphp help` lists its commands, and `myphp <command> -h` the
flags of one.

## Install

`curl -fsSL https://myphp.ai/install.sh | sh` checks PHP (8.4 or later, with
`ext-ffi`), installs Composer if it is missing, installs the package
`owner888/myphp` with `composer global require`, and puts `myphp` on your
PATH. A checkout of MyPHP runs it as `bin/myphp`; a project that has MyPHP
as its dependency has it in `vendor/bin/myphp`:

```sh
bin/myphp init my-app
cd my-app && myphp dev
```

`myphp doctor` checks that the machine has what MyPHP needs: PHP 8.4 or
later with `ext-ffi`, and the system's libraries.

The Composer SDK includes the matching `tests/` (including `Headless.php`),
`examples/`, public `docs/` and `AGENTS.md`. Find the global package with
`composer global show owner888/myphp --path`, or look in `vendor/owner888/myphp`
for a project dependency. Use `myphp test` in your app, not in the SDK.
`myphp build` does not copy the framework's development files into your app.

## myphp create (alias: init)

```sh
myphp create my-app                  # 2D declarative SwiftUI app
myphp create -template 3d my-3d-app  # 5-platform 3D scene (SceneView + PBR + particles)
```

Creates a new project. The `native` template shows a 2D declarative user
interface MyPHP draws on the GPU; the `3d` template scaffolds a 5-platform
3D scene (`SceneView` with Cook-Torrance PBR material, PCF soft shadows,
orbit controls and 3D particles). Both templates include `resources/icon.png`
and `tests/ui_test.php`, plus shared `README.md`, `AGENTS.md`, `ROADMAP.md`
and `docs/architecture.md`, `docs/development-log.md` for the [standard development workflow](project-workflow.md).
`init` and `create` are aliases and require an empty directory; existing
project documents are never overwritten. The global `myphp-app` skill is
installed separately (`myphp install-skills`), without copying `.agents/`
into the project.

| Flag | |
|---|---|
| `-name name` | the application name (default: the directory's name) |
| `-template native\|3d` | the project template (default `native`) |

## Chromium preview (opt-in)

For an app with `"chromium": true` in `myphp.json`, use `myphp build -platform darwin/arm64 -skip-dmg` or `myphp run -d macos`. The CLI builds a static micro app, stages the pinned CEF framework/Helpers before signing and verifies the bundle. `run` signs with the keychain's Apple Development certificate, or the identity `-sign` names (`-` for ad hoc), so that macOS keeps the app's permissions from one build to the next ([signing](distribution.md#signing-and-notarization)). `run` builds and opens the exact packaged app through macOS LaunchServices (normal foreground launch), following stdout/stderr from private temporary files until the app exits, without hot reload. Use Cmd+Q, or Ctrl+C with pcntl for a graceful quit request. The CLI reports LaunchServices launch/wait status, not the app's native exit code; inspect the app log for failures. The app has normal Finder launch working-directory semantics; pass absolute paths as arguments. A Chromium build refuses to replace its bundle while that app is running; quit it (Cmd+Q) before rebuilding. A second launch from another copy with the same profile is forwarded to the existing browser and exits normally. Other targets, exec launcher, Developer ID/notarization/custom entitlements, `dev` and `screenshot` are explicitly unsupported for this preview; ordinary apps do not include CEF. See [configuration](configuration.md#chromium-preview-packaging).

## myphp analyze

```sh
myphp analyze [dir]
```

Checks PHP syntax (`php -l`) across the project, enforces hot-reload rules (no
`class` or named `function` declarations in `view.php` or `pages/*.php`),
catches common Swift/PHP mixups (`Color.`, `->foregroundColor()`), and prints
SwiftUI best-practice hints.

## myphp fmt (alias: format)

```sh
myphp fmt [flags] [path ...]
```

Formats PHP files using `mago` (Apache-2.0 OR MIT). It uses `MYPHP_MAGO` or
`mago` on `PATH` when installed (for example `brew install mago`), and
otherwise downloads the pinned prebuilt binary once to `~/.myphp/mago-<version>`.
When a project has a `mago.toml`, it is respected automatically; otherwise
`myphp fmt` applies MyPHP's defaults tuned for SwiftUI-style declarative views
(`print-width = 120`, preserving broken argument lists, conditionals, and
modifier chains, and excluding `vendor/`, `build/`, `dist/`, `.myphp/`, and
`locales/Locales.php`).

| Flag | |
|---|---|
| `--check`, `-c` | exit non-zero if any file needs formatting, without writing |
| `--diff`, `-d` | print a diff without writing files (alias: `--dry-run`) |
| `--staged`, `-s` | format git-staged PHP files only |
| `--stdin`, `-i` | read PHP from stdin and write formatted output to stdout |
| `--config file` | use an explicit `mago.toml` configuration file |

## myphp clean

```sh
myphp clean [dir]
```

Deletes build artifacts (`build/`, `dist/`, `.myphp/`, and `myphp.json`'s `out`
directory) inside the project.

## myphp logs

```sh
myphp logs [-d device] [-v] [dir]
```

Streams live logs from a running Android device/emulator or booted iOS
simulator without rebuilding or reinstalling the app.

## myphp install-skills

```sh
myphp install-skills
```

Links the bundled `myphp-app` agent skill (`bin/skills/myphp-app`) globally into
`~/.agents/skills` (shared by pi, pig, Codex, Cursor, etc.) and `~/.claude/skills`
when `~/.claude` exists on macOS/Linux, and copies on
Windows (automatically refreshed by `myphp upgrade`).

## myphp dev

`myphp dev --no-jit .` disables the PHP JIT for the desktop app and its restarts, not for packaged builds or the system PHP configuration.

Develops the app with live reload. The development app is `<name> Dev` with the
identifier `<identifier>.dev`, in `.myphp/dev`: a real bundle, with the
app's icon and resources, whose launcher runs the project's files.
What follows the folder goes to the app, its `$argv`, at each launch:
`myphp dev examples/photos ~/Pictures` opens that folder; a path is made
absolute, as the app runs in its project's folder.

Saving a [view file](ui/views.md#view-files-and-hot-reload)
(`Content::file`) hot reloads it in the running app, keeping its state.
The CLI waits for the app to confirm which view files loaded, which were
rejected (the previous views stay loaded), and which changes need a restart.
A view that loads but throws during rendering shows an error in the window
until it is fixed (`UI\ViewError`; a packaged app still ends on the error).
PHP cannot replace classes already loaded into the process. The CLI or the
app reports changes that require a restart: the entry, framework,
configuration, icon, resources, message catalogs, and PHP files in a
project with TypeScript bindings. This does not close the running app.
Save your in-memory work before pressing `R` to restart. PHP-only edits
reuse the existing bundle unless they change its native dependencies. The CLI
rebuilds when bundle inputs change, such as the entry path, assets or signing
configuration. When shortcuts are unavailable, run `myphp dev` again.

Use `--auto-restart` to opt in to automatic relaunches on changes the watcher
already knows require a restart, such as edits to the entry or resources. A failed rebuild keeps the previous
app running. In the default mode, an abnormal app exit is reported in the
terminal and further saves do not relaunch it. A normal quit ends `myphp dev`;
an explicit `App::relaunch()` still relaunches. Frontend changes are left
to the dev server.

On a terminal, as in Flutter's `run`, press `r` (no Enter) to hot reload,
`R` to restart the app (rebuild only when needed), `c` to clear the console, `q` to quit,
`h` for help.

| Flag | |
|---|---|
| `-lang tag` | run the app in this language, a BCP 47 tag such as `de` or `zh-Hant`, or a pseudo locale, `en-XA` (accented and longer text) or `ar-XB` (right to left), without keeping it |
| `-sign identity` | the signing identity of the development app (default: the keychain's Apple Development certificate; `-` for ad hoc) |
| `--auto-restart` | allow file changes that require a rebuild to restart the running app |

## myphp build

Builds the production app for each platform. It runs `buildCommand`, then
makes `<out>/darwin-<arch>/<name>.app`: the app's PHP files and the
framework's, the `frontendDist` files, served at `myphp://localhost/`, the
contents of the resources directory and the resources listed in the
configuration, signed with `macos.signingIdentity` (else the keychain's Developer ID),
and `<name> <version> <arch>.dmg`, whose window invites dragging the app to
Applications.

For `linux/amd64` and `linux/arm64` it makes `<out>/linux-<arch>`: the
launcher, named after the slug, with the app's PHP files and the
framework's, the frontend, the resources, a desktop entry and the icon;
the app as `<slug>-<version>-linux-<arch>.tar.gz`; a Debian package, which
installs it in `/opt/<slug>`; and a PKGBUILD for Arch Linux.

With `updates` in the configuration and the key of `myphp keygen` in
`MYPHP_UPDATER_PRIVATE_KEY`, each platform also gets a signed update
archive, delta updates from the last versions published, and
`update-<platform>.json`.

| Flag | |
|---|---|
| `-platform list` | comma separated targets: `darwin/arm64`, `darwin/amd64`, `darwin/universal`, `linux/amd64`, `linux/arm64` (default: this machine's) |
| `-format apk\|aab` | the Android package: `apk` (the default), or `aab`, the app bundle Google Play takes (signed with the upload key of `ANDROID_KEYSTORE_*`; Play makes the APKs and signs them with its own key) |
| `-launcher micro\|exec` | `micro` (the default) makes the app one static binary of PHP, which runs where no PHP is installed (see `myphp micro`); `exec` makes a launcher that runs the PHP that built the app, by its path. Windows apps hold the PHP that builds them, phones' their own runtime |
| `-php version` | the PHP version of micro.sfx |
| `-debug` | keep development features such as the inspector |
| `-skip-build-command` | do not run `buildCommand` |
| `-skip-dmg` | do not create a disk image |
| `-skip-notarize` | do not notarize even when `macos.notarize` is set |
| `-sign identity` | the signing identity (default: `macos.signingIdentity`, else the keychain's Developer ID; `-` for ad hoc) |
| `-o dir` | the output directory (default: `out`, or `dist`) |
| `-upload` | upload the disk images and updates to the GitHub release of this version, as a draft, or to the bucket of `updates.s3` |

`MYPHP_INSPECTOR=1` keeps the [inspector](inspector.md) of native UI in a
production build. See [Building and distributing](distribution.md).

## myphp screenshot

```sh
myphp screenshot [dir | file.php] [-out shot.png] [-tree tree.json] [-window N] [-size WxH] [-theme light|dark] [-data dir] [-timeout seconds] [--delay seconds] [--no-jit]
```

Lets a coding agent, or a script, see an app: it runs the app of the
project in `dir` (default `.`, its `entry` from the configuration) once,
from its files, or the script `file.php` as the entry of the project in
its folder (`myphp screenshot examples/counter-native/main.php`), waits until its window shows and has settled (the
automation plugin's `idle`: native UI asks for no frame; a web page has
loaded, and then the calls of PHP methods it made were answered and it drew
two frames more, twice in a row, so what it renders from their replies
shows), saves the window's capture as a PNG
(default `<dir>/.myphp/screenshot.png`), prints the roles, labels and keys
of the elements it shows, and quits the app as Quit does (SIGTERM). The
app needs no change. On macOS the native window capture is the GPU-drawn UI layer, not a capture of the composited desktop window: system materials behind that layer may appear transparent, and separately presented video is not part of that image. Run from its project in development with
`MYPHP_AUTOMATION` set, it is driven by the [automation
plugin](automation.md#turning-it-on), here on a socket of its own.

`-tree` writes the elements as JSON too, the `tree` request's answer, for
agents that read no images. A window showing a web page has none: the PNG
is saved alone, with a warning, and the page is read with the automation
plugin's `eval` (docs/automation.md). On Linux
without a display (`DISPLAY` and `WAYLAND_DISPLAY` unset), the app runs on
an X server the command starts, Xvfb (`apt install xvfb`). A frontend shows
from `frontendDist`, built: `devCommand` and `devUrl` are left alone. It
exits with status 1, saying why, when the app exits before it is captured
(its output is shown), shows no window, or does not settle in time.
Stopped by a signal (Ctrl-C, the SIGTERM of a tool's timeout), it ends the
app and its Xvfb first, as on a failure; only a SIGKILL leaves them
running.

| Flag | |
|---|---|
| `-out file` | the PNG (default `<dir>/.myphp/screenshot.png`) |
| `-tree file` | write the window's elements as JSON too (a web page: none, a warning) |
| `-window N` | the window, by the ID the automation plugin lists (default: the focused window, else the first that shows) |
| `-size WxH` | resize the window's content to W×H points before capturing |
| `-theme light\|dark` | show the app in that appearance, whatever the system's |
| `-data dir` | keep the app's data in `dir` (made if missing), apart from the user's |
| `--no-jit` | launch the app with PHP JIT disabled; useful for diagnosing a first-frame hang |
| `--delay s` | capture after window setup and optional resize instead of waiting for idle, e.g. `--delay 0.5` for a continuous animation. This does not guarantee network requests have finished. |
| `-timeout s` | seconds to wait for the window and for it to settle (default 30) |

`-theme` sets `MYPHP_THEME`, which `App::run` applies as
`Theme::setSource(ThemeSource::Light)` or `Dark` would, as it starts: over
a `Theme::setSource()` the app called before `App::run()`, but under one
it calls later, from `whenReady()` or a saved preference applied then,
which wins, as it would for the user. An app that fixes its UI theme with
`App::setTheme()` keeps it too. To capture such an app in the other
appearance, have it read its preference from its data and give it one with
`-data`. On Linux the appearance reaches GTK and WebKitGTK as it does
outside the command (`gtk-application-prefer-dark-theme`), so a web page's
`prefers-color-scheme` follows `-theme`. `-data` gives the app a data directory of its own, so that what it
saves as it starts, or a window's state, goes there and not into the
user's: on Linux the command sets `XDG_CONFIG_HOME`, `XDG_CACHE_HOME`,
`XDG_DATA_HOME` and `XDG_STATE_HOME` to `dir/config`, `dir/cache`,
`dir/data` and `dir/state`, so `App::path(PathName::UserData)` is
`dir/config/<name>` (`<name>` is `App::name()`, what `App::setName()` set);
on the Mac it sets `MYPHP_DATA_HOME`, which `App::path` reads in place of
`~/Library`: UserData is `dir/Application Support/<name>`, Cache
`dir/Caches/<name>`, Logs `dir/Logs/<name>`. The Keychain (`Secrets`) and
the system's own preferences stay the user's. Put files the app should
find there before the run, as a sample document:

```sh
mkdir -p /tmp/shots/config/Notes && cp sample.json /tmp/shots/config/Notes/notes.json
myphp screenshot -data /tmp/shots -theme dark -out dark.png
```

Both variables count only where the automation plugin does: in a run from
the project's files in development (`App::isDev()`, not packaged).

## myphp run

`myphp run [-d device] [-v] [dir]` builds the app and runs it: on an
Android phone over adb (the APK packaged and signed, installed, started),
in an iOS simulator (the .app installed and launched), or on the desktop,
and follows the app's log. A phone's log is printed short, for the people
and coding agents reading it — `11:00:21.767 W [cache] the cache is full`:
the time, the level as a letter (E error, F fault, W warning, I info, D
debug, V verbose), colored in a terminal, and the message — and only what
tells something: the app's own lines (`Logger`'s, at the level it logs
at), PHP's warnings and errors, and the system's warnings, errors and
faults about the app. The build's output shows only when it fails. `-v`
prints the build's output and every line of the log. `-d` takes a device id or name from
`myphp devices`, or a platform (`android`, `ios`, `macos`, `linux`). The
first run for a phone builds its PHP runtime (libffi, OpenSSL, libcurl,
libphp; 10-20 minutes), built again when its build script changes; `myphp
doctor` tells where it stands. As Flutter's `run`, it is the one way to a
device: the scripts under `scripts/` are its internals (docs/mobile.md).

For an ordinary desktop app, `myphp run` runs the local PHP process with
`MYPHP_HOME` set to the CLI's MyPHP checkout (or the one selected by
`myphp.json`'s `framework`) and returns the app's exit status. Use
`myphp dev` for desktop hot reload.

On a phone it then reloads the app as Flutter's run does, without a build,
the log going on. A PHP file saved (the app's or the framework's) is
copied into the installed app: a hot reload, the app's views of files
(`Content::file`) loaded again with the state kept, the log naming any
other file changed, which a restart takes ([view
files](ui/views.md#view-files-and-hot-reload)). On a terminal the keys are
Flutter's, pressed without Enter: `r` hot reloads, `R` hot restarts (the
app starts again with the files, its state lost), `c` clears the console,
`q` quits, `h` lists them. A change to native code (the launcher, the
Java, the runtime) needs `myphp run` again. On Android the APK `myphp run` builds is
debuggable, as Flutter's debug builds, for `run-as` to copy the files in;
`myphp build`'s is not.

## myphp devices

Lists the phones connected over adb and the iOS simulators, with their ids
and states, for `myphp run -d`.

## myphp emulators

As Flutter's `emulators`: lists the emulators — the Android SDK's virtual
devices (AVDs) and the iOS Simulator — and starts or makes one. A started
one is a device for `myphp run -d`.

```sh
myphp emulators                              # their ids and names
myphp emulators --launch pixel_11_pro        # starts it, waits until it has booted
myphp emulators --launch apple_ios_simulator # the Simulator app
myphp emulators --create                     # an AVD of the newest system image and the newest Pixel, downloaded as needed
myphp emulators --profiles                   # the device profiles, for --device
myphp emulators --images                     # the system images for this machine, those installed marked *
myphp emulators --delete pixel_11_pro        # deletes an emulator
myphp emulators --uninstall "system-images;android-35;google_apis;arm64-v8a"   # an image no emulator uses
myphp emulators --create --name p9 --device pixel_9_pro --image "system-images;android-36;google_apis_playstore;arm64-v8a"
```

`--create` does what the SDK's tools would be asked for one by one: it
installs the emulator and the platform tools when they are missing, takes
the newest system image for the machine's architecture (arm64-v8a on Apple
Silicon, which runs natively and is the one myphp's runtime is built for;
API 31 and over), Google Play's first — an installed one, else the newest
the SDK offers, which it downloads (1-2 GB), accepting the SDK's licenses
— and the newest Pixel profile, a Pro first, and names the AVD after the
profile. It needs the SDK's command-line tools (Android Studio's SDK
Manager installs them, or `brew install --cask android-commandlinetools`).
`--cold` boots afresh rather than from the last snapshot.

## myphp micro

Gets the static PHP (phpmicro of static-php-cli, with the extensions MyPHP
uses) that the apps `myphp build` makes carry: the prebuilt one of this
machine, downloaded from MyPHP's releases, else built here once, which
compiles PHP. `myphp build` does the same the first time it needs one.
Source builds use pinned StaticPHP 3.0.0; Linux uses its Zig toolchain
with glibc 2.17 as the minimum for FFI loading. On Linux ARM64 MyPHP targets
`aarch64-linux-gnu.2.17` with `-mcpu=baseline` in a separate build directory.
Managed runtimes must carry the ARMv8-A marker even with JIT off: a native CPU
build can require SVE before any PHP runs. If no compatible prebuilt is available,
build on Linux ARM64 with `MYPHP_BUILD_FROM_SOURCE=1 myphp micro`. To package
from another OS, put that verified binary in a directory as
`myphp-micro-linux-arm64-php-8.5.sfx` and set `MYPHP_PREBUILT_URL` to the
directory's `file:///` URL. Rebuild the app to replace its embedded runtime.

Cross-platform app packaging still uses prebuilt runtimes; a direct macOS-to-Linux source build is not supported yet. `MYPHP_BUILD_FROM_SOURCE=1 myphp micro` rebuilds the host runtime even when a cached one exists. macOS/Linux micro packages enable OPcache and tracing JIT by default. Use `MYPHP_MICRO_JIT=0 myphp build` to turn both off or use an older runtime. With JIT on, MyPHP replaces an older host runtime with a patched prebuilt or source build. Cross-packaging requires a patched prebuilt for the target; until it is published, build on the target. The interpreter opt-out only relaxes the JIT requirement. The desktop runtime publication workflow verifies plain scripts and PHARs with `php -d phar.readonly=0 scripts/check-micro-opcache.php <micro.sfx>`, including Hardened Runtime on macOS. Android and iOS are unchanged.

## myphp generate

Writes the TypeScript client of the bound services and declared events
(see [bindings](bindings.md)) and the accessors of the
app's catalogs of messages (see [languages](i18n.md)). `myphp dev` and
`myphp build` run it, so you rarely do.

## myphp ffigen and myphp jnigen

Generates type-safe PHP 8.5 wrapper classes for C headers (`.h`), Apple
Objective-C `@interface` headers (`-objc <Class> -framework <Framework>`),
and Android Java/Kotlin classes (`myphp jnigen <java.class.Name>`). See
[Native interop](interop.md).

## myphp i18n check

Checks the app's catalogs of messages, as `myphp dev` and `myphp build` do:
see [checking the catalogs](i18n.md#checking-the-catalogs).

## myphp keygen

Creates the Ed25519 key pair that signs updates, in `~/Library/Application
Support/myphp/update-keys` unless `-out` says otherwise: the public key goes
in `updates.publicKey`, and the private one stays secret, in
`MYPHP_UPDATER_PRIVATE_KEY` where builds run.

## myphp doctor

Checks that the development environment is ready: MyPHP itself (whether a
newer release is out), PHP and its extensions, Xcode's tools on macOS, GTK
and WebKitGTK on Linux. Failed checks exit with status 1.

## myphp upgrade

```sh
myphp upgrade           # try to install the latest release
myphp upgrade --check   # only say whether there is one
```

For a global Composer install, `myphp upgrade` targets the latest stable release.
Within the same major it runs `composer global update owner888/myphp`. When
crossing majors it changes the global MyPHP requirement to the new major
(e.g. `^2.0`) with `composer global require`. This affects every app using
that SDK. Use `--check` first to review breaking changes without installing.

The CLI then reads the installed version from disk. If Composer exits successfully
but the version is still below the target, the command reports the actual version
and exits with status 1. It also fails if it cannot verify the version.

Older CLIs may report success while still on 1.x. After reviewing
[the 2.x playback changes](ui/video.md), use this one-time upgrade if needed:

```sh
composer global require owner888/myphp:^2.0
myphp version
```

For a project dependency, update it in the project with `composer update
owner888/myphp` and review the project's own constraints. A standalone Git
checkout uses `git pull --ff-only` and refuses local changes.

## myphp test

```sh
myphp test                     # tests/*_test.php of the project in this directory
myphp test tests/ui_test.php   # the files given
```

Runs the project's tests, as `flutter test`: each file in a PHP of its own
with FFI on and `$MYPHP_HOME` this MyPHP (or the checkout `myphp.json`'s
`framework` names), which the project's `boot.php` and its tests load the
framework from. It fails when one of them does.

The generated `tests/ui_test.php` loads `tests/Headless.php` from the framework,
not the app. If a global Composer install such as v2.0.1 is missing that file,
install Git and run `composer global reinstall --prefer-source owner888/myphp`.
This keeps the installed version. Run `myphp test` again in the same project;
there is no need to recreate it.

## One MyPHP for every project

MyPHP is installed once on a machine, as the Flutter SDK is, and need not be
a Composer dependency of a project: `myphp dev`, `run`, `test`, `screenshot`
and `build` hand the project the MyPHP they belong to. A successful global
upgrade affects all projects using that installation. A project says the least
version it needs in `myphp.json`:

```json
{ "myphp": "1.205.4" }
```

(`">=1.205.4"` and `"^1.205.4"` say the same.) With an older MyPHP every
command that reads the project stops and says `myphp upgrade`. A project that
sets `framework` to a checkout of its own is not checked.

## myphp version

Prints the MyPHP version.

## Environment variables

| Variable | |
|---|---|
| `MYPHP_ENV=production` | makes any run behave as a production build (`App::isDev()` false) |
| `MYPHP_DIRECTION=rtl` | lays every window of native UI out right to left (`ltr` left to right) |
| `MYPHP_FRAME_STATS` | logs slow frames of native UI, see [rendering](ui/rendering.md) |
| `MYPHP_STATS=1` | logs JSON draw-rate and memory summaries every second of drawing (use `30` for a 30-second interval; requires INFO logging) |
| `MYPHP_GENERATE=path` | makes `App::run()` write the TypeScript client and return |
| `MYPHP_INSPECTOR=1` | keeps the inspector in a production build |
| `MYPHP_UPDATER_PRIVATE_KEY` | the private key that signs updates |
| `MYPHP_HTTP=curl` | switches `Http`, `URLSession`, the updater (`Updater`) and the WebSocket plugin (`Plugins\WebSocket`) back to the system's libcurl (`Http::useTransport('curl')` does the same from code); by default they run over MyPHP's own pure-PHP network stack (`stream_select` + fibers, HTTP/1.1 and HTTP/2, TLS by PHP's `openssl` extension, published as `owner888/php-async` (runtime) and `owner888/php-http` (protocols)) |
| `MYPHP_AUTOMATION` | lets another process drive the app, with the [automation plugin](automation.md); a run from the project's files in development listens without adding it |
| `MYPHP_THEME=light\|dark` | in a run from the project's files in development, the appearance the app shows (`myphp screenshot -theme`) |
| `MYPHP_DATA_HOME=dir` | in a run from the project's files in development on the Mac, where `App::path` looks in place of `~/Library` (`myphp screenshot -data`) |
