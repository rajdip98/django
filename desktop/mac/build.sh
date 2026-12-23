#!/bin/bash
# Build Billing-Setup.dmg on a Mac, for both Apple and Intel Macs. Needs the Xcode
# command line tools and Python 3.13.
#   desktop/mac/build.sh [output folder]
set -euo pipefail

VERSION=1.0.1
PYTHON=3.13.18
PYTHON_BUILD=20261215
SHA256_arm64=d48c41b0e03bb060c3a87e18b00e4b1947671fb0286fa6c9066e1637f40c82c8
SHA256_x86_64=f42a1c210e73a27dcbecb5bafc0ef6733b5d9f2606c73fc714ecef3e3428cfc0

here=$(cd "$(dirname "$0")" && pwd)
repo=$(cd "$here/../.." && pwd)
mkdir -p "${1:-$here/dist}"
out=$(cd "${1:-$here/dist}" && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

app="$work/disk/Billing.app"
resources="$app/Contents/Resources"
mkdir -p "$app/Contents/MacOS" "$resources"

for arch in arm64 x86_64; do
  sha=SHA256_$arch
  curl -fsSL --retry 3 -o "$work/python.tar.gz" "https://github.com/astral-sh/python-build-standalone/releases/download/$PYTHON_BUILD/cpython-$PYTHON%2B$PYTHON_BUILD-${arch/arm64/aarch64}-apple-darwin-install_only_stripped.tar.gz"
  echo "${!sha}  $work/python.tar.gz" | shasum -a 256 -c -
  tar -xzf "$work/python.tar.gz" -C "$work"
  mv "$work/python" "$resources/python-$arch"
  (cd "$resources/python-$arch" && rm -rf include share lib/pkgconfig lib/tcl* lib/tk* lib/itcl* lib/thread* \
    lib/python3.13/{test,idlelib,tkinter,turtledemo,ensurepip,site-packages/pip*})
done

python3 -m pip install -q --disable-pip-version-check --no-compile --only-binary=:all: \
  --target "$resources/packages" -r "$repo/app/requirements-local.txt" tzdata==2025.2
if find "$resources/packages" -name '*.so' | grep .; then
  echo 'These packages only work on one kind of Mac' >&2
  exit 1
fi

git -C "$repo" archive HEAD app | tar -x -C "$resources"
rm -f "$resources"/app/{Dockerfile,.dockerignore,.gitignore}
(cd "$resources/app" && DJANGO_SECRET_KEY=build-only PYTHONDONTWRITEBYTECODE=1 \
  PYTHONPATH="$resources/packages" python3 manage.py collectstatic --noinput -v0)

# Compiled now, because the installed app must not change itself.
"$resources/python-$(uname -m)/bin/python3" -m compileall -q -j 0 --invalidation-mode unchecked-hash \
  "$resources" || true  # a few library files are not meant to compile

for arch in arm64 x86_64; do
  swiftc -O -target "$arch-apple-macos12.0" -o "$work/Billing-$arch" "$here/main.swift"
done
lipo -create "$work"/Billing-{arm64,x86_64} -output "$app/Contents/MacOS/Billing"

mkdir "$work/icon.iconset"
for size in 16 32 128 256 512; do
  sips -z $size $size "$repo/app/billing/static/billing/icon-512.png" --out "$work/icon.iconset/icon_${size}x$size.png" >/dev/null
done
iconutil -c icns "$work/icon.iconset" -o "$resources/Billing.icns"

cat > "$app/Contents/Info.plist" <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
  <key>CFBundleName</key><string>Billing</string>
  <key>CFBundleExecutable</key><string>Billing</string>
  <key>CFBundleIdentifier</key><string>local.billing.app</string>
  <key>CFBundleIconFile</key><string>Billing</string>
  <key>CFBundlePackageType</key><string>APPL</string>
  <key>CFBundleShortVersionString</key><string>$VERSION</string>
  <key>CFBundleVersion</key><string>$VERSION</string>
  <key>LSMinimumSystemVersion</key><string>12.0</string>
  <key>LSApplicationCategoryType</key><string>public.app-category.business</string>
  <key>NSHighResolutionCapable</key><true/>
  <key>NSAppTransportSecurity</key><dict><key>NSAllowsLocalNetworking</key><true/></dict>
</dict></plist>
PLIST

# Signed without an Apple developer account, which Apple Macs need at the least.
find "$resources" -type f \( -name '*.so' -o -name '*.dylib' -o -path '*/bin/python3.13' \) -print0 |
  xargs -0 codesign --force --sign -
codesign --force --sign - "$app"
codesign --verify --deep --strict "$app"

ln -s /Applications "$work/disk/Applications"
# Copied into an empty disk and unmounted by hand, because ejecting can hang on
# GitHub's Intel Macs ("hdiutil create -srcfolder" ejects too), and "makehybrid"
# adds Finder data that breaks the signature.
limit() { perl -e 'alarm shift; exec @ARGV' "$@"; }
retry() { for _ in 1 2 3; do "$@" && return; sleep 5; done; return 1; }
unmount() {
  sync
  limit 30 umount "$1" || limit 30 umount -f "$1" || limit 30 sudo -n umount -f "$1" || { lsof +D "$1" | head; return 1; }
}
eject() { limit 15 hdiutil detach -force "$1" || echo "Left $1 attached"; }
dmg="$out/Billing-Setup.dmg"
size=$(($(du -sm "$work/disk" | cut -f1) * 5 / 4 + 40))
echo "Packing ${size} MB"
retry limit 60 hdiutil create -ov -size "${size}m" -volname Billing -fs HFS+ -layout SPUD "$work/plain.dmg"
mkdir "$work/mounted"
retry limit 60 hdiutil attach -nobrowse -noautoopen -mountpoint "$work/mounted" "$work/plain.dmg"
limit 180 ditto "$work/disk" "$work/mounted"
disk=$(df "$work/mounted" | awk 'END { print $1 }')
retry unmount "$work/mounted"
cp "$work/plain.dmg" "$work/copy.dmg"
eject "${disk%s*}"
retry limit 180 hdiutil convert "$work/copy.dmg" -ov -format UDZO -o "$dmg"
limit 60 hdiutil verify -quiet "$dmg"

retry limit 60 hdiutil attach -readonly -nobrowse -noautoopen -mountpoint "$work/mounted" "$dmg"
codesign --verify --deep --strict "$work/mounted/Billing.app"
test -L "$work/mounted/Applications"
disk=$(df "$work/mounted" | awk 'END { print $1 }')
retry unmount "$work/mounted"
eject "${disk%s*}"
ls -lh "$dmg"
