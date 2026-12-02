#!/usr/bin/env bash
# Inicia GesteProduc en modo desarrollo:
#   API Laravel (8010) + frontend Vue (5173) + un puerto por negocio (5201…)
set -e
DIR="$(cd "$(dirname "$0")" && pwd)"

cd "$DIR/backend"
[ -f database/database.sqlite ] || touch database/database.sqlite
php artisan migrate --force          # BD central
php artisan gp:consolidate || true   # pasa las BD antiguas (una por negocio) a la BD de cada dueño
php artisan tenants:migrate || true  # BD de cada dueño (nuevas columnas/tablas)

# 4 workers: el servidor embebido de PHP con 1 solo worker se bloquea con varias pestañas abiertas
PHP_CLI_SERVER_WORKERS=4 php artisan serve --port=8010 --no-reload &
API_PID=$!

cd "$DIR/frontend"
[ -d node_modules ] || npm install
node portals.mjs &
PORTALS_PID=$!
trap 'kill $API_PID $PORTALS_PID 2>/dev/null' EXIT

echo
echo "  Plataforma:        http://localhost:5173"
echo "  Cada negocio:      http://<slug>.localhost:5173  o  http://localhost:<puerto>"
echo
npx vite --port 5173
