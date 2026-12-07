# syntax=docker/dockerfile:1.7
# ---------------------------------------------------------------------------
# app-processor: Nginx + PHP-FPM in one container (one Cloud Run service).
# Multi-stage: compile the pdo_pgsql extension with a full toolchain, then
# copy only the built .so into a clean Alpine runtime with no compilers.
# Runs entirely as non-root uid 65532 on port 8080.
# ---------------------------------------------------------------------------

# ---- Stage 1: build PHP extensions -----------------------------------------
FROM php:8.3-fpm-alpine AS ext-builder
RUN apk add --no-cache $PHPIZE_DEPS libpq-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql opcache \
 && mkdir -p /out \
 && cp "$(php-config --extension-dir)"/pdo_pgsql.so "$(php-config --extension-dir)"/opcache.so /out/

# ---- Stage 2: lint gate (build fails on any PHP syntax error) ---------------
FROM php:8.3-cli-alpine AS lint
COPY src/ /app/src/
COPY public/ /app/public/
RUN find /app -name '*.php' -print0 | xargs -0 -n1 php -l > /dev/null && touch /lint-passed

# ---- Stage 3: runtime --------------------------------------------------------
FROM php:8.3-fpm-alpine AS runtime
# Runtime libs only (libpq for pdo_pgsql); nginx serves static files + FastCGI.
RUN apk add --no-cache nginx libpq \
 && rm -rf /usr/local/etc/php-fpm.d/* \
 && addgroup -S -g 65532 app && adduser -S -D -H -u 65532 -G app app \
 && mkdir -p /var/www/html/storage/uploads /tmp/nginx /var/lib/nginx/tmp /var/log/nginx \
 && chown -R app:app /var/www/html/storage /tmp/nginx /var/lib/nginx /var/log/nginx /run

COPY --from=ext-builder /out/*.so /tmp/ext/
RUN mv /tmp/ext/*.so "$(php-config --extension-dir)"/ \
 && echo "extension=pdo_pgsql" > /usr/local/etc/php/conf.d/20-pdo_pgsql.ini \
 && echo "zend_extension=opcache" > /usr/local/etc/php/conf.d/10-opcache.ini \
 && rmdir /tmp/ext

COPY --from=lint /lint-passed /tmp/.lint-passed
COPY docker/php.ini       /usr/local/etc/php/conf.d/99-app.ini
COPY docker/php-fpm.conf  /usr/local/etc/php-fpm.d/www.conf
COPY docker/nginx.conf    /etc/nginx/nginx.conf
COPY --chmod=0755 docker/entrypoint.sh /usr/local/bin/entrypoint.sh
COPY --chown=root:root src/    /var/www/app/src/
COPY --chown=root:root public/ /var/www/app/public/

USER 65532:65532
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=3s --start-period=10s CMD wget -qO- http://127.0.0.1:8080/healthz.php || exit 1
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
