# Koodbook on Render: one container running nginx, PHP-FPM and the chat
# WebSocket server, because live chat, typing indicators and calls all need a
# long-lived socket process that shared hosting cannot provide.
FROM php:8.2-fpm

ENV DEBIAN_FRONTEND=noninteractive

# nginx serves the app; supervisord supervises all three processes since Render
# starts exactly one command per service.
RUN apt-get update && apt-get install -y --no-install-recommends \
        nginx supervisor gettext-base \
        libpng-dev libjpeg62-turbo-dev libfreetype6-dev libzip-dev libonig-dev libxml2-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc --ignore=2)" gd pdo pdo_mysql mysqli mbstring zip opcache exif \
    && rm -rf /var/lib/apt/lists/* \
    && rm -f /etc/nginx/sites-enabled/default

# PHP limits follow the app's 25 MB chat attachment cap (post_max_size must stay
# above upload_max_filesize). The fpm pool keeps the container environment
# (clear_env = no): without it PHP-FPM wipes the environment and every
# getenv('KOODBOOK_*') call in config.php returns false, so the app would fall
# back to localhost/root MySQL and fail to boot on Render.
RUN printf '%s\n' \
      'expose_php = Off' \
      'upload_max_filesize = 30M' \
      'post_max_size = 32M' \
      'memory_limit = 192M' \
      'max_execution_time = 60' \
      'opcache.enable = 1' \
      'opcache.memory_consumption = 128' \
      'opcache.validate_timestamps = 0' \
      > /usr/local/etc/php/conf.d/koodbook.ini \
 && printf '%s\n' \
      '[www]' \
      'listen = 127.0.0.1:9000' \
      'clear_env = no' \
      'pm = dynamic' \
      'pm.max_children = 4' \
      'pm.start_servers = 2' \
      'pm.min_spare_servers = 1' \
      'pm.max_spare_servers = 3' \
      > /usr/local/etc/php-fpm.d/zz-koodbook.conf

WORKDIR /var/www/html

# Server configs first, so the application copy below cannot overwrite them.
COPY docker/nginx.conf.template /etc/nginx/templates/default.conf.template
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/start.sh /start.sh

COPY . /var/www/html

# The code tree stays read-only for the web user; only uploads/ is writable, so
# a compromised PHP request cannot edit or add executable files. The regression
# suite and the build-only docker/ folder are not needed at runtime.
RUN chmod +x /start.sh \
 && rm -rf /var/www/html/docker /var/www/html/tests \
 && mkdir -p /var/www/html/uploads /var/log/nginx /var/log/supervisor /var/run/php \
 && chown -R root:root /var/www/html \
 && chown -R www-data:www-data /var/www/html/uploads \
 && chmod 755 /var/www/html/uploads

# 80 is the default local port; Render injects PORT and start.sh substitutes it.
EXPOSE 80 8081

CMD ["/start.sh"]
