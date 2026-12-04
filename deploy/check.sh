#!/usr/bin/env bash
#
# Asks the running site, from the server itself, whether all is well:
#
#     bash check.sh tannour.duckdns.org
set -uo pipefail

DOMAIN="${1:?Give the address of the site}"
APP=/var/www/tannour
failed=0

# -k: it asks about the site; whether browsers trust the certificate, they say.
ask() { curl -sk --max-time 20 --resolve "$DOMAIN:443:127.0.0.1" --resolve "$DOMAIN:80:127.0.0.1" "$@"; }
code() { ask -o /dev/null -w '%{http_code}' "$1"; }

check() {
    if [[ $2 == "$3" ]]; then
        echo "ok      $1"
    else
        echo "FAILED  $1 (wanted '$3', got '$2')"
        failed=1
    fi
}

has() { grep -qiE -- "$1" && echo yes || echo no; }

check 'the site answers'                   "$(code "https://$DOMAIN/up")" 200
check 'the sign-in page opens'             "$(code "https://$DOMAIN/login")" 200
check 'one tap enters as a role'           "$(ask "https://$DOMAIN/login" | has 'enterAs')" yes
check 'http leads to https'                "$(code "http://$DOMAIN/login")" 308
check 'the cookie travels on https only'   "$(ask -D - -o /dev/null "https://$DOMAIN/login" | grep -i '^set-cookie: .*session' | has '; secure')" yes
check 'browsers are told to stay on https' "$(ask -D - -o /dev/null "https://$DOMAIN/login" | has '^strict-transport-security')" yes
check 'search engines are kept out'        "$(ask -D - -o /dev/null "https://$DOMAIN/login" | has '^x-robots-tag: noindex')" yes
check 'the interface files are served'     "$(code "https://$DOMAIN$(ask "https://$DOMAIN/login" | grep -oE '/build/assets/app-[^"]+\.css' | head -1)")" 200
check 'no passwords file to download'      "$(ask "https://$DOMAIN/.env" | has 'DB_PASSWORD')" no
check 'an unknown page says so'            "$(code "https://$DOMAIN/nothing-here")" 404
check 'an unknown page shows no code'      "$(ask "https://$DOMAIN/nothing-here" | has 'vendor/|stack trace')" no
check 'the database hears this server only' "$(ss -ltnH | awk '{print $4}' | grep -E ':(3306|33060)$' | grep -vcE '^(127\.0\.0\.1|\[::1\]):')" 0
check 'the firewall is on'                 "$(ufw status | has '^status: active')" yes
check 'the site cannot change its own code' "$(runuser -u www-data -- test -w "$APP/current/app" && echo yes || echo no)" no

check 'the bakery has its week of sales'   "$(mysql -N tannour_demo -e 'SELECT IF(COUNT(*) > 100, "yes", "no") FROM invoices')" yes
check 'the schedule runs every minute'     "$(journalctl -u cron --since '-3min' --no-pager | has 'schedule:run')" yes
check 'the rebuild is on the schedule'     "$(cd "$APP/current" && runuser -u www-data -- php artisan schedule:list | has 'demo:reset')" yes
check 'SSH asks for a key, not a password' "$(mkdir -p /run/sshd; sshd -T | has '^passwordauthentication no')" yes

exit $failed
