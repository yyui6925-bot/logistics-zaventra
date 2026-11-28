#!/usr/bin/env bash
set -Eeuo pipefail
export PATH=/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
umask 027

target() {
    [[ $EUID == 0 ]] || { echo 'Run on the VPS with sudo.' >&2; exit 1; }
    instance=$1
    php=/usr/bin/php8.5
    case "$instance" in
        production)
            app_user=zaventra-production; database=zaventra_pos; prefix=zv_prod
            app_url=https://pos.zaventraholdings.com
            ;;
        staging)
            app_user=zaventra-staging; database=zaventra_stage; prefix=zv_stage
            app_url=https://localhost:8443
            ;;
        *) echo 'Instance must be production or staging.' >&2; exit 2 ;;
    esac
    base=/srv/zaventra/$instance
    shared=$base/shared
    secrets=/etc/zaventra/$instance
    backup_root=/var/backups/zaventra/$instance
    builder=zaventra-build
}

approved() {
    if [[ $instance == production && ${ZAVENTRA_RELEASE_APPROVED:-} != yes ]]; then
        echo 'Production requires confirmed license, security, client acceptance, and VPS authorization.' >&2
        exit 1
    fi
}

require_private() {
    [[ -f $1 && ! -L $1 && $(stat -c %U:%a -- "$1") == root:600 ]] ||
        { echo "Expected root-owned 0600 file at $1." >&2; exit 1; }
}

app_artisan() {
    local release=$1
    shift
    runuser -u "$app_user" -- "$php" "$release/artisan" "$@"
}

switch_release() {
    local path=$1 name=$2 temp
    [[ $path == "$base/releases/"* && -d $path ]] || return 1
    temp=$(mktemp -d "$base/.link-XXXXXXXX")
    ln -s "$path" "$temp/link"
    mv -Tf -- "$temp/link" "$base/$name"
    rmdir "$temp"
}

health_url() {
    local status
    local options=(--noproxy '*' --silent --show-error --fail --max-time 10 --output /dev/null --write-out '%{http_code}')
    if [[ $instance == staging ]]; then
        options+=(--cacert "$secrets/staging-cert.pem" --resolve localhost:8443:127.0.0.1)
    else
        options+=(--resolve pos.zaventraholdings.com:443:127.0.0.1)
    fi
    status=$(curl "${options[@]}" "$app_url/up") || return 1
    [[ $status == 200 ]]
}
