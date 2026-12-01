# =============================================================================
#  GesteProduc — imagen para Railway (sirve también en Render, Fly.io, etc.)
#  Un solo contenedor: FrankenPHP sirve la API Laravel (/api) y el frontend Vue
#  compilado en la misma dirección. Railway pone HTTPS delante.
# =============================================================================

# ---- 1. Frontend Vue ---------------------------------------------------------
FROM docker.io/library/node:22-alpine AS frontend
WORKDIR /build
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
# .env.production → VITE_API_URL=/api (misma dirección)
RUN npm run build

# ---- 2. Dependencias PHP ------------------------------------------------------
FROM docker.io/library/composer:2 AS vendor
WORKDIR /build
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist --ignore-platform-reqs
COPY backend/ ./
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-scripts

# ---- 3. Imagen final ----------------------------------------------------------
FROM docker.io/dunglas/frankenphp:1-php8.4 AS app

RUN install-php-extensions pdo_pgsql pdo_mysql pdo_sqlite intl zip bcmath opcache pcntl \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-gesteproduc.ini"

WORKDIR /app
COPY --from=vendor /build /app/backend
COPY --from=frontend /build/dist /app/frontend/dist
COPY docker/Caddyfile /app/docker/Caddyfile
COPY docker/start.sh /app/docker/start.sh

# Sin datos ni secretos de desarrollo dentro de la imagen; usuario sin privilegios
RUN rm -f /app/backend/.env /app/backend/database/*.sqlite* \
 && rm -rf /app/backend/storage/app/tenants /app/backend/storage/app/backups /app/backend/storage/logs/*.log \
 && mkdir -p /app/backend/storage/framework/cache /app/backend/storage/framework/sessions \
             /app/backend/storage/framework/views /app/backend/storage/app/tenants \
             /app/backend/storage/logs /app/backend/bootstrap/cache /data /config \
 && chmod +x /app/docker/start.sh \
 && useradd --system --uid 10001 --no-create-home --home-dir /app gesteproduc \
 && chown -R gesteproduc:gesteproduc /app/backend/storage /app/backend/bootstrap/cache /data /config

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    PORT=8080 \
    XDG_CONFIG_HOME=/config \
    XDG_DATA_HOME=/data

USER gesteproduc
EXPOSE 8080
CMD ["/app/docker/start.sh"]
