#!/bin/bash
# Install Billing-Setup.dmg on a Mac, make and print a bill, reinstall and remove it.
#   desktop/mac/test.sh Billing-Setup.dmg
set -uo pipefail

dmg=$1
here=$(cd "$(dirname "$0")" && pwd)
app=/Applications/Billing.app
data=$HOME/BillingData
work=$(mktemp -d)

check() {
  local name=$1; shift
  if "$@"; then echo "::notice::passed: $name"; return; fi
  tail -40 "$data/billing.log" "$work"/*.txt 2>/dev/null
  ls -la "$work"
  picture failed
  echo "::error::$name"
  exit 1
}
wait_for() { for _ in $(seq "$1"); do "${@:2}" && return; sleep 1; done; return 1; }
page() { curl -fsL http://127.0.0.1:8000/ 2>/dev/null | grep -q "$1"; }
stopped() { ! pgrep -f "$app" >/dev/null; }
window() { swift "$work/windows.swift" | grep -q .; }
install() {
  hdiutil attach -quiet -nobrowse -mountpoint "$work/disk" "$dmg" &&
    rm -rf "$app" && cp -R "$work/disk/Billing.app" /Applications/ && hdiutil detach -quiet "$work/disk"
}
picture() {
  screencapture -x -t jpg "$work/$1.jpg" && sips -Z 1000 -s formatOptions 45 "$work/$1.jpg" >/dev/null &&
    echo "picture $1 $(base64 -i "$work/$1.jpg" | tr -d '\n')"
}
pdf() { [ -s "$work/$1" ] && echo "picture-pdf $1 $(base64 -i "$work/$1" | tr -d '\n')"; }

cat > "$work/windows.swift" <<'S'
import CoreGraphics
for w in CGWindowListCopyWindowInfo([.optionOnScreenOnly], kCGNullWindowID) as? [[String: Any]] ?? []
where w["kCGWindowOwnerName"] as? String == "Billing" && w["kCGWindowLayer"] as? Int == 0 { print("window") }
S

check 'installs' install
check 'signature is whole' codesign --verify --deep --strict "$app"
(cd "$app/Contents/Resources/app" && DJANGO_SECRET_KEY=test PYTHONDONTWRITEBYTECODE=1 PYTHONPATH=../packages \
  "../python-$(uname -m)/bin/python3" manage.py test billing > "$work/tests.txt" 2>&1)
check 'automated tests on this Mac' test $? -eq 0
tail -4 "$work/tests.txt"

open "$app"
check 'opens' wait_for 60 page 'Set up your billing'
check 'own window' wait_for 30 window
sleep 3; picture first
osascript -e 'tell application "Billing" to quit'
check 'stops when closed' wait_for 30 stopped
check 'data saved' test -s "$data/db.sqlite3"

BILLING_TEST_SCRIPT="$here/test.js" BILLING_TEST_FOLDER="$work" "$app/Contents/MacOS/Billing" > "$work/app.txt" 2>&1 &
pid=$!
check 'makes a bill in the window' wait_for 60 grep -q 'bill saved' "$work/app.txt"
cat "$work/app.txt"
check 'prints an A4 bill' wait_for 40 test -s "$work/a4.pdf"
check 'prints a receipt' wait_for 40 test -s "$work/receipt.pdf"
check 'downloads a file' wait_for 20 test -s "$work/items.csv"
sleep 2; picture bill; pdf a4.pdf; pdf receipt.pdf
kill -9 $pid
check 'server stops even after a crash' wait_for 30 stopped

check 'installs over an old version' install
open "$app"
check 'opens again and asks to sign in or shows billing' wait_for 60 page 'assword'
check 'made a backup' test -n "$(ls "$data/backups")"
osascript -e 'tell application "Billing" to quit'
check 'stops again' wait_for 30 stopped
check 'app did not change itself' codesign --verify --deep --strict "$app"
rm -rf "$app"
check 'keeps the bills' test -s "$data/db.sqlite3"
