#!/bin/bash
# On an Apple silicon Mac, run WebKit in an already booted iOS/iPadOS Simulator.
# No app installation or changes to trust settings. Built-in probes stay on
# loopback unless --example-https explicitly selects the online Embed fixture.
# Usage: scripts/check-ios-webkit.sh <simulator-UDID> [--ios26] [trusted-Embed-fixture.php|--example-https]
# MYPHP_TEST_WEBKIT_SDK reduces SDK features for offline testing, not the installed OS.
set -euo pipefail
usage() { echo "usage: $0 <booted-simulator-UDID> [--ios26] [fixture.php|--example-https]" >&2; exit 2; }
[[ $# -ge 1 && $# -le 3 ]] || usage
local26=0
device=$1
fixture=${2:-}
# Native 26 defaults to scriptless HTTPS. Only the opted-in host delegates location to WebKit.
# Never mistake a reduced SDK on a newer simulator for a 26.x runtime.
if [[ $fixture == --ios26 ]]; then
    fixture=${3:-}
    [[ $fixture != --example-https || -z ${MYPHP_TEST_WEBKIT_SDK:-} ]] || { echo 'Online tests require native SDK' >&2; exit 2; }
    case ${MYPHP_TEST_WEBKIT_SDK:-} in
        ''|260000) ;;
        *) echo 'iOS 26 baseline accepts only the native SDK or simulated 260000' >&2; exit 2 ;;
    esac
    runtime=$(xcrun simctl getenv "$device" SIMULATOR_RUNTIME_VERSION)
    case "$runtime:${MYPHP_TEST_WEBKIT_SDK:-}" in
        26.*:) echo "iOS 26 baseline: runtime $runtime, native SDK" ;;
        26.*:260000|27.*:260000) echo "iOS 26 baseline: runtime $runtime, simulated SDK 260000 (not OS qualification)" ;;
        *) echo "expected a booted iOS 26.x simulator, got $runtime" >&2; exit 2 ;;
    esac
    local26=1
elif [[ $# -gt 2 ]]; then
    usage
fi
online=0
if [[ $fixture == --example-https ]]; then
    fixture="$(dirname "$0")/../tests/fixtures/ios-webkit-https/app.php"
    online=1
fi
embed_sdk=()
if [[ -n ${MYPHP_TEST_WEBKIT_SDK:-} ]]; then
    [[ ( -n $fixture || $local26 == 1 ) && $online == 0 ]] || { echo 'SDK simulation requires an offline Embed fixture' >&2; exit 2; }
    case "$MYPHP_TEST_WEBKIT_SDK" in
        180300|180400|260000) embed_sdk=(-DMYPHP_TEST_WEBKIT_SDK="$MYPHP_TEST_WEBKIT_SDK" -include tests/ios_webkit_sdk.h) ;;
        *) echo 'simulated SDK must be 180300, 180400 or 260000' >&2; exit 2 ;;
    esac
fi
if [[ -n $fixture ]]; then
    [[ -f $fixture ]] || { echo 'missing PHP fixture' >&2; exit 2; }
    fixture="$(cd "$(dirname "$fixture")" && pwd)/$(basename "$fixture")"
fi
cd "$(dirname "$0")/.."
ROOT_DIR=$PWD
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cc=(xcrun --sdk iphonesimulator clang -target arm64-apple-ios16.0-simulator -isysroot "$(xcrun --sdk iphonesimulator --show-sdk-path)")
objc=(-fobjc-arc -framework Foundation -framework UIKit -framework WebKit -framework UniformTypeIdentifiers -framework CoreGraphics -framework QuartzCore -framework CoreLocation)
# Read-only checks with synthetic app metadata. A numeric 1 is not a Boolean.
"${cc[@]}" "${objc[@]}" -Werror tests/ios_webkit_location.m -o "$work/clean"
xcrun simctl spawn "$device" "$work/clean" clean
for mode in number system purpose; do
    info="$work/$mode-info.plist"
    plutil -create xml1 "$info"
    if [[ $mode == number ]]; then
        plutil -insert MyPHPWebKitSystemLocationOnIOS26 -integer 1 "$info"
    else
        plutil -insert MyPHPWebKitSystemLocationOnIOS26 -bool true "$info"
    fi
    if [[ $mode == purpose ]]; then
        plutil -insert NSLocationWhenInUseUsageDescription -string Fixture "$info"
    fi
    "${cc[@]}" "${objc[@]}" -Werror tests/ios_webkit_location.m \
        -Wl,-sectcreate,__TEXT,__info_plist,"$info" -o "$work/$mode"
    xcrun simctl spawn "$device" "$work/$mode" "$mode"
done

# Independent native request-property experiment. Only a temporary
# loopback fixture; never relax the launcher's 26 URL policy.
"${cc[@]}" "${objc[@]}" -Werror tests/ios_webkit_request.m -o "$work/request"
xcrun python3 tests/ios_webkit_request.py "$device" "$work/request"
"${cc[@]}" "${objc[@]}" -Werror tests/ios_webkit_traversal.m -o "$work/traversal"
xcrun simctl spawn "$device" "$work/traversal"
"${cc[@]}" "${objc[@]}" -Werror tests/ios_webkit_probe.m -o "$work/probe"
xcrun simctl spawn "$device" "$work/probe"
# The installed simulator is unchanged. Compile the offline probe with
# fewer public SDK capabilities, covering both sides of iOS 18.4.
sdks=(180300 180400 260000)
if [[ $local26 == 1 ]]; then
    sdks=(260000)
    if [[ -z ${MYPHP_TEST_WEBKIT_SDK:-} ]]; then
        xcrun python3 tests/ios_webkit_http.py "$work" "$device" --ios26 "${cc[@]}" "${objc[@]}" -Werror
    fi
    echo 'iOS 26: no per-origin location delegate; scriptless unless the host opts in'
fi
for sdk in "${sdks[@]}"; do
    "${cc[@]}" "${objc[@]}" -Werror -DMYPHP_TEST_WEBKIT_SDK="$sdk" -include tests/ios_webkit_sdk.h \
        tests/ios_webkit_probe.m -o "$work/legacy-$sdk"
    xcrun simctl spawn "$device" "$work/legacy-$sdk"
done

if [[ $local26 == 0 || -z ${MYPHP_TEST_WEBKIT_SDK:-} ]]; then
"${cc[@]}" "${objc[@]}" -Werror tests/ios_webkit_security.m -o "$work/security"
if [[ $local26 == 1 ]]; then
    "${cc[@]}" "${objc[@]}" -Werror tests/ios_webkit_security.m \
        -Wl,-sectcreate,__TEXT,__info_plist,"$work/system-info.plist" -o "$work/security-system"
fi
if [[ $local26 == 0 ]]; then
    xcrun python3 tests/ios_webkit_http.py "$work" "$device" "${cc[@]}" "${objc[@]}" -Werror
fi

# A fresh self-signed leaf, never added to a trust store. The web process must
# reject it. Listen only on an ephemeral loopback port and serve no content.
openssl req -x509 -newkey rsa:2048 -nodes -subj '/CN=127.0.0.1' -days 1 \
    -keyout "$work/key.pem" -out "$work/test.pem" 2>"$work/openssl.log"
xcrun python3 - "$work" "$device" <<'PY'
import socket, ssl, subprocess, sys, threading
from pathlib import Path
work, device = sys.argv[1:]
ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
ctx.load_cert_chain(work+'/test.pem', work+'/key.pem')
sock = socket.socket()
sock.bind(('127.0.0.1', 0))
sock.listen()
refused = threading.Event()
accepted = threading.Event()
def server():
    while True:
        conn, _ = sock.accept()
        conn.settimeout(4)
        try:
            with ctx.wrap_socket(conn, server_side=True):
                accepted.set()
        except ssl.SSLError:
            refused.set()
        except OSError:
            pass
threading.Thread(target=server, daemon=True).start()
for probe in ['security', 'security-system']:
    if probe == 'security-system' and not Path(work, probe).exists():
        continue
    refused.clear()
    subprocess.run(['xcrun', 'simctl', 'spawn', device, work+'/'+probe, str(sock.getsockname()[1])], check=True, timeout=20)
    if not refused.wait(1) or accepted.is_set():
        sys.exit('expected the local certificate to be rejected')
PY
rm -f "$work/key.pem" "$work/test.pem"
fi
[[ -n $fixture ]] || exit 0

# Optional end-to-end test with the same cached Embed runtime as the launcher.
# This is an offscreen command-line host, not an iOS application bundle.
source scripts/phone-build-dir.sh
s=$PHONE_BUILD/ios-simulator
p=$PHONE_BUILD/android/php-${MYPHP_PHONE_PHP_VERSION:-8.5.12}
i=$s/sysroot
[[ -f $s/libs/libphp.a && -f $p/sapi/embed/php_embed.h ]] || { echo 'missing cached simulator PHP runtime' >&2; exit 1; }
ios_php_has_resolver "$s" || {
    echo 'Missing dual-stack PHP streams. Run MYPHP_IOS_SDK=iphonesimulator scripts/build-ios-php.sh first.' >&2
    exit 1
}
source scripts/sqlite-amalgamation.sh
sqlite=()
if app_uses_sqlite "$(dirname "$fixture")"; then
    name=$(php -r 'echo basename(json_decode(file_get_contents("src/Plugins/Sqlite/myphp-plugin.json"),true)["libraries"][0]["source"],".zip");')
    for cache in "$s" "${s%/*}/android" "${s%/*}/android-jit"; do
        [[ -f $cache/$name/sqlite3.c ]] || continue
        "${cc[@]}" "${SQLITE_DEFINES[@]}" -c "$cache/$name/sqlite3.c" -o "$work/sqlite.o"
        sqlite=("$work/sqlite.o")
        break
    done
    [[ ${#sqlite[@]} -eq 1 ]] || { echo "missing cached $name/sqlite3.c" >&2; exit 1; }
fi
if [[ ${MYPHP_TEST_WEBKIT_SYSTEM_LOCATION:-0} == 1 ]]; then
    [[ -z ${MYPHP_TEST_WEBKIT_SDK:-} ]] || exit 2
    plutil -create xml1 "$work/system.plist"
    plutil -insert MyPHPWebKitSystemLocationOnIOS26 -bool true "$work/system.plist"
    objc+=("-Wl,-sectcreate,__TEXT,__info_plist,$work/system.plist")
fi
ln -s "$fixture" "$work/app.php"
ln -s "$PWD/src" "$work/src"
"${cc[@]}" "${objc[@]}" -Os -Wl,-U,_myphp_app_blob -Wl,-U,_myphp_app_blob_end \
    -I"$s"/php-build{,/main,/Zend,/TSRM} -I"$p"{,/main,/Zend,/TSRM} -I"$i/include" \
    ${embed_sdk[@]+"${embed_sdk[@]}"} tests/ios_webkit_host.m ${sqlite[@]+"${sqlite[@]}"} "$s/libs/libphp.a" "$i/lib/libffi.a" \
    -Wl,-force_load,"$i/lib/libcurl.a" "$i"/lib/lib{ssl,crypto,xml2}.a -lz -lm -lresolv \
    -framework Metal -framework MetalKit -framework QuartzCore \
    -framework AVFoundation -framework AVKit -framework CoreMedia -framework ImageIO \
    -framework UserNotifications -framework Network -framework Security -framework CoreLocation -framework BackgroundTasks -framework AudioToolbox \
    -framework PhotosUI -framework UniformTypeIdentifiers -o "$work/host"
SIMCTL_CHILD_MYPHP_TEST_WEBKIT_SYSTEM_LOCATION=${MYPHP_TEST_WEBKIT_SYSTEM_LOCATION:-0} \
    SIMCTL_CHILD_MYPHP_TEST_WEBKIT_SDK=${MYPHP_TEST_WEBKIT_SDK:-} SIMCTL_CHILD_MYPHP_TEST_EXAMPLE_HTTPS=$online \
    xcrun simctl spawn "$device" "$work/host" 2>&1 | tee "$work/host.log"
grep -qF 'PASS: iOS WebKit Embed fixture' "$work/host.log"
