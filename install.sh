#!/usr/bin/env bash
# Install or upgrade BroChat on Ubuntu 24.04 with nginx and PHP-FPM.
#
#   sudo SERVER_NAME=blog.example.com ./install.sh
#
# Re-running it upgrades the code and the database; configuration and data are kept.
set -euo pipefail

SERVER_NAME="${SERVER_NAME:-localhost}"
APP_DIR="${APP_DIR:-/var/www/brochat}"
DATA_DIR="${DATA_DIR:-/var/lib/brochat}"
CONFIG_DIR="${CONFIG_DIR:-/etc/brochat}"
PHP_VERSION="${PHP_VERSION:-8.3}"
MUSIC_DIR="${MUSIC_DIR:-/srv/music}"

CONFIG_FILE="$CONFIG_DIR/brochat.ini"
MEDIA_DIR="$DATA_DIR/media"
SOURCE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

say() { printf '\033[1;32m==>\033[0m %s\n' "$*"; }

if [[ $EUID -ne 0 ]]; then
    echo "Run this as root: sudo $0" >&2
    exit 1
fi

say "Installing packages"
apt-get update -q
apt-get install -y -q nginx rsync "php${PHP_VERSION}-fpm" "php${PHP_VERSION}-cli" \
    "php${PHP_VERSION}-sqlite3" "php${PHP_VERSION}-gd" "php${PHP_VERSION}-mbstring" "php${PHP_VERSION}-intl"

say "Copying the application to $APP_DIR"
mkdir -p "$APP_DIR"
rsync -a --delete \
    --exclude='.git/' --exclude='/vendor/' --exclude='/data/' --exclude='/public/media/' \
    --exclude='/config/brochat.ini' --exclude='/tests/' \
    "$SOURCE_DIR/" "$APP_DIR/"
chown -R root:root "$APP_DIR"

say "Preparing $DATA_DIR and $CONFIG_DIR"
install -d -o www-data -g www-data -m 750 "$DATA_DIR" "$MEDIA_DIR"
install -d -m 755 "$CONFIG_DIR"
# The music is yours: owned by whoever ran sudo, so you can copy music in without it.
install -d -m 755 -o "${SUDO_USER:-root}" "$MUSIC_DIR"
if [[ ! -f "$CONFIG_FILE" ]]; then
    sed -e "s|^base_url = .*|base_url = \"https://$SERVER_NAME\"|" \
        -e "s|^data_dir = .*|data_dir = \"$DATA_DIR\"|" \
        -e "s|^media_dir = .*|media_dir = \"$MEDIA_DIR\"|" \
        -e "s|^music_dir = .*|music_dir = \"$MUSIC_DIR\"|" \
        -e "s|^music_accel_prefix = .*|music_accel_prefix = \"/_music/\"|" \
        "$SOURCE_DIR/config/brochat.example.ini" > "$CONFIG_FILE"
    say "Wrote $CONFIG_FILE; edit it to set the site title and timezone"
elif ! grep -q '^music_dir' "$CONFIG_FILE"; then
    printf '\n; Added by install.sh: the music collection (see config/brochat.example.ini).\nmusic_dir = "%s"\nmusic_accel_prefix = "/_music/"\n' \
        "$MUSIC_DIR" >> "$CONFIG_FILE"
    say "Added music_dir = $MUSIC_DIR to $CONFIG_FILE"
fi

fill() {
    sed -e "s|@SERVER_NAME@|$SERVER_NAME|g" -e "s|@APP_DIR@|$APP_DIR|g" \
        -e "s|@DATA_DIR@|$DATA_DIR|g" -e "s|@MEDIA_DIR@|$MEDIA_DIR|g" \
        -e "s|@CONFIG_FILE@|$CONFIG_FILE|g" -e "s|@MUSIC_DIR@|$MUSIC_DIR|g" "$1"
}

say "Configuring PHP-FPM and nginx"
fill "$SOURCE_DIR/deploy/php-fpm-pool.conf" > "/etc/php/$PHP_VERSION/fpm/pool.d/brochat.conf"
# Don't overwrite a site file that certbot has already added HTTPS to.
if [[ ! -f /etc/nginx/sites-available/brochat ]] || ! grep -q certbot /etc/nginx/sites-available/brochat; then
    fill "$SOURCE_DIR/deploy/nginx.conf" > /etc/nginx/sites-available/brochat
fi
ln -sf /etc/nginx/sites-available/brochat /etc/nginx/sites-enabled/brochat
install -d -m 755 /etc/nginx/snippets
cp "$SOURCE_DIR/deploy/nginx-chat.conf" /etc/nginx/snippets/brochat-chat.conf
fill "$SOURCE_DIR/deploy/nginx-music.conf" > /etc/nginx/snippets/brochat-music.conf
for snippet in brochat-chat brochat-music; do
    if ! grep -q "snippets/$snippet.conf" /etc/nginx/sites-available/brochat; then
        echo "NOTE: /etc/nginx/sites-available/brochat predates $snippet.conf. Add this line inside" >&2
        echo "      each server block, next to 'location / {', then run: sudo systemctl reload nginx" >&2
        echo "          include snippets/$snippet.conf;" >&2
    fi
done

cat > /usr/local/bin/brochat <<WRAPPER
#!/bin/sh
# Run BroChat's command-line tool as the web server user.
exec sudo -u www-data BROCHAT_CONFIG="$CONFIG_FILE" php "$APP_DIR/bin/brochat" "\$@"
WRAPPER
chmod 755 /usr/local/bin/brochat

say "Updating the database"
brochat migrate

say "Starting the chat server"
fill "$SOURCE_DIR/deploy/brochat-chat.service" > /etc/systemd/system/brochat-chat.service
systemctl daemon-reload
systemctl enable brochat-chat
systemctl restart brochat-chat

say "Scheduling hourly music scans"
fill "$SOURCE_DIR/deploy/brochat-music-scan.service" > /etc/systemd/system/brochat-music-scan.service
cp "$SOURCE_DIR/deploy/brochat-music-scan.timer" /etc/systemd/system/brochat-music-scan.timer
systemctl daemon-reload
systemctl enable --now brochat-music-scan.timer

nginx -t
systemctl reload "php${PHP_VERSION}-fpm" nginx

say "Done."
if [[ "$(brochat authors)" == "" ]]; then
    echo "Create the first author with:  sudo brochat add-author <username> \"Display Name\""
fi
echo "For HTTPS:  sudo apt install certbot python3-certbot-nginx && sudo certbot --nginx -d $SERVER_NAME"
