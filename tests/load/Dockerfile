# The production image with the current code laid over it. For load tests only: see README.md.
ARG BASE=attendance-audit-app:local
FROM ${BASE}
WORKDIR /var/www/html
RUN rm -rf app bootstrap config database resources routes vendor tests scratch storage/framework/views/* public/css public/js public/build
COPY . .
# An older base image may lack su-exec, which start.sh needs to leave root.
RUN command -v su-exec >/dev/null || { printf '%s\n' '#!/usr/bin/python3' 'import grp, os, pwd, sys' 'user, group = sys.argv[1].split(":")' \
    'os.setgroups([]); os.setgid(grp.getgrnam(group).gr_gid); os.setuid(pwd.getpwnam(user).pw_uid)' 'os.execvp(sys.argv[2], sys.argv[2:])' > /usr/local/bin/su-exec && chmod +x /usr/local/bin/su-exec; }
RUN mkdir -p bootstrap/cache && rm -f bootstrap/cache/*.php \
 && COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_DISABLE_NETWORK=1 composer install --no-dev --no-scripts --prefer-dist --no-interaction \
 && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --optimize --no-dev --no-interaction \
 && find public/css public/js public/build/assets -type f \( -name '*.css' -o -name '*.js' \) ! -name '*.gz' -exec gzip -kf -9 {} + \
 && cp nginx.conf /etc/nginx/http.d/default.conf && cp docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-docker.conf \
 && cp docker/php-production.ini /usr/local/etc/php/conf.d/zz-production.ini \
 && mkdir -p /usr/local/etc/php/worker.d && if [ -f docker/php-worker.ini ]; then cp docker/php-worker.ini /usr/local/etc/php/worker.d/cache.ini; fi \
 && sed 's/\r$//' docker/start.sh > /usr/local/bin/start.sh && chmod +x /usr/local/bin/start.sh \
 && chown -R www-data:www-data storage bootstrap/cache
