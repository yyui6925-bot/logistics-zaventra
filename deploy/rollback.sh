#!/usr/bin/env bash
set -Eeuo pipefail
source "$(dirname -- "$0")/common.sh"
target "${1:?Usage: rollback.sh production|staging}"
approved
exec 9>"$base/.release.lock"
flock -n 9
[[ ! -e $base/.schema-review-required ]] || { echo "An interrupted migration requires schema review. See DEPLOYMENT.md." >&2; exit 1; }
active=$(realpath -e -- "$base/current")
previous=$(realpath -e -- "$base/previous")
for release in "$active" "$previous"; do
    [[ $release == "$base/releases/"* && -f $release/.release-commit && -f $release/artisan ]] || exit 1
done
[[ $active != "$previous" ]] || exit 1

# A code-only rollback never attempts to reverse any database migrations.
if ! diff -qr -- "$active/database/migrations" "$previous/database/migrations" >/dev/null; then
    echo 'Migration files differ. Keep maintenance active and use the reviewed database recovery procedure in DEPLOYMENT.md.' >&2
    exit 1
fi

app_artisan "$active" down --retry=60
for service in "zaventra-worker@$instance.service" "zaventra-schedule@$instance.timer"; do
    if systemctl is-active --quiet "$service"; then systemctl stop "$service"; fi
done
sleep 65
bash "$(dirname -- "$0")/backup.sh" "$instance"
app_artisan "$previous" config:cache
app_artisan "$previous" pos:check-deployment "$instance"
switch_release "$previous" current
switch_release "$active" previous
systemctl reload php8.5-fpm
app_artisan "$previous" up
if ! health_url; then
    app_artisan "$previous" down --retry=60
    exit 1
fi
for service in "zaventra-worker@$instance.service" "zaventra-schedule@$instance.timer"; do
    if systemctl is-enabled --quiet "$service"; then systemctl restart "$service"; fi
done
echo 'Previous release active. Database contents and schema were preserved.'
