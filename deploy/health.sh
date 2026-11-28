#!/usr/bin/env bash
set -Eeuo pipefail
source "$(dirname -- "$0")/common.sh"
target "${1:?Usage: health.sh production|staging}"
for service in nginx php8.5-fpm mysql; do systemctl is-active --quiet "$service"; done
app_artisan "$base/current" pos:check-deployment "$instance"
health_url
echo "$instance HTTPS and database checks passed."
