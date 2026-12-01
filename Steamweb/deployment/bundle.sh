#!/bin/bash
set -euo pipefail

vm_input="${1:-}"
case "${vm_input,,}" in
    steamweb) vm=Steamweb ;;
    backend) vm=Backend ;;
    dmz) vm=DMZ ;;
    *) echo "Usage: ./bundle.sh DMZ|Backend|SteamWeb major|minor|patch" >&2; exit 1 ;;
esac
case "${2:-}" in
    major|minor|patch) patch="$2" ;;
    *) echo "Choose major, minor, or patch." >&2; exit 1 ;;
esac

source "$(dirname "$0")/deploy-settings.ini"
[ "$vm" = "$role" ] || { echo "This VM is $role." >&2; exit 1; }
app_dir="$(realpath -e "$app_dir")"
[ -d "$app_dir" ] && [ "$app_dir" != / ] || exit 1
umask 077
cd "$(dirname "$0")"
mkdir -p .bundle-outbox
upload_id="${3:-$(php -r 'echo bin2hex(random_bytes(16));')}"
[[ "$upload_id" =~ ^[a-f0-9]{32}$ ]]
archive=".bundle-outbox/$vm-$patch-$upload_id.tar.gz"

if [ "$#" -eq 2 ]; then
    tar --exclude-from=bundle-excludes.txt -czf "$archive.tmp" -C "$app_dir" .
    mv "$archive.tmp" "$archive"
fi
[ -s "$archive" ] || { echo "Retry archive is missing." >&2; exit 1; }
echo "If the upload fails, retry with ./bundle.sh $vm $patch $upload_id"
timeout 120s php bundleget.php upload "$vm" "$patch" "$archive" "$upload_id"
rm -- "$archive"
