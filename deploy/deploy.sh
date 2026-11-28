#!/usr/bin/env bash
set -Eeuo pipefail
source "$(dirname -- "$0")/common.sh"
target "${1:?Usage: deploy.sh production|staging /absolute/path/to/repo git-ref}"
approved
repo=$(realpath -- "${2:?Pass an absolute path to the reviewed private repository}")
ref=${3:?Pass the reviewed tag or commit}
commit=$(git -c safe.directory="$repo" -C "$repo" rev-parse --verify --end-of-options "$ref^{commit}")
[[ $commit =~ ^[[:xdigit:]]{40}$ ]] || exit 1
[[ -f $shared/.env && ! -L $shared/.env && -d $shared/storage ]] || { echo 'Initialize the instance first.' >&2; exit 1; }
require_private "$secrets/migration.cnf"
exec 9>"$base/.release.lock"
flock -n 9 || { echo 'Another release operation holds the lock.' >&2; exit 1; }

review="$base/.schema-review-required"
[[ ! -e $review ]] || { echo 'An interrupted migration requires schema review. See DEPLOYMENT.md.' >&2; exit 1; }
nginx -t
systemctl is-active --quiet php8.5-fpm

"$php" -r 'foreach (["curl","dom","fileinfo","gd","intl","mbstring","openssl","pdo_mysql","xml","zip"] as $ext) if (!extension_loaded($ext)) { fwrite(STDERR,"Missing PHP extension: ".$ext.PHP_EOL); exit(1); }'
node -e 'const [major,minor]=process.versions.node.split(".").map(Number); if (major<22 || (major===22 && minor<12)) process.exit(1);'
old=$(readlink -f -- "$base/current" || true)
[[ -L $base/current ]] || old=
[[ -z $old || ( $old == "$base/releases/"* && -f $old/artisan ) ]] || exit 1
candidate=$(mktemp -d "$base/releases/$(date -u +%Y%m%dT%H%M%SZ)-${commit:0:12}-XXXXXXXX")
maintenance=0
trap 'rc=$?; if ((rc)); then printf "Release failed. Candidate: %s\n" "$candidate" >&2; if ((maintenance)); then echo "Instance remains in maintenance. Check migrations and the backup before recovery." >&2; fi; fi' EXIT

chown "$builder:$builder" "$candidate"
git -c safe.directory="$repo" -C "$repo" archive "$commit" |
    runuser -u "$builder" -- tar -xf - -C "$candidate"
runuser -u "$builder" -- bash -c '
    set -Eeuo pipefail
    cd "$1"
    /usr/bin/php8.5 /usr/local/bin/composer validate --no-check-publish
    /usr/bin/php8.5 /usr/local/bin/composer audit --locked --no-dev
    /usr/bin/php8.5 /usr/local/bin/composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader
    /usr/bin/php8.5 /usr/local/bin/composer check-platform-reqs --no-dev
    npm ci --include=dev --ignore-scripts --no-audit
    npm audit
    npm run build
    test -s public/build/manifest.json
    rm -rf -- node_modules
' bash "$candidate"
printf '%s\n' "$commit" > "$candidate/.release-commit"

# Maintenance uses shared storage. On an initial release create it before serving traffic.
if [[ -n $old ]]; then
    app_artisan "$old" down --retry=60
    maintenance=1
    for service in "zaventra-worker@$instance.service" "zaventra-schedule@$instance.timer"; do
        if systemctl is-active --quiet "$service"; then systemctl stop "$service"; fi
    done
    sleep 65
    bash "$(dirname -- "$0")/backup.sh" "$instance"
fi

migration_user=$(awk -F= '$1=="user"{print $2}' "$secrets/migration.cnf")
migration_password=$(awk -F= '$1=="password"{print $2}' "$secrets/migration.cnf")
[[ $migration_user == "${prefix}_migrate" && $migration_password =~ ^[0-9a-f]{64}$ ]] || exit 1
if [[ -z $old ]] || ! diff -qr -- "$old/database/migrations" "$candidate/database/migrations" >/dev/null; then
    printf '%s\n' "$commit" > "$review"
fi
printf '%s\n%s\n'  "$migration_user" "$migration_password" |
    runuser -u "$builder" -- bash -c '
        set -Eeuo pipefail
        read -r DB_USERNAME
        read -r DB_PASSWORD
        export DB_USERNAME DB_PASSWORD
        export APP_ENV="$2" APP_DEBUG=false DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE="$3"
        cd "$1"
        /usr/bin/php8.5 artisan migrate --force --no-interaction
    ' bash "$candidate" "$instance" "$database"
unset migration_password

rm -rf -- "$candidate/storage"
ln -s "$shared/storage" "$candidate/storage"
ln -s "$shared/.env" "$candidate/.env"
chown -hR root:"$app_user" "$candidate"
find "$candidate" -type d -exec chmod 0751 {} +
find "$candidate" -type f -exec chmod 0640 {} +
find "$candidate/public" -type d -exec chmod 0755 {} +
find "$candidate/public" -type f -exec chmod 0644 {} +
chown -R "$app_user:$app_user" "$candidate/bootstrap/cache"
chmod 0750 "$candidate/bootstrap/cache"

app_artisan "$candidate" config:cache
app_artisan "$candidate" pos:check-deployment "$instance"
app_artisan "$candidate" migrate:status --no-interaction
app_artisan "$candidate" down --retry=60
maintenance=1
if [[ -n $old ]]; then switch_release "$old" previous; fi
switch_release "$candidate" current
systemctl reload php8.5-fpm
app_artisan "$candidate" up
if ! health_url; then
    app_artisan "$candidate" down --retry=60
    echo 'HTTPS health check failed after cutover.' >&2
    exit 1
fi
rm -f -- "$review"
maintenance=0
for service in "zaventra-worker@$instance.service" "zaventra-schedule@$instance.timer"; do
    if systemctl is-enabled --quiet "$service"; then systemctl restart "$service"; fi
done
echo "Released $commit to $instance."
