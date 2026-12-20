#!/usr/bin/env bash
# Builds the CEF that MyPHP pins (CefSdk::VERSION) with proprietary_codecs=true and ffmpeg_branding=Chrome, so that
# Chromium pages play H.264/AAC MP4 (Chromium 158 rejects proprietary_codecs=true with Chromium-branded FFmpeg while
# media_use_ffmpeg is enabled). The patches of scripts/cef-patches go on CEF's source first, fixes that land on CEF
# after the pinned version; a CEF that has one already says so, and that patch is dropped.
#
#   bash scripts/build-cef-codecs.sh [build-dir]       default ~/cef-build; run it again to go on after a stop
#
# Needs macOS on Apple silicon, Xcode (not only its command line tools), python3, git, about 150 GB free and a night.
# The result is the minimal distribution, as cef-builds.spotifycdn.com names it, in <build-dir>/out.
set -euo pipefail

CEF_BRANCH=8127                  # Chromium 158.0.8127.x: CEF names its release branches by Chromium's build number
CEF_COMMIT=8900448               # CefSdk::VERSION 158.0.7+g8900448+chromium-158.0.8127.108
DIR="${1:-$HOME/cef-build}"
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
PATCHES="$SCRIPT_DIR/cef-patches"
CHROMIUM_PATCHES="$SCRIPT_DIR/chromium-patches"

[ "$(uname -s)" = Darwin ] && [ "$(uname -m)" = arm64 ] || { echo "macOS on Apple silicon only" >&2; exit 1; }
xcodebuild -version >/dev/null 2>&1 || { echo "Xcode is needed (xcode-select -s /Applications/Xcode.app)" >&2; exit 1; }
FREE_GB=$(df -g "$(dirname "$DIR")" | awk 'NR==2 {print $4}')
[ "$FREE_GB" -ge 150 ] || { echo "Only ${FREE_GB} GB free where $DIR goes; about 150 GB are needed" >&2; exit 1; }

mkdir -p "$DIR/automate" "$DIR/out"
cd "$DIR"
# CEF's own build driver, as its wiki says: the latest script builds every release branch.
curl --fail --location --retry 2 -o automate/automate-git.py \
    https://raw.githubusercontent.com/chromiumembedded/cef/master/tools/automate/automate-git.py

export GN_DEFINES="is_official_build=true proprietary_codecs=true ffmpeg_branding=Chrome"
export CEF_ARCHIVE_FORMAT=tar.bz2

AUTOMATE=(python3 automate/automate-git.py --download-dir="$DIR/chromium_git" --depot-tools-dir="$DIR/depot_tools"
    --branch="$CEF_BRANCH" --checkout="$CEF_COMMIT" --arm64-build --no-debug-build --minimal-distrib-only --with-pgo-profiles
    --no-distrib-docs)

echo "$(date '+%F %T') fetching CEF branch $CEF_BRANCH at $CEF_COMMIT and Chromium into $DIR"
"${AUTOMATE[@]}" --no-build

# The patches, on CEF's checkout and on the copy Chromium builds from; one already there is left as it is.
apply_patches() {
    local tree="$1" dir="$2" patch
    [ -d "$dir" ] || return 0
    for patch in "$dir"/*.patch; do
        [ -e "$patch" ] || continue
        # patch(1), not git apply: the copy in chromium/src may be no repository of its own
        if patch -d "$tree" -p1 -R -f --dry-run < "$patch" >/dev/null 2>&1; then
            echo "already in $tree: $(basename "$patch")"
        else
            patch -d "$tree" -p1 -N -f < "$patch" || { echo "$(basename "$patch") does not apply to $tree: is it in this checkout already?" >&2; exit 1; }
            echo "applied to $tree: $(basename "$patch")"
        fi
    done
}

for tree in "$DIR/chromium_git/cef" "$DIR/chromium_git/chromium/src/cef"; do
    apply_patches "$tree" "$PATCHES"
done
apply_patches "$DIR/chromium_git/chromium/src" "$CHROMIUM_PATCHES"

echo "$(date '+%F %T') building with proprietary_codecs=true"
"${AUTOMATE[@]}" --no-update --force-build --force-distrib

ARCHIVE=$(ls -t "$DIR"/chromium_git/chromium/src/cef/binary_distrib/cef_binary_*_macosarm64_minimal.tar.bz2 | head -1)
cp "$ARCHIVE" "$DIR/out/"
echo "$(date '+%F %T') done: $DIR/out/$(basename "$ARCHIVE")"
shasum -a 256 "$DIR/out/$(basename "$ARCHIVE")"
