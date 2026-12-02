#!/bin/sh
# Arranque del contenedor en Railway: prepara, migra y sirve.
set -e
cd /app/backend

if [ -z "$APP_KEY" ]; then
  echo "✘ Falta la variable APP_KEY. Genérala con:  php -r \"echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;\""
  echo "  y agrégala en Railway → Variables."
  exit 1
fi
case "$APP_DEBUG" in true|1) echo "✘ APP_DEBUG debe ser false en producción"; exit 1;; esac

# Con SQLite en un volumen (opcional) las bases viven en /data
if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ]; then
  mkdir -p /data/tenants
  export DB_DATABASE="${DB_DATABASE:-/data/central.sqlite}"
  [ -f "$DB_DATABASE" ] || touch "$DB_DATABASE"
fi
if [ "${TENANT_DB_DRIVER:-sqlite}" = "sqlite" ]; then
  mkdir -p /data/tenants
  # storage/app/tenants → volumen persistente
  if [ ! -L storage/app/tenants ]; then rm -rf storage/app/tenants && ln -s /data/tenants storage/app/tenants; fi
fi
mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs

php artisan optimize            # cachea config, rutas, eventos y vistas
# BD central (reintenta mientras la base de datos termina de arrancar)
tries=0
until php artisan migrate --force; do
  tries=$((tries + 1))
  [ "$tries" -ge 20 ] && { echo "✘ No se pudo conectar a la base de datos"; exit 1; }
  echo "… esperando a la base de datos ($tries/20)"; sleep 3
done
php artisan gp:consolidate || echo "⚠ Algún negocio no se pudo pasar a la BD de su dueño (ver arriba)"
php artisan tenants:migrate || echo "⚠ Alguna BD no se pudo migrar (ver arriba)"

# Tareas programadas (borrar sesiones caducadas, respaldos si están activados)
php artisan schedule:work >/dev/null 2>&1 &

echo "✔ GesteProduc escuchando en el puerto ${PORT}"
exec frankenphp run --config /app/docker/Caddyfile
