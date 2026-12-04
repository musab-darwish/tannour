#!/usr/bin/env bash
#
# Turns a new Ubuntu 24.04 server into the public DEMO site. Run once, as root:
#
#     bash setup.sh tannour.duckdns.org
#
# Running it again is safe: it keeps the passwords it made and can change the
# address. The site itself arrives with deploy.ps1. Not for a real bakery: no
# backups are taken here and the data is erased every six hours.
set -euo pipefail

DOMAIN="${1:?Give the address of the site, like tannour.duckdns.org}"
APP=/var/www/tannour

[[ $EUID -eq 0 ]] || { echo 'Run this as root.'; exit 1; }
[[ $DOMAIN =~ ^[a-z0-9.-]+$ ]] || { echo "Not an address: $DOMAIN"; exit 1; }
. /etc/os-release
[[ $VERSION_ID == 24.04 ]] || { echo "This is for Ubuntu 24.04, not $VERSION_ID."; exit 1; }

export DEBIAN_FRONTEND=noninteractive

echo '== 1/6 Packages: PHP 8.5, MySQL 8.4, Caddy'
apt-get update -q
apt-get install -qy ca-certificates curl gpg software-properties-common ufw unattended-upgrades
add-apt-repository -y ppa:ondrej/php
curl -fsSL https://repo.mysql.com/RPM-GPG-KEY-mysql-2025 | gpg --dearmor --yes -o /usr/share/keyrings/mysql.gpg
echo 'deb [signed-by=/usr/share/keyrings/mysql.gpg] https://repo.mysql.com/apt/ubuntu noble mysql-8.4-lts' > /etc/apt/sources.list.d/mysql.list
curl -fsSL https://dl.cloudsmith.io/public/caddy/stable/gpg.key | gpg --dearmor --yes -o /usr/share/keyrings/caddy.gpg
echo 'deb [signed-by=/usr/share/keyrings/caddy.gpg] https://dl.cloudsmith.io/public/caddy/stable/deb/debian any-version main' > /etc/apt/sources.list.d/caddy.list
apt-get update -q
apt-get install -qy mysql-server caddy unzip \
    php8.5-{fpm,cli,mysql,bcmath,mbstring,xml,curl,zip}

curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar -o /tmp/composer.phar
curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar.sha256sum | (cd /tmp && sha256sum -c -)
install -m 755 /tmp/composer.phar /usr/local/bin/composer

echo '== 2/6 Security updates by themselves, for these packages too'
cat > /etc/apt/apt.conf.d/52tannour <<'EOF'
Unattended-Upgrade::Origins-Pattern {
    "origin=LP-PPA-ondrej-php";
    "site=repo.mysql.com";
    "site=dl.cloudsmith.io";
};
EOF

echo '== 3/6 Firewall: only SSH and the web; SSH by key only'
ufw allow 22/tcp
ufw allow 80/tcp
ufw allow 443
ufw --force enable

# Without a key in place this would lock you out, so it waits for one.
if [[ -s /root/.ssh/authorized_keys ]]; then
    printf 'PasswordAuthentication no\nKbdInteractiveAuthentication no\n' > /etc/ssh/sshd_config.d/00-tannour.conf
    systemctl try-reload-or-restart ssh
else
    echo 'WARNING: no SSH key on this server, so signing in by password stays on.'
fi

echo '== 4/6 Database, reachable from this server only'
# No binary log: the demo is rebuilt all day, and its triggers need no extra right.
cat > /etc/mysql/mysql.conf.d/tannour.cnf <<'EOF'
[mysqld]
bind-address = 127.0.0.1
mysqlx = 0
disable_log_bin
EOF
systemctl restart mysql

install -d -m 755 "$APP" "$APP/releases"
install -d -o www-data -g www-data -m 750 "$APP"/storage{,/logs,/app,/app/private,/framework,/framework/{cache,cache/data,sessions,views}}

if [[ ! -f $APP/.env ]]; then
    DB_PASSWORD=$(openssl rand -hex 24)
    mysql <<EOF
CREATE DATABASE IF NOT EXISTS tannour_demo CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'tannour'@'127.0.0.1';
ALTER USER 'tannour'@'127.0.0.1' IDENTIFIED BY '$DB_PASSWORD';
GRANT ALL ON tannour_demo.* TO 'tannour'@'127.0.0.1';
EOF
    install -g www-data -m 640 /dev/null "$APP/.env"
    cat > "$APP/.env" <<EOF
APP_NAME="تنّور"
APP_ENV=production
APP_KEY=base64:$(openssl rand -base64 32)
APP_DEBUG=false
APP_URL=https://$DOMAIN
APP_LOCALE=ar
APP_FALLBACK_LOCALE=en
DEMO_MODE=true

LOG_CHANNEL=daily
LOG_LEVEL=warning

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=tannour_demo
DB_USERNAME=tannour
DB_PASSWORD=$DB_PASSWORD

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=sync
FILESYSTEM_DISK=local
MAIL_MAILER=log
EOF
fi
sed -i "s|^APP_URL=.*|APP_URL=https://$DOMAIN|" "$APP/.env"

echo '== 5/6 PHP and the web server (Caddy gets and renews the HTTPS certificate)'
rm -f /etc/php/8.5/fpm/pool.d/www.conf
cat > /etc/php/8.5/fpm/pool.d/tannour.conf <<'EOF'
[tannour]
user = www-data
group = www-data
listen = /run/php/tannour.sock
listen.owner = www-data
listen.group = caddy
listen.mode = 0660
pm = ondemand
pm.max_children = 8
php_admin_flag[expose_php] = off
; A phone's photo, as config/livewire.php allows, and the form around it.
php_admin_value[upload_max_filesize] = 8M
php_admin_value[post_max_size] = 10M
EOF
systemctl restart php8.5-fpm

# PHP sees each visitor's own address, so Laravel needs no TrustProxies. That
# changes if another service (like Cloudflare) is ever put in front.
cat > /etc/caddy/Caddyfile <<EOF
$DOMAIN {
    root * $APP/current/public
    encode zstd gzip

    # Made-up data of a made-up bakery: it stays out of search results.
    header X-Robots-Tag noindex
    header /build/* Cache-Control "public, max-age=31536000, immutable"

    php_fastcgi unix//run/php/tannour.sock {
        resolve_root_symlink
    }
    file_server {
        hide .*
    }
}
EOF
caddy validate --config /etc/caddy/Caddyfile
systemctl restart caddy

echo '== 6/6 The schedule: the data is rebuilt every six hours'
cat > /etc/cron.d/tannour <<EOF
* * * * * www-data [ -d $APP/current ] && cd $APP/current && php artisan schedule:run > /dev/null 2>&1
EOF

# An address changed later reaches the running site too.
if [[ -d $APP/current ]]; then
    (cd "$APP/current" && runuser -u www-data -- php artisan config:cache)
    systemctl reload php8.5-fpm
fi

echo "Ready. Now send the site from your computer with deploy.ps1, then open https://$DOMAIN"
