#!/bin/bash
# Compile a project's iOS AppIcon and install Apple's matching icon metadata before signing.
set -euo pipefail
catalog=$1
app=$2
sdk=$3
plist="$app/Info.plist"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
targets=()
families=$(plutil -extract UIDeviceFamily json -o - "$plist")
case "$families" in
    '[1]') targets=(--target-device iphone) ;;
    '[2]') targets=(--target-device ipad) ;;
    '[1,2]'|'[2,1]') targets=(--target-device iphone --target-device ipad) ;;
    *) echo "Unsupported iOS device family: $families" >&2; exit 1 ;;
esac
mkdir "$work/assets"
xcrun actool --platform "$sdk" --minimum-deployment-target "${MYPHP_IOS_MINIMUM:-16.0}" "${targets[@]}" \
    --app-icon AppIcon --compile "$work/assets" --output-partial-info-plist "$work/icons.plist" \
    --output-format human-readable-text --warnings --errors "$catalog"
test -s "$work/assets/Assets.car" || { echo 'Missing compiled iOS asset catalog' >&2; exit 1; }
for target in "${targets[@]}"; do
    case "$target" in
        iphone) key=CFBundleIcons ;;
        ipad) key='CFBundleIcons~ipad' ;;
        *) continue ;;
    esac
    test "$(plutil -extract "$key.CFBundlePrimaryIcon.CFBundleIconName" raw -o - "$work/icons.plist")" = AppIcon
done
for file in "$work/assets/"*; do
    test ! -e "$app/${file##*/}" || { echo "iOS asset collision: ${file##*/}" >&2; exit 1; }
    cp "$file" "$app/"
done
for key in CFBundleIcons 'CFBundleIcons~ipad'; do
    if icons=$(plutil -extract "$key" json -o - "$work/icons.plist" 2>/dev/null); then
        plutil -replace "$key" -json "$icons" "$plist"
    fi
done
