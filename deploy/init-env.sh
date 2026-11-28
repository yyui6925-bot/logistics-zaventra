#!/usr/bin/env bash
set -Eeuo pipefail
source "$(dirname -- "$0")/common.sh"
target "${1:?Usage: init-env.sh production|staging}"
approved
umask 077

for user in "$app_user" "$builder"; do
    id "$user" >/dev/null || { echo "Create system user $user first." >&2; exit 1; }
done
install -d -o root -g root -m 0755 /srv/zaventra "$base" "$base/releases"
install -d -o root -g "$app_user" -m 0750 "$shared"
install -d -o "$app_user" -g "$app_user" -m 0750 \
    "$shared/storage" "$shared/storage/app" "$shared/storage/app/private" "$shared/storage/framework" \
    "$shared/storage/framework/cache" "$shared/storage/framework/cache/data" "$shared/storage/framework/sessions" \
    "$shared/storage/framework/views" "$shared/storage/framework/tmp" "$shared/storage/logs"
install -d -o root -g root -m 0700 "$secrets" "$backup_root"

if [[ -e $shared/.env || -e $secrets/migration.cnf || -e $secrets/backup.cnf ]]; then
    echo 'Instance configuration already exists. Keep its key and rotate credentials separately.' >&2
    exit 1
fi

admin_args=(--protocol=socket --user=root)
if [[ -n ${ZAVENTRA_MYSQL_ADMIN_CNF:-} ]]; then
    require_private "$ZAVENTRA_MYSQL_ADMIN_CNF"
    admin_args=(--defaults-extra-file="$ZAVENTRA_MYSQL_ADMIN_CNF" --protocol=socket)
fi
version=$(mysql "${admin_args[@]}" --batch --skip-column-names --execute='SELECT VERSION()')
[[ $version == 8.4.* && $version != *MariaDB* ]] || { echo 'Install MySQL 8.4 before initializing the instance.' >&2; exit 1; }
occupied=$(mysql "${admin_args[@]}" --batch --skip-column-names <<SQL
SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$database';
SELECT COUNT(*) FROM mysql.user WHERE User IN ('${prefix}_app','${prefix}_migrate','${prefix}_backup');
SQL
)
[[ $occupied == $'0\n0' ]] || { echo 'The target DB or users already exist. Inspect and recover them before retrying.' >&2; exit 1; }

runtime_password=$(openssl rand -hex 32)
migration_password=$(openssl rand -hex 32)
backup_password=$(openssl rand -hex 32)
key=$(openssl rand -base64 32)
mysql "${admin_args[@]}" <<SQL
CREATE DATABASE $database CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER '${prefix}_app'@'127.0.0.1' IDENTIFIED BY '$runtime_password';
CREATE USER '${prefix}_migrate'@'127.0.0.1' IDENTIFIED BY '$migration_password';
CREATE USER '${prefix}_backup'@'127.0.0.1' IDENTIFIED BY '$backup_password';
GRANT SELECT, INSERT, UPDATE, DELETE ON $database.* TO '${prefix}_app'@'127.0.0.1';
GRANT ALL PRIVILEGES ON $database.* TO '${prefix}_migrate'@'127.0.0.1';
GRANT SELECT, SHOW VIEW, TRIGGER ON $database.* TO '${prefix}_backup'@'127.0.0.1';
SQL

write_client() {
    local file=$1 username=$2 password=$3
    cat > "$file" <<INI
[client]
host=127.0.0.1
port=3306
protocol=tcp
user=$username
password=$password
INI
    chmod 0600 "$file"
}
write_client "$secrets/migration.cnf" "${prefix}_migrate" "$migration_password"
write_client "$secrets/backup.cnf" "${prefix}_backup" "$backup_password"
cat > "$shared/.env" <<ENV
APP_NAME="Zaventra Holdings"
APP_ENV=$instance
APP_DEBUG=false
APP_KEY=base64:$key
APP_URL=$app_url
APP_MAINTENANCE_DRIVER=file

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=$database
DB_USERNAME=${prefix}_app
DB_PASSWORD=$runtime_password

SESSION_DRIVER=database
SESSION_COOKIE=zaventra_${instance}_session
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax
SESSION_LIFETIME=120
SESSION_DOMAIN=null
CACHE_STORE=database
CACHE_PREFIX=zaventra_${instance}_
QUEUE_CONNECTION=database
FILESYSTEM_DISK=local
MAIL_MAILER=array
LOG_CHANNEL=daily
LOG_LEVEL=warning
LOG_DAILY_DAYS=14
ENV
chown root:"$app_user" "$shared/.env"
chmod 0640 "$shared/.env"
echo "Initialized $instance with separate runtime, migration and backup accounts."
