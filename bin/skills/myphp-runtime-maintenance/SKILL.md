---
name: myphp-runtime-maintenance
description: Classify changes to MyPHP's bundled PHP runtimes, choose rebuild targets, and verify runtime CI and release assets. Use for phpmicro, PHP Embed, OPcache/JIT, native dependency or build flag changes, stale prebuilt binaries, and runtime publication. Not for ordinary MyPHP app development.
---

# Maintain MyPHP's bundled PHP runtimes

Read the Runtime rule in [AGENTS.md](../../../AGENTS.md) and the relevant build path before deciding what to rebuild. Classify the actual diff, not the file extension or the symptom. Run commands from the MyPHP repository root.

## Decide what needs rebuilding

| Change | Action |
| --- | --- |
| App/framework PHP, assets, or launcher/INI changes already supported by the existing PHP binary | No PHP rebuild. Repackage the app if its bundled contents change. |
| PHP/phpmicro/Embed sources, statically linked libraries, compiled extensions, or compile/link settings (JIT, ABI, minimum OS/glibc, page alignment) | Rebuild and verify the affected target binaries, then repackage apps that need them. A package build using a cached binary does not prove the fix. |
| Archive layout, download or cache logic only | Verify download, extraction, reuse, and stale-cache behavior. Repack the archives if their contents change; do not recompile an unchanged, already verified binary just for a new archive layout. |

Find the relevant build path:

- **macOS/Linux:** `ensureMicro()`, `foreignMicro()`, and `patchMicro()` in [`bin/myphp`](../../../bin/myphp). For a local source rebuild on the target host, use `MYPHP_BUILD_FROM_SOURCE=1 myphp micro`; if `MYPHP_MICRO` is set, check that it does not override the binary under test. Windows bundles the host PHP and is not a target of this publishing workflow.
- **Android/iOS:** [`scripts/build-android-php.sh`](../../../scripts/build-android-php.sh), [`scripts/build-ios-php.sh`](../../../scripts/build-ios-php.sh), and [`scripts/phone-build-dir.sh`](../../../scripts/phone-build-dir.sh). Keep Android JIT/non-JIT and iOS device/simulator separate. Android's OPcache is patched ([`scripts/php-opcache-jit.patch`](../../../scripts/php-opcache-jit.patch)): with a new PHP version check that the patch still fits, as the build only warns, and put the SHA-256 of a changed patch into the build script. To verify a source build without reusing cached PHP or static dependencies, use `MYPHP_BUILD_FROM_SOURCE=1` with a fresh `MYPHP_PHONE_BUILD` and the normal `myphp` CLI.

If the public filename is unchanged, trace the actual cache keys and compatibility checks. A phone `.build-script-sha256` stamp tracks the build script, not the downloaded archive's identity; an unstamped binary can be adopted. A desktop JIT marker proves the expected capability, not that the binary is the newest one. Managed Linux ARM64 binaries also need `MYPHP_MICRO_LINUX_ARMV8A_V1` even in interpreter mode. Check the `-armv8a` buildroot, verify cached and cross-packaged binaries separately and run on a machine without SVE. Verify with an isolated cache and account for existing caches; do not wipe an entire phone build directory, which can also hold signing state.

## Select the publication workflow only with authorization

[`.github/workflows/phone-runtimes.yml`](../../../.github/workflows/phone-runtimes.yml) **publishes/replaces GitHub Release assets** under `runtime-php-<php-version>`. Do not dispatch it, push a matching tag, create a release, or upload/replace assets without explicit publication approval. A request to test or build is not approval to publish.

Check the source ref and PHP version requested by the downloader, then select the narrowest `targets` input:

- `desktop`: macOS/Linux micro binaries; `darwin-amd64`: only Intel macOS.
- `phones`: Android arm64 JIT and non-JIT, plus iOS arm64 device and simulator.
- `all`: only when both families are affected. A `runtime-php-*` tag trigger is not a way to select one family.

## Verify binaries, published assets, and adoption separately

1. Run only the relevant local checks, for example `php tests/run.php phone_runtime_stale android_opcache_lock` for changes affecting phone cache/OPcache handling. On a completed CI run, match the commit and target jobs. Inspect the desktop script/PHAR OPcache-JIT smoke, Android JIT/non-JIT, `opcache.jit_hold` and `HAVE_MEMFD_CREATE` guards, or iOS launcher compilation against each archive alone, as applicable. Do not poll a queued/running job; report it as pending.
2. Download the actual Release assets into a fresh directory. Compare each phone archive's SHA-256 with its entry in `SHA256SUMS`; desktop `.sfx` files are not listed in that phone manifest, so use the individual Release asset digest or a trusted build checksum. If no independent digest is available, say so. Check applicable compatibility markers and run the relevant smoke on the target binary; a checksum alone is not a compatibility test.
3. Verify adoption by a freshly packaged app using the intended binary. For on-device findings, use stock Android with SELinux enforcing and a physical iOS device when the issue is device-specific. A simulator compile, CI upload, and already-installed app are not evidence that a new packaged build runs on the target device.

Report the rebuild decision, target/architecture, source commit and PHP version, exact tests and asset checks, and any remaining device or publication checks. Published runtimes do not update the PHP in apps already installed; those apps need to be repackaged and redistributed.
