#!/bin/bash
# Render entrypoint. Render injects PORT; nginx must listen on it or the health
# check fails and the deploy is rolled back.
set -euo pipefail

export PORT="${PORT:-80}"
# The socket server stays private: nginx proxies /ws to it inside the container.
export WS_HOST="${WS_HOST:-127.0.0.1}"
export WS_PORT="${WS_PORT:-8081}"

mkdir -p /var/log/nginx /var/log/supervisor /var/run/php /var/lib/nginx/body

# Only ${PORT} is substituted; nginx variables such as $uri stay untouched.
envsubst '${PORT}' < /etc/nginx/templates/default.conf.template > /etc/nginx/conf.d/default.conf

# Fail fast and loudly on a broken config instead of a container that restarts
# forever with no explanation in the build log.
nginx -t

echo "koodbook: nginx on :${PORT}, php-fpm on 127.0.0.1:9000, ws-server on ${WS_HOST}:${WS_PORT}"

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
