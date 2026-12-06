#!/usr/bin/env bash
# Daily backup of the device database, wg-easy data and configuration.
# The archives contain VPN keys and API tokens: keep them private.
set -euo pipefail
umask 077

PHP=${PHP:-/www/server/php/84/bin/php}
PHP_USER=${PHP_USER:-www}
INI=${INI:-/www/server/php/84/etc/php-fpm.conf}
WG_DIR=${WG_DIR:-/opt/wg-easy}
DEST=${DEST:-/root/hsvp-backups}
KEEP_DAYS=${KEEP_DAYS:-14}

DB=$(sed -n 's/^[[:space:]]*env\[HSVP_DB_PATH\][[:space:]]*=[[:space:]]*//p' "$INI" | tr -d "\"' \r")
[ -f "$DB" ] || { echo "HSVP database not found" >&2; exit 1; }
[ -f "$WG_DIR/data/wg-easy.db" ] || { echo "wg-easy database not found" >&2; exit 1; }

work=$(mktemp -d)
stage=$(mktemp -d)
trap 'rm -rf "$work" "$stage"' EXIT
chown "$PHP_USER" "$stage"

# VACUUM INTO gives a consistent copy while the database is in use.
snapshot='$p = new PDO("sqlite:" . $argv[1], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$p->exec("PRAGMA busy_timeout = 10000");
$p->exec("VACUUM INTO " . $p->quote($argv[2]));'
runuser -u "$PHP_USER" -- "$PHP" -r "$snapshot" "$DB" "$stage/hsvp.sqlite"
"$PHP" -r "$snapshot" "$WG_DIR/data/wg-easy.db" "$work/wg-easy.db"
cp "$stage/hsvp.sqlite" "$work/"
cp "$INI" "$work/php-fpm.conf"
cp "$WG_DIR"/docker-compose*.yml "$work/"

mkdir -p "$DEST"
chmod 700 "$DEST"
archive="$DEST/hsvp-$(date +%Y%m%d-%H%M%S).tar.gz"
tar -czf "$archive.part" -C "$work" .
mv "$archive.part" "$archive"
find "$DEST" -name 'hsvp-*.tar.gz' -mtime +"$KEEP_DAYS" -delete
echo "Backup written: $archive"
