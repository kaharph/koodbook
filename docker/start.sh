#!/bin/bash
# Render entrypoint. Render injects PORT; nginx must listen on it or the health
# check fails and the deploy is rolled back.
set -euo pipefail

export PORT="${PORT:-80}"
# The socket server stays private: nginx proxies /ws to it inside the container.
export WS_HOST="${WS_HOST:-127.0.0.1}"
export WS_PORT="${WS_PORT:-8081}"

mkdir -p /var/log/nginx /var/log/supervisor /var/run/php /var/lib/nginx/body

# uploads/ is mounted from a platform volume so avatars, post images and chat
# attachments survive a deploy. A volume arrives owned by root, while PHP runs
# as www-data, so the web user could not write a single file until ownership is
# re-applied on every boot. The folder is also created for hosts without a
# volume, where the image's own uploads/ directory is used.
UPLOADS_DIR=/var/www/html/uploads
mkdir -p "$UPLOADS_DIR/chat"
chown -R www-data:www-data "$UPLOADS_DIR"
chmod 755 "$UPLOADS_DIR" "$UPLOADS_DIR/chat"
echo "koodbook: uploads on $(df -P "$UPLOADS_DIR" | awk 'NR==2 {print $1}'), $(find "$UPLOADS_DIR" -type f | wc -l) files"

# Only ${PORT} is substituted; nginx variables such as $uri stay untouched.
envsubst '${PORT}' < /etc/nginx/templates/default.conf.template > /etc/nginx/conf.d/default.conf

# Fail fast and loudly on a broken config instead of a container that restarts
# forever with no explanation in the build log.
nginx -t

echo "koodbook: nginx on :${PORT}, php-fpm on 127.0.0.1:9000, ws-server on ${WS_HOST}:${WS_PORT}"

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
