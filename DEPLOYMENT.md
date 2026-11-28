# Zaventra Courier POS deployment

This runbook is for an authorized, dedicated Ubuntu 24.04 LTS VPS. Prepare and test staging with fictional data first. Before opening production, obtain written confirmation of the upstream commercial license and required copyright notices, the security review, client acceptance and hardware checks, DNS and VPS access, and the release window. Keep the repository and build artifacts private. The proposed production address is **https://pos.zaventraholdings.com**. Staging is available only through SSH.

Commands use Bash unless marked otherwise. On Windows, use a WSL Ubuntu terminal or another Bash shell on your workstation. On the VPS, sign in as a named administrator with `sudo`. Leave the original SSH session open while changing network settings. Use a private transfer method for approved source. Never paste passwords, private keys, `.env` contents, or customer information into chat, screenshots, or tickets.

| Component | Configuration |
| --- | --- |
| OS and web | Ubuntu 24.04 LTS, Nginx, TLS 1.2/1.3, Laravel's `public` directory |
| PHP and build | PHP 8.5 CLI and FPM, Composer 2, Node 22 LTS (at least 22.12) |
| Database | Oracle MySQL 8.4, bound to loopback, separate staging and production accounts |
| App files | Immutable release directories under `/srv/zaventra/<environment>/releases`, with shared private storage and environment |
| Backups | Encrypted daily snapshot, plus a pre-update snapshot. Keep an approved off-server copy and test restoration. |

The checked-in lockfile requires PHP **8.4.1 or later**. This guide uses PHP 8.5 consistently throughout. The application requires Git-tracked dependency lockfiles, storage and cache write access, and PHP GD for Code 128 labels. The existing MySQL regression suite covers shipment, payment, reporting and counter concurrency. The commands below still require a first rehearsal on Ubuntu.

## 1. Workstation and SSH access

On your workstation, have the VPS administrator create a named sudo user and install your existing SSH public key via the provider console. If you need a key, generate one and enter a passphrase when prompted.

```bash
ssh-keygen -t ed25519 -a 64
read -rp 'VPS IPv4 address: ' VPS_IP
read -rp 'Named SSH login: ' VPS_USER
ssh "$VPS_USER@$VPS_IP"
```

Verify the server host-key fingerprint through the provider console before accepting it in SSH. On the VPS, install security updates and prerequisites. Start on a fresh server without an existing web or database deployment.

```bash
. /etc/os-release
test "$ID:$VERSION_ID" = 'ubuntu:24.04'
sudo apt update
sudo apt upgrade
sudo apt install -y nginx ufw unattended-upgrades ca-certificates curl git unzip rsync \
  openssl age software-properties-common certbot
sudo systemctl enable --now unattended-upgrades
sudo chmod 0755 /srv
```

On the VPS, allow SSH from your administration IP or VPN range before enabling the firewall. If the provider has a network firewall, apply the same restriction there. Change port 22 in the rule if your SSH service uses another port.

```bash
read -rp 'Approved SSH source CIDR, such as your public IPv4 followed by /32: ' ADMIN_CIDR
sudo ufw default deny incoming
sudo ufw default allow outgoing
sudo ufw allow from "$ADMIN_CIDR" to any port 22 proto tcp
sudo ufw enable
sudo ufw status verbose
```

Open a second workstation SSH session with your key. Confirm `sudo -v` works and the provider console can recover the machine. On the VPS, after both checks, configure SSH and open a fresh test session again before closing the first session.

```bash
printf '%s\n' 'PermitRootLogin no' 'PasswordAuthentication no' \
  'KbdInteractiveAuthentication no' 'PubkeyAuthentication yes' |
  sudo tee /etc/ssh/sshd_config.d/00-zaventra-security.conf >/dev/null
sudo sshd -t
sudo sshd -T | grep -E '^(permitrootlogin|passwordauthentication|kbdinteractiveauthentication|pubkeyauthentication) '
sudo systemctl reload ssh
```

The only public ports added later are TCP 80 and 443. Keep MySQL 3306, MySQL X 33060 and staging 8443 closed externally. Apply Ubuntu updates and schedule reboots during approved maintenance. Keep PHP PPA, Oracle MySQL, Node and Composer on a separate reviewed patch schedule. [Ubuntu OpenSSH guide](https://ubuntu.com/server/docs/service-openssh/)

## 2. VPS runtime and build tools

On the VPS, approve the PHP package source with the server owner and install the CLI, FPM and required extensions. Review the package origins before accepting installation.

```bash
sudo add-apt-repository ppa:ondrej/php
sudo apt update
apt-cache policy php8.5-cli php8.5-fpm
sudo apt install -y php8.5-{cli,fpm,common,opcache,bcmath,curl,gd,intl,mbstring,mysql,xml,zip}
sudo systemctl enable --now php8.5-fpm nginx
php8.5 -v
php8.5 -m
```

On your workstation, download the current Ubuntu/Debian MySQL APT repository setup package from Oracle. Verify its publisher checksum or signature before copying it to the VPS. On the VPS, enter the absolute path to that downloaded `.deb`. In the package menu select **MySQL Server & Cluster → mysql-8.4-lts → OK**. Use a unique MySQL root password if the installer requests one and store it in the approved secret manager.

```bash
read -erp 'Absolute path to your verified Oracle mysql-apt-config .deb: ' MYSQL_APT_DEB
test -f "$MYSQL_APT_DEB"
sudo apt install "$MYSQL_APT_DEB"
sudo apt update
apt-cache policy mysql-community-server mysql-server
sudo apt install -y mysql-server
sudo systemctl enable --now mysql
sudo mysql --protocol=socket --user=root --execute='SELECT VERSION();'
```

If root uses a password, append `--password` without a value to the final command and type it at the prompt. Confirm the version begins with `8.4.`. Keep the Oracle signed repository enabled. [Oracle MySQL APT repository download](https://dev.mysql.com/downloads/repo/apt/) · [Oracle 8.4 APT installation guide](https://dev.mysql.com/doc/refman/8.4/en/linux-installation-apt-repo.html)

On the VPS, install Composer 2 using its official installer and SHA384 verification, run as your named administrator. The final install command copies only the verified result into the system path.

```bash
(
  set -euo pipefail
  tmp=$(mktemp -d)
  trap 'rm -rf -- "$tmp"' EXIT
  cd "$tmp"
  curl -fsSLo composer-setup.php https://getcomposer.org/installer
  expected=$(curl -fsSL https://composer.github.io/installer.sig)
  printf '%s  composer-setup.php\n' "$expected" | sha384sum --check
  php8.5 composer-setup.php --2 --filename=composer
  sudo install -o root -g root -m 0755 composer /usr/local/bin/composer
)
php8.5 /usr/local/bin/composer --version
```

On the VPS, use the approved current Node 22 release from Node.js. The block selects the latest available Node 22 patch and verifies its archive against the publisher's SHA256 manifest. Record the printed version and use the same version when rehearsing the release. For environments requiring signed artifact verification, verify the signed manifest using the Node release keys before installation.

```bash
(
  set -euo pipefail
  tmp=$(mktemp -d)
  trap 'rm -rf -- "$tmp"' EXIT
  cd "$tmp"
  case "$(dpkg --print-architecture)" in
    amd64) node_arch=x64 ;;
    arm64) node_arch=arm64 ;;
    *) echo 'Use a supported amd64 or arm64 VPS.' >&2; exit 1 ;;
  esac
  curl -fsSLo index.tab https://nodejs.org/dist/index.tab
  release=$(awk '$1 ~ /^v22\./ {print $1; exit}' index.tab)
  [[ $release =~ ^v22\.[0-9]+\.[0-9]+$ ]]
  archive="node-$release-linux-$node_arch.tar.xz"
  curl -fsSLo "$archive" "https://nodejs.org/dist/$release/$archive"
  curl -fsSLo SHASUMS256.txt "https://nodejs.org/dist/$release/SHASUMS256.txt"
  awk -v archive="$archive" '$2 == archive { print; found=1 } END { if (!found) exit 1 }' \
    SHASUMS256.txt | sha256sum --check
  sudo install -d -m 0755 /opt/nodejs
  sudo tar --extract --xz --file "$archive" --directory /opt/nodejs --no-same-owner
  for binary in node npm npx; do
    sudo ln -sfn "/opt/nodejs/${archive%.tar.xz}/bin/$binary" "/usr/local/bin/$binary"
  done
)
node --version
npm --version
```

[Composer installer verification](https://getcomposer.org/doc/faqs/how-to-install-composer-programmatically.md) · [Node.js downloads](https://nodejs.org/en/download) · [Node.js release signature instructions](https://github.com/nodejs/node/blob/main/doc/contributing/releases.md)

## 3. Private source and host configuration

On the VPS, use a privately transferred, reviewed **Git checkout** that includes this runbook and the `deploy/` directory. Work from a committed release. Select an immutable commit SHA that was reviewed and tested. Review the current changes and commit them in your private repository first if they have been delivered as working-tree changes.

```bash
read -erp 'Absolute path of the private Git checkout on this VPS: ' REPO
cd "$REPO"
git status --short
git log -1 --oneline
RELEASE=$(git rev-parse HEAD)
git show --stat "$RELEASE"
```

On the VPS, from that checkout, install the root-owned operations scripts and distinct, non-login users. Running these setup commands a second time keeps existing users.

```bash
for instance in production staging; do
  id "zaventra-$instance" >/dev/null 2>&1 ||
    sudo useradd --system --user-group --no-create-home --shell /usr/sbin/nologin "zaventra-$instance"
done
id zaventra-build >/dev/null 2>&1 ||
  sudo useradd --system --user-group --create-home --home-dir /var/lib/zaventra-build \
    --shell /usr/sbin/nologin zaventra-build
sudo install -d -o root -g root -m 0755 /usr/local/lib/zaventra
sudo install -o root -g root -m 0755 deploy/*.sh /usr/local/lib/zaventra/
sudo install -o root -g root -m 0644 deploy/systemd/* /etc/systemd/system/
sudo systemctl daemon-reload
sudo install -o root -g root -m 0644 deploy/mysql/loopback.cnf /etc/mysql/conf.d/zaventra.cnf
sudo mysqld --validate-config
sudo systemctl restart mysql
sudo ss -lntp | grep -E ':(3306|33060)\b'
```

Expected MySQL listener is `127.0.0.1:3306` only. On the VPS, if MySQL root authenticates with a password, create this root-only client file with `sudoedit`. Use the existing password from your secret manager. Skip this file for socket-based authentication and omit `ZAVENTRA_MYSQL_ADMIN_CNF=...` from commands later.

```bash
sudo install -o root -g root -m 0600 /dev/null /root/.zaventra-mysql-admin.cnf
sudoedit /root/.zaventra-mysql-admin.cnf
```

```ini
[client]
user=root
password="ENTER_THE_EXISTING_MYSQL_ROOT_PASSWORD_HERE"
protocol=socket
```

Escape any literal double quote or backslash in a quoted option-file value with a backslash. Test without printing secrets.

```bash
sudo mysql --defaults-extra-file=/root/.zaventra-mysql-admin.cnf --execute='SELECT VERSION();'
```

On the VPS, from the checkout, install shared web config and private staging only. On a dedicated newly installed Nginx VPS, remove the default site symlink if present.

```bash
sudo install -m 0644 deploy/nginx/log-format.conf /etc/nginx/conf.d/zaventra-log-format.conf
for instance in staging production; do
  sed "s/@INSTANCE@/$instance/g" deploy/nginx/fastcgi.conf |
    sudo tee "/etc/nginx/snippets/zaventra-$instance-fastcgi.conf" >/dev/null
done
if sudo test -L /etc/nginx/sites-enabled/default; then
  sudo unlink /etc/nginx/sites-enabled/default
fi
```

## 4. Install and verify isolated staging

On the VPS, initialize staging. If you created the password option file, add the indicated environment variable as shown.

```bash
sudo bash /usr/local/lib/zaventra/init-env.sh staging
# Password-based MySQL root alternative
# sudo env ZAVENTRA_MYSQL_ADMIN_CNF=/root/.zaventra-mysql-admin.cnf bash /usr/local/lib/zaventra/init-env.sh staging
```

This creates distinct random MySQL credentials for the staging app, migration, and backup accounts. The app user can read and write records in its schema. Only the migration user can alter the schema. The local backup user has read and dump privileges. The app key and runtime password live in the shared `.env` with restricted access. Preserve `APP_KEY` across normal updates. Never copy the Windows/local `.env`, demo passwords, plaintext database backups, or production data into staging.

On the VPS, from the checkout, create a staging-only certificate and enable the loopback site and FPM pool.

```bash
sudo openssl req -x509 -newkey rsa:3072 -noenc -days 90 -subj '/CN=localhost' \
  -addext 'subjectAltName=DNS:localhost' \
  -keyout /etc/zaventra/staging/staging-key.pem -out /etc/zaventra/staging/staging-cert.pem
sudo chmod 0600 /etc/zaventra/staging/staging-key.pem
sudo openssl x509 -in /etc/zaventra/staging/staging-cert.pem -noout -fingerprint -sha256
sed 's/@INSTANCE@/staging/g' deploy/php-fpm/pool.conf |
  sudo tee /etc/php/8.5/fpm/pool.d/zaventra-staging.conf >/dev/null
sudo install -m 0644 deploy/nginx/staging.conf /etc/nginx/sites-available/zaventra-staging
sudo ln -sfn /etc/nginx/sites-available/zaventra-staging /etc/nginx/sites-enabled/zaventra-staging
sudo /usr/sbin/php-fpm8.5 -t
sudo nginx -t
sudo systemctl restart php8.5-fpm
sudo systemctl reload nginx
sudo ss -lntp | grep ':8443'
```

Expected staging listener is only `127.0.0.1:8443`. Regenerate the certificate before expiry and repeat fingerprint verification. The separate SSH tunnel is the only planned path to the staging site.

On a trusted recovery workstation with `age` installed, generate a recovery identity for staging and keep it offline in approved encrypted storage. The private identity file must remain with authorized recovery operators.

```bash
umask 077
age-keygen -o zaventra-staging-backup.key
age-keygen -y zaventra-staging-backup.key
```

On the VPS, supply only the printed **public recipient** (starts with `age1`), then deploy the reviewed commit. This build runs Composer and npm as an unprivileged builder, compiles checked-in source, and executes migrations with the separate schema user.

```bash
read -rp 'Staging backup public age recipient: ' AGE_RECIPIENT
printf '%s\n' "$AGE_RECIPIENT" | sudo tee /etc/zaventra/staging/backup-recipients.txt >/dev/null
sudo chmod 0600 /etc/zaventra/staging/backup-recipients.txt
unset AGE_RECIPIENT
sudo bash /usr/local/lib/zaventra/deploy.sh staging "$REPO" "$RELEASE"
sudo bash /usr/local/lib/zaventra/health.sh staging
sudo -u zaventra-staging php8.5 /srv/zaventra/staging/current/artisan pos:seed-staging
sudo systemctl enable --now zaventra-backup@staging.timer zaventra-health@staging.timer
sudo systemctl start zaventra-backup@staging.service
```

The seeder prompts for a new demo password without echoing it. Keep it in your private password manager. Use the fictional logins listed in the local setup documentation. A public hostname, a production database or a populated staging company causes this seeder to refuse to run.

In a new workstation terminal, reopen your SSH variables if needed. Forward port 8443 to loopback only, and separately obtain the staging certificate over the authenticated SSH connection.

```bash
ssh -N -o ExitOnForwardFailure=yes -L 127.0.0.1:8443:127.0.0.1:8443 "$VPS_USER@$VPS_IP"
```

```bash
ssh "$VPS_USER@$VPS_IP" 'sudo cat /etc/zaventra/staging/staging-cert.pem' > zaventra-stage-cert.pem
openssl x509 -in zaventra-stage-cert.pem -noout -fingerprint -sha256
curl --fail --cacert zaventra-stage-cert.pem https://localhost:8443/up
```

Compare the certificate fingerprint with the value you recorded on the authenticated VPS session. Open **https://localhost:8443** in a dedicated test browser profile using a certificate exception for the verified staging certificate where supported. Keep normal browser verification in place for all other sites. Rehearse sign-in, user and branch permissions, rate calculation, booking, duplicate submission, payment and reversal, printed receipts and barcode labels, inventory transfer, and sales and monthly reporting. Test the client's planned USB keyboard-style barcode scanner and A4/thermal printers locally before acceptance. Rehearse a staged update and backup restore before scheduling public access.

## 5. Authorize and install production

Use this section after the opening approvals have been recorded. On the trusted recovery workstation, generate a separate production `age` key as in section 4, with filename `zaventra-production-backup.key`. Store the protected recovery identity offline and verify that the backup owners can retrieve it.

On the VPS, from the reviewed checkout, initialize production, install its FPM pool, then enter the **production public age recipient**.

```bash
sudo env ZAVENTRA_RELEASE_APPROVED=yes bash /usr/local/lib/zaventra/init-env.sh production
# Password-based MySQL root alternative
# sudo env ZAVENTRA_RELEASE_APPROVED=yes ZAVENTRA_MYSQL_ADMIN_CNF=/root/.zaventra-mysql-admin.cnf bash /usr/local/lib/zaventra/init-env.sh production
sed 's/@INSTANCE@/production/g' deploy/php-fpm/pool.conf |
  sudo tee /etc/php/8.5/fpm/pool.d/zaventra-production.conf >/dev/null
sudo /usr/sbin/php-fpm8.5 -t
sudo systemctl restart php8.5-fpm
read -rp 'Production backup public age recipient: ' AGE_RECIPIENT
printf '%s\n' "$AGE_RECIPIENT" | sudo tee /etc/zaventra/production/backup-recipients.txt >/dev/null
sudo chmod 0600 /etc/zaventra/production/backup-recipients.txt
unset AGE_RECIPIENT
```

The initializer sets `APP_ENV=production`, `APP_DEBUG=false`, a fresh encryption key, database-backed sessions and isolated session cookies with encryption, HTTPS-only, HttpOnly, host-only and SameSite Lax. The debug setting is also forced off by application configuration outside local development. The environment includes no demo login or hardcoded currency or tax values. Outbound mail is disabled by the array transport. Verify the configured workflows and any future approved mail requirements before changing it.

In the approved DNS control panel, add the production A record pointing to the VPS IPv4. Publish an AAAA record only if IPv6 reaches this same VPS and its firewall. The following opens public access to the ACME challenge on port 80. On the VPS, prepare the challenge site, enable it and request the certificate.

```bash
getent ahosts pos.zaventraholdings.com
sudo install -d -m 0755 /var/www/zaventra-acme
sudo install -m 0644 deploy/nginx/production-acme.conf /etc/nginx/sites-available/zaventra-production
sudo ln -sfn /etc/nginx/sites-available/zaventra-production /etc/nginx/sites-enabled/zaventra-production
sudo nginx -t
sudo systemctl reload nginx
sudo ufw allow 80/tcp
read -rp 'Approved certificate renewal contact email: ' ACME_EMAIL
sudo certbot certonly --webroot -w /var/www/zaventra-acme \
  --cert-name pos.zaventraholdings.com --agree-tos -m "$ACME_EMAIL" -d pos.zaventraholdings.com
```

On the VPS, enable the HTTPS site while port 443 remains closed at the firewall. Set up automatic renewal and test it. Network challenge validation requires port 80 to remain reachable.

```bash
sudo install -m 0644 deploy/nginx/production.conf /etc/nginx/sites-available/zaventra-production
sudo nginx -t
sudo systemctl reload nginx
sudo install -d -m 0755 /etc/letsencrypt/renewal-hooks/deploy
printf '%s\n' '#!/bin/sh' 'exec systemctl reload nginx' |
  sudo tee /etc/letsencrypt/renewal-hooks/deploy/zaventra-nginx >/dev/null
sudo chmod 0755 /etc/letsencrypt/renewal-hooks/deploy/zaventra-nginx
sudo systemctl enable --now certbot.timer
sudo certbot renew --dry-run
```

[Certbot webroot and automated renewal](https://eff-certbot.readthedocs.io/en/stable/using.html)

On the VPS, deploy with port 443 still closed publicly. The release tool checks HTTPS through loopback and validates database capability and Laravel configuration.

```bash
sudo env ZAVENTRA_RELEASE_APPROVED=yes bash /usr/local/lib/zaventra/deploy.sh production "$REPO" "$RELEASE"
sudo bash /usr/local/lib/zaventra/health.sh production
sudo -u zaventra-production php8.5 /srv/zaventra/production/current/artisan migrate:status
read -rp 'Approved administrator email: ' ADMIN_EMAIL
read -rp 'Administrator display name: ' ADMIN_NAME
read -rp 'Approved two-letter country code: ' COMPANY_COUNTRY
sudo -u zaventra-production php8.5 /srv/zaventra/production/current/artisan pos:provision-admin \
  "$ADMIN_EMAIL" --name="$ADMIN_NAME" --country="$COMPANY_COUNTRY"
sudo systemctl enable --now zaventra-backup@production.timer zaventra-health@production.timer
sudo systemctl start zaventra-backup@production.service
```

Choose a unique password when prompted and store it in the company's secret manager. Currency is fixed to USDT. This CLI can create the first company and administrator only on an empty production instance. Create other accounts through the application with approved roles and branches. Sign in privately before opening the firewall. One option is a workstation SSH SOCKS tunnel and a dedicated browser configured to use it.

```bash
# Workstation
ssh -N -o ExitOnForwardFailure=yes -D 127.0.0.1:1080 "$VPS_USER@$VPS_IP"
# VPS, confirm the app responds before opening the port
curl --fail --resolve pos.zaventraholdings.com:443:127.0.0.1 https://pos.zaventraholdings.com/up
```

For an initial private browser check, the workstation can instead use a local HTTPS port-forward and temporary hostname mapping after confirming the exact client setup. Confirm approved branches, routing/taxes, tariffs and legacy shipment entry defaults, payment methods, documentation checklist, and user access. Keep public access closed until the release owner signs off. On the VPS, after sign-off, open HTTPS and confirm firewall state.

```bash
sudo ufw allow 443/tcp
sudo ufw status verbose
```

On a workstation, verify public HTTPS, redirection, and restricted paths. The cookie check masks values before displaying headers.

```bash
curl -fsS https://pos.zaventraholdings.com/up
curl -sSI http://pos.zaventraholdings.com/login | grep -i '^location:'
curl -sS -o /dev/null -w '%{http_code}\n' https://pos.zaventraholdings.com/.env
curl -sS -o /dev/null -w '%{http_code}\n' https://pos.zaventraholdings.com/composer.json
curl -fsS -D - -o /dev/null https://pos.zaventraholdings.com/login |
  sed -nE 's/^(set-cookie:[^=]+=)[^;]*/\1[redacted]/Ip'
```

Expect a successful health response, HTTPS redirection and 403 or 404 for the private paths. The session cookie should include Secure, HttpOnly and SameSite=Lax with no Domain attribute. Verify the login and tracking pages using test references or an authorized acceptance process. Review finalized business settings before handling customer parcels.

## 6. Background tasks, logs and monitoring

On the VPS, the shipped Laravel app has no scheduled business tasks or active queued consumers. Leave those units disabled initially. Confirm what a release schedules. Enable a unit only when its feature ships and is exercised in staging. Database queue settings and failed jobs are already supported.

```bash
INSTANCE=staging
sudo -u "zaventra-$INSTANCE" php8.5 "/srv/zaventra/$INSTANCE/current/artisan" schedule:list
sudo -u "zaventra-$INSTANCE" php8.5 "/srv/zaventra/$INSTANCE/current/artisan" queue:failed
# If a reviewed release adds scheduled tasks
# sudo systemctl enable --now "zaventra-schedule@$INSTANCE.timer"
# If a reviewed release adds queued jobs
# sudo systemctl enable --now "zaventra-worker@$INSTANCE.service"
```

Use the built-in status checks and daily logs. Set `INSTANCE=production` after it is enabled. Arrange an approved recipient or internal monitoring system to alert an owner on backup failure, health failure, HTTP 5xx spikes, certificate expiry and low disk space. The included timers record success or failure locally and require a real operator or an approved alert destination. Share summaries with personal and financial values removed.

```bash
sudo systemctl --failed
sudo systemctl list-timers 'zaventra-*' certbot.timer
sudo journalctl -u "zaventra-health@$INSTANCE.service" -u "zaventra-backup@$INSTANCE.service" --since today
sudo journalctl -u nginx -u php8.5-fpm -u mysql --since today
sudo ls -lh "/srv/zaventra/$INSTANCE/shared/storage/logs"
sudo tail -n 60 "/var/log/nginx/zaventra-$INSTANCE.error.log"
df -h /srv /var/backups
```

Laravel rotates its daily log after 14 days. Nginx access logs omit IP, URL and query values, and its Ubuntu package rotates its logs. Keep error logs restricted as diagnostic entries can contain sensitive data. On the VPS, set rotation for each configured FPM pool's separate log. Root owns the rotation file. FPM logs are under the corresponding app-owned logs directory, so rotate using that identity.

```bash
for instance in staging production; do
  sudo tee "/etc/logrotate.d/zaventra-$instance-php" >/dev/null <<EOF
/srv/zaventra/$instance/shared/storage/logs/php-fpm.log {
    su zaventra-$instance zaventra-$instance
    daily
    rotate 14
    missingok
    notifempty
    compress
    copytruncate
}
EOF
  sudo logrotate --debug "/etc/logrotate.d/zaventra-$instance-php"
done
```

## 7. Backups and recovery

Backups run daily at 02:30 UTC (07:30 in Pakistan) and before updates, with a 14-day local retention window. The archive holds a transactional MySQL dump, `.env`, private application files, source commit identification and checksums, encrypted to the environment's public recovery recipient. Treat it as restricted customer and credential material. The database dump itself is consistent. If required for a recovery point that must also match private-file changes exactly, take a planned maintenance-window backup. Keep an approved off-server encrypted copy and restrict storage access. The backup recipient needs no decryption key on the VPS.

On the VPS, run an on-demand snapshot and check the file and timer before proceeding. For a private off-server copy, select the exact path printed by the backup command. Stream only the encrypted archive through SSH instead of making plaintext or world-readable temporary copies.

```bash
sudo systemctl start "zaventra-backup@$INSTANCE.service"
sudo journalctl -u "zaventra-backup@$INSTANCE.service" -n 15
sudo ls -lh "/var/backups/zaventra/$INSTANCE"
```

```bash
# Trusted recovery workstation
umask 077
read -rp 'Exact encrypted archive path on the VPS: ' BACKUP_REMOTE
[[ $BACKUP_REMOTE =~ ^/var/backups/zaventra/(staging|production)/zaventra-(staging|production)-[0-9]{8}T[0-9]{6}Z\.tar\.age$ ]] || exit 1
ssh "$VPS_USER@$VPS_IP" sudo -n cat "$BACKUP_REMOTE" > "$(basename "$BACKUP_REMOTE").partial" &&
  mv "$(basename "$BACKUP_REMOTE").partial" "$(basename "$BACKUP_REMOTE")"
```

This transfer requires existing narrowly authorized noninteractive read access or an approved backup transfer mechanism. A standard password-required sudo account can copy the encrypted archive through an approved operator workflow. Do not grant broad passwordless `cat` access. Confirm the off-server archive opens during a scheduled restore drill.

On an authorized recovery workstation or isolated replacement host, open only an archive from a trusted source. Use the matching offline identity. Use encrypted disk storage for temporary decrypted data.

```bash
umask 077
read -erp 'Absolute encrypted archive path: ' BACKUP
read -erp 'Absolute path to the matching offline age identity: ' AGE_IDENTITY
RECOVERY=$(mktemp -d)
age --decrypt -i "$AGE_IDENTITY" -o "$RECOVERY/verified-input.tar" "$BACKUP"
tar -tf "$RECOVERY/verified-input.tar"
tar -xf "$RECOVERY/verified-input.tar" -C "$RECOVERY" --no-same-owner --no-same-permissions
(cd "$RECOVERY" && sha256sum --check SHA256SUMS)
cat "$RECOVERY/release.txt"
tar -tzf "$RECOVERY/application-private.tar.gz"
```

Proceed only if all checks pass. Recover fictional staging archives into a separate isolated replacement instance for drills. Production data stays in the approved recovery environment. To recover a production loss, provision a fresh isolated replacement VPS using sections 1–5 and keep external access closed. Pause after production `init-env.sh` creates the empty canonical database and before any release migrations. Keep the failed site in maintenance and preserve all backup material and the failed system for reconciliation.

On the replacement VPS, using approved secure transfer of recovery material into a restricted directory, set `RECOVERY` to its absolute path and confirm the restored `release.txt` SHA exists in the private reviewed checkout. Set `INSTANCE=staging; DB_NAME=zaventra_stage` for an equivalent fictional-only drill.

```bash
INSTANCE=production
DB_NAME=zaventra_pos
read -erp 'Absolute path to restricted, verified recovery files on replacement VPS: ' RECOVERY
(cd "$RECOVERY" && sha256sum --check SHA256SUMS)
RELEASE=$(cat "$RECOVERY/release.txt")
git -C "$REPO" show --stat "$RELEASE"
sudo mysql --defaults-extra-file="/etc/zaventra/$INSTANCE/migration.cnf" "$DB_NAME" \
  --execute='SELECT COUNT(*) AS current_tables FROM information_schema.tables WHERE table_schema = DATABASE();'
```

The count must be zero. Stop if anything is unexpected. Extract the archive in its restricted directory, preserve the replacement database credentials, and copy **only the old APP_KEY** from the backup `.env` into the replacement `.env` using a private session. The old key is needed for encrypted values and app signatures. Keep the old and new secret files out of terminal output, command arguments and shell history.

```bash
sudo mysql --defaults-extra-file="/etc/zaventra/$INSTANCE/migration.cnf" "$DB_NAME" < "$RECOVERY/database.sql"
install -d -m 0700 "$RECOVERY/private"
tar -xzf "$RECOVERY/application-private.tar.gz" -C "$RECOVERY/private" --no-same-owner --no-same-permissions
sudoedit "/srv/zaventra/$INSTANCE/shared/.env"
sudo rsync -r --chown="zaventra-$INSTANCE:zaventra-$INSTANCE" --chmod=D750,F640 \
  "$RECOVERY/private/storage/app/private/" "/srv/zaventra/$INSTANCE/shared/storage/app/private/"
```

Finish configuring FPM, Nginx and HTTPS on the replacement. Run `deploy.sh` for the restored commit and `health.sh` from section 4 or 5, using only the production approval guard on production. Check counts and financial totals against the known snapshot. Verify authentication, booking access, recent shipment movements and payment/reversal and invoice records before any traffic switch. Reconcile activity after the backup timestamp with approved source records before reopening. Never seed a restore. When sign-off is complete, securely expire temporary decrypted files according to the applicable retention policy.

## 8. Updates, migrations and rollback

On the workstation or CI, test the reviewed commit with a disposable MySQL 8.4 test schema and fictional fixtures. Set the DB connection variables for your private test environment and use the interactive test-password prompt below. Never point the test suite at a deployed database. Run in a private build checkout with PHP and Node on PATH.

```bash
composer validate --no-check-publish
composer audit --locked
composer install --no-interaction --prefer-dist
npm ci --include=dev --ignore-scripts --no-audit
npm audit
npm run build
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=zaventra_verify
export DB_USERNAME=zaventra_test
read -rsp 'Password for the disposable MySQL test schema: ' DB_PASSWORD
export DB_PASSWORD
printf '\n'
# The opt-in concurrency test recreates only the disposable zaventra_verify schema.
RUN_COUNTER_CONCURRENCY=1 php artisan test --compact
unset DB_PASSWORD
```

Before each update, review the supplied migration files and whether the release moves or rewrites financial data. The USDT normalization migration changes currency metadata only, preserves every numeric amount and leaves legacy null shipment currencies untouched. It stops without changes if cashier closings or counter ledger accounts would collide; reconcile those records before retrying. Its down migration intentionally cannot restore unknown historical currencies. Rehearse on staging. Schedule downtime, check disk for the new release plus backup, and verify the off-server copy and recovery key. From the VPS private checkout choose the exact tested commit SHA. The release script builds first, puts the active app into maintenance, drains in-flight FPM requests, stops optional jobs, backs up, runs forward migrations, switches the release symlink, and checks HTTPS. Application sessions, private files and secrets persist across release updates.

```bash
read -rp 'Reviewed Git commit SHA: ' RELEASE
git -C "$REPO" show --stat "$RELEASE"
sudo bash /usr/local/lib/zaventra/deploy.sh staging "$REPO" "$RELEASE"
sudo bash /usr/local/lib/zaventra/health.sh staging
# After staged acceptance and production authorization
sudo env ZAVENTRA_RELEASE_APPROVED=yes bash /usr/local/lib/zaventra/deploy.sh production "$REPO" "$RELEASE"
sudo bash /usr/local/lib/zaventra/health.sh production
```

Code rollback is permitted when the active and previous migration files match and no interrupted schema change is flagged. On the VPS, after confirming that the previous commit is appropriate, use the matching commands.

```bash
sudo bash /usr/local/lib/zaventra/rollback.sh staging
sudo bash /usr/local/lib/zaventra/health.sh staging
# After production rollback authorization
sudo env ZAVENTRA_RELEASE_APPROVED=yes bash /usr/local/lib/zaventra/rollback.sh production
sudo bash /usr/local/lib/zaventra/health.sh production
```

If an update failed before maintenance, the old release remains available. If maintenance is active or `/srv/zaventra/<environment>/.schema-review-required` exists, pause. Compare migration logs, the actual schema, the reviewed commit and the pre-update archive. MySQL DDL can commit even when a migration later fails. Leave maintenance active and involve the release and data owners. Resolve the schema with a reviewed forward repair or an isolated restore, reconcile subsequent activity, document the schema compatibility, and have the operator clear the marker only as part of the approved recovery. Avoid running `migrate:rollback`, `migrate:fresh`, or demo seeders against a live database. A release rollback preserves all shipment and payment rows. Keep the previous known-good release and a verified external backup.

[Laravel deployment](https://laravel.com/docs/13.x/deployment) · [Laravel scheduling](https://laravel.com/docs/13.x/scheduling) · [Laravel queues](https://laravel.com/docs/13.x/queues)
## 9. Release acceptance checklist

- Commercial reuse and original copyright notices are resolved, and VPS, DNS, security and client approvals are recorded.
- The reviewed commit builds from lockfiles. Dependency audits cover Composer and npm for the release, plus separately vendored browser libraries. Runtime origin and exact PHP, Node and MySQL patch versions are recorded.
- The Ubuntu rehearsal validates systemd, Nginx, FPM, backup permissions and service isolation. Verify public redirects, private route denial and firewall rules from a workstation. Confirm both certificate renewal and recovery from missed backup or failed service.
- Branch authorization and public tracking privacy pass with fictional data. Confirm demo credentials fail on production and no demo seeders ran there. Confirm there is only the first authorized admin before provisioning staff.
- The client confirms tariffs and surcharges across dedicated and legacy booking workflows, delivery estimates, documentation rules, taxes and currency, payment permissions and counter hardware. Operations verify a charge, partial receipt and reversal against the invoice and sales report.
- A backup successfully restores to an isolated system. The responsible operator receives or checks failed-service and certificate alerts and can access the recovery records.

## 10. Vercel testing preview

Vercel is suitable here only as a **testing preview**, not as the commercial production host. The checked-in `Dockerfile`, `Caddyfile`, `vercel.json`, `.dockerignore` and `.vercelignore` use Vercel's container-backed Function runtime with FrankenPHP. The image installs production Composer dependencies, builds the locked frontend assets and exposes only Laravel's `public` directory.

Do not use Vercel's drag-and-drop file deployment with the local project folder. It can upload the local SQLite database, demo backup, logs, `vendor` and other workstation files. Import the Git repository or run the Vercel CLI from the repository root so `.vercelignore` is applied. Never upload `.env`, the SQLite database or the `storage/app/private` backup.

### Runtime requirements and limits

- Provision a separate, empty external MySQL database that accepts connections from Vercel. Vercel's container filesystem is ephemeral; SQLite, local sessions, local cache, local queues and uploaded files are not durable or shared between instances.
- The container defaults to MySQL, database-backed sessions/cache, synchronous queue execution, secure cookies, stderr logging and trusted Vercel proxy headers. The synchronous queue is for testing only. Background workers and the in-process scheduler are not provided by this deployment.
- Uploads use the local disk and can disappear when an instance is recycled. Configure the existing S3-compatible disk with durable object storage before testing workflows that must retain uploaded files.
- Use a dedicated preview database, runtime database user and stable preview `APP_KEY`. Do not reuse the local demo key or any production key. Keep `APP_DEBUG=false` even on the preview.

### Preview environment variables

Add these in the Vercel project settings or with `vercel env add`. Add secret values through the CLI prompt or Vercel dashboard, never in chat, source control or `vercel.json`.

| Variable | Preview value |
| --- | --- |
| `APP_NAME` | `Zaventra Holdings` |
| `APP_ENV` | `local` only while seeding fictional demo data; otherwise `production` |
| `APP_DEBUG` | `false` |
| `APP_KEY` | A newly generated, stable key for this preview |
| `APP_URL` | The exact preview HTTPS URL, added after the first deployment |
| `TRUSTED_PROXIES` | `*` for the Vercel proxy path only |
| `DB_CONNECTION` | `mysql` |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE` | External preview MySQL endpoint and empty database |
| `MYSQL_ATTR_SSL_CA` | Trusted CA bundle for providers that require TLS, such as `/etc/ssl/certs/ca-certificates.crt` |
| `DB_USERNAME`, `DB_PASSWORD` | Dedicated preview runtime database credentials |
| `SESSION_DRIVER` | `database` |
| `CACHE_STORE` | `database` |
| `QUEUE_CONNECTION` | `sync` |
| `SESSION_SECURE_COOKIE` | `true` |
| `FILESYSTEM_DISK` | `local` for ephemeral tests, or `s3` after object storage is configured |
| `MAIL_MAILER` | `log` |
| `LOG_CHANNEL` | `stderr` |
| `DEMO_PASSWORD` | Optional fictional preview password of at least 16 characters; omit outside the disposable preview |

Generate a new application key without writing it to the project `.env`. The value must start with `base64:` and decode to exactly 32 bytes; terminal color codes or placeholder text are not valid keys.

```bash
php artisan key:generate --show --no-ansi
```

### Current TiDB Cloud Starter preview

The disposable preview uses TiDB Cloud Starter in AWS Tokyo (`ap-northeast-1`). Its MySQL-compatible endpoint is `gateway01.ap-northeast-1.prod.aws.tidbcloud.com` on port `4000`, database `zaventra_preview`, with the preview database username provisioned for this instance. Public connections require TLS, so `MYSQL_ATTR_SSL_CA=/etc/ssl/certs/ca-certificates.crt` is set. The password remains only in Vercel's Preview Secret storage and must not be copied into documentation or source control.

TiDB is the preview fallback only. The local demo and commercial VPS target remain MySQL 8.4. Review TiDB quotas, DDL behavior, backups and data residency before retaining any preview data.

`vercel.json` pins the Preview runtime to `hnd1` (Tokyo) so the application and TiDB execute in the same region. The build machine can remain in `iad1`; confirm runtime placement through `X-Vercel-Id` or the deployment's build/resource details.

### Migrate and seed the preview database

Run migrations once from a trusted workstation or CI job that can reach the external preview database. Do not run them from container startup or as a startup background process: Vercel has an approximately 30-second startup window and can terminate an idle container after roughly 37 seconds. TiDB DDL can exceed those limits.

`vercel env pull` cannot retrieve Vercel **Sensitive Secret** values. Do not assume it can supply `DB_PASSWORD`, `APP_KEY` or `DEMO_PASSWORD`; inject those values for the command session from an approved secret store or CI secret, never from chat, shell history, committed files or `vercel.json`.

```bash
cd /path/to/logistics-zaventra
# Export the approved preview variables for this shell only.
set -a
source /secure/path/to/preview-environment
set +a

php artisan migrate --step --force
# Only for a dedicated fictional preview with APP_ENV=local and DEMO_PASSWORD set:
php artisan db:seed --class=LocalDemoSeeder --force

unset APP_KEY DB_PASSWORD DEMO_PASSWORD
```

If a migration is interrupted, compare the actual schema with the migration records before retrying the reviewed step. MySQL-compatible DDL can commit before Laravel records completion. Do not use `migrate:fresh`, reset the preview database or add startup migration commands as a shortcut.

`LocalDemoSeeder` creates fictional accounts at `@zaventra.test` and is guarded against non-local/non-testing environments. Never run it against a shared or commercial database. After the fictional seed is verified, set Preview `APP_ENV=production` and remove the Preview `DEMO_PASSWORD` Secret; the existing hashed demo credentials continue to work. The VPS-specific `pos:provision-admin` and `pos:seed-staging` guards intentionally expect the private VPS configuration and are not used for the external Vercel preview.

### Deploy and verify

Import the repository in Vercel with the project root at the Laravel root, or use the CLI. Do not choose a static Laravel preset and do not override the container entrypoint. The first deployment can run without `APP_URL`; add the assigned HTTPS URL and redeploy.

```bash
npx vercel@latest deploy --environment=preview --yes
```

Always pass `--environment=preview`; project defaults can otherwise select Production. For a brand-new project with no deployments, Vercel requires its first deployment to target Production. In that one-time case, create it with `npx vercel@latest deploy --prod --skip-domain --yes`, create the Preview with the command above, and then remove only the bootstrap deployment. Never promote a domain or add `--prod` for normal preview work.

This creates a Preview Deployment. After setting `APP_URL`, check `/up`, `/`, `/login` and `/track`, then run the authenticated booking, barcode/document, scanning, finance, CSV export and HTTP 500 smoke tests using fictional data. Keep the local demo and all VPS deployment assets unchanged.

The verified TiDB-backed Preview is `https://logistics-zaventra-px52pu17f-gkaka2182-4460s-projects.vercel.app` (deployment `dpl_4yDfwLvMvSzyYLQiupv1mP5StYSg`). It runs in `hnd1` with `APP_ENV=production`; the temporary demo-password Secret and all migration recovery code have been removed. Vercel SSO Deployment Protection is disabled for public fictional-demo access, while the Production domain remains unpublished.

[Vercel Laravel container guide](https://vercel.com/kb/guide/laravel-php-with-docker) · [Vercel limits](https://vercel.com/docs/limits)
