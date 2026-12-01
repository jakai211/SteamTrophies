#!/bin/bash
set -euo pipefail

case "${1:-}" in
    [Ss][Tt][Ee][Aa][Mm][Ww][Ee][Bb]) vm=Steamweb ;;
    [Bb][Aa][Cc][Kk][Ee][Nn][Dd]) vm=Backend ;;
    [Dd][Mm][Zz]) vm=DMZ ;;
    *) echo "Usage: ./deploy.sh DMZ|Backend|SteamWeb Version#" >&2; exit 1 ;;
esac
version="${2:-}"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Use a version like 1.2.3." >&2; exit 1; }

cd "$(dirname "$0")"
source ./deploy-settings.ini
[ "$role" = "$vm" ] || { echo "This VM is $role." >&2; exit 1; }
app_dir="$(realpath -e "$app_dir")"
[[ -d "$app_dir" && "$app_dir" != / && "$PWD/" != "$app_dir/"* ]] ||
    { echo "Use a dedicated app directory outside the deployment tools." >&2; exit 1; }
read -r -a units <<< "$services"

umask 077
exec 9>.deploy.lock
flock -x 9
stage="$(mktemp -d)"
trap 'rm -rf -- "$stage"' EXIT
mkdir "$stage/app" "$stage/backup"
timeout 120s php bundleget.php download "$vm" "$version" "$stage/bundle.tar.gz"

tar -tzvf "$stage/bundle.tar.gz" > "$stage/list"
if grep -qv '^[-d]' "$stage/list"; then
    echo "Bundle contains an unsupported file type." >&2
    exit 1
fi
(umask 022; tar -xzf "$stage/bundle.tar.gz" --no-same-owner --no-same-permissions -C "$stage/app")
chmod --reference="$app_dir" "$stage/app"
rsync -a --exclude-from=bundle-excludes.txt "$app_dir/" "$stage/backup/"
if rsync -a --no-owner --no-group --delete --exclude-from=bundle-excludes.txt "$stage/app/" "$app_dir/" &&
    { [ "${#units[@]}" -eq 0 ] || systemctl restart "${units[@]}"; }; then
    printf '%s\n' "$version" > .deployed-version
    echo "Installed $vm $version."
else
    echo "Install failed. Restoring previous files." >&2
    if ! rsync -a --delete --exclude-from=bundle-excludes.txt "$stage/backup/" "$app_dir/" ||
        { [ "${#units[@]}" -gt 0 ] && ! systemctl restart "${units[@]}"; }; then
        trap - EXIT
        echo "Restore failed. Backup kept at $stage/backup." >&2
    fi
    exit 1
fi
