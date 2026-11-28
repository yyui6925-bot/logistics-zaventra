#!/usr/bin/env bash
set -Eeuo pipefail
source "$(dirname -- "$0")/common.sh"
target "${1:?Usage: backup.sh production|staging}"
umask 077

require_private "$secrets/backup.cnf"
recipient="$secrets/backup-recipients.txt"
[[ -s $recipient && ! -L $recipient && $(stat -c %U:%a -- "$recipient") == root:600 ]] ||
    { echo "Install an age public recipient in $recipient first." >&2; exit 1; }
[[ -f $shared/.env && -d $shared/storage/app/private ]] || exit 1
install -d -o root -g root -m 0700 "$backup_root"
exec 8>"$base/.backup.lock"
flock -w 180 8
tmp=$(mktemp -d "$backup_root/.snapshot-XXXXXXXX")
stamp=$(date -u +%Y%m%dT%H%M%SZ)
archive="$backup_root/zaventra-$instance-$stamp.tar.age"
partial="$archive.partial"
trap 'rm -f -- "$partial"; rm -rf -- "$tmp"' EXIT
[[ ! -e $archive ]] || exit 1

mysqldump --defaults-extra-file="$secrets/backup.cnf" \
    --single-transaction --quick --no-tablespaces --set-gtid-purged=OFF --skip-lock-tables \
    --skip-add-drop-table --default-character-set=utf8mb4 "$database" > "$tmp/database.sql"
test -s "$tmp/database.sql"
tar -C "$shared" -czf "$tmp/application-private.tar.gz" .env storage/app/private
if [[ -r $base/current/.release-commit ]]; then
    cat "$base/current/.release-commit" > "$tmp/release.txt"
else
    printf 'No current release\n' > "$tmp/release.txt"
fi
(cd "$tmp" && sha256sum database.sql application-private.tar.gz release.txt > SHA256SUMS)
tar -C "$tmp" -cf - database.sql application-private.tar.gz release.txt SHA256SUMS |
    age -R "$recipient" -o "$partial"
test -s "$partial"
mv -T -- "$partial" "$archive"
find "$backup_root" -maxdepth 1 -type f -name "zaventra-$instance-*.tar.age" -mtime +14 -delete
printf 'Encrypted backup: %s\n' "$archive"
