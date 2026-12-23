#!/bin/bash
# Build Billing-Setup.exe on Linux. Needs Python 3 with pip, curl, unzip and nsis.
#   desktop/build.sh [output folder]
set -euo pipefail

VERSION=1.0.1
PYTHON_VERSION=3.13.17
PYTHON_SHA256=dce409744b088f94c6e37ba41f8100c384c27e029e843237364c602d30d475e5

here=$(cd "$(dirname "$0")" && pwd)
mkdir -p "${1:-$here/dist}"
out=$(cd "${1:-$here/dist}" && pwd)
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

# Python for Windows, from the Python team's own NuGet package.
curl -fsSL --retry 3 -o "$work/python.zip" \
  "https://api.nuget.org/v3-flatcontainer/python/$PYTHON_VERSION/python.$PYTHON_VERSION.nupkg"
echo "$PYTHON_SHA256  $work/python.zip" | sha256sum -c --quiet
unzip -q "$work/python.zip" 'tools/*' -d "$work"
mv "$work/tools" "$work/python"

# Windows has no time zone data of its own, so tzdata is added.
python3 -m pip install -q --disable-pip-version-check --no-compile --only-binary=:all: \
  --platform win_amd64 --python-version 3.13 --target "$work/python/Lib/site-packages" --upgrade \
  -r "$here/../app/requirements-local.txt" tzdata==2025.2

git -C "$here/.." archive HEAD app | tar -x -C "$work"
rm -f "$work/app/Dockerfile" "$work/app/.dockerignore" "$work/app/.gitignore"
(cd "$work/app" && DJANGO_SECRET_KEY=build-only PYTHONDONTWRITEBYTECODE=1 \
  PYTHONPATH="$work/python/Lib/site-packages" python3 manage.py collectstatic --noinput -v0)

cp "$here/billing.ico" "$work/"
makensis -V2 -DVERSION="$VERSION" -DSOURCE="$work" -DOUTPUT="$out/Billing-Setup.exe" "$here/installer.nsi"
ls -lh "$out/Billing-Setup.exe"
