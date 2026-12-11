#!/bin/sh
set -e

# Validar variables críticas requeridas (nunca imprimir valores)
if [ -z "$APP_KEY" ]; then
    echo "ERROR FATAL: Falta la variable de entorno requerida APP_KEY." >&2
    exit 1
fi

if [ -z "$JWT_SECRET" ]; then
    echo "ERROR FATAL: Falta la variable de entorno requerida JWT_SECRET." >&2
    exit 1
fi

if [ "$APP_ENV" = "production" ]; then
    missing_prod_vars=""
    [ -z "$MAIL_FROM_ADDRESS" ] && missing_prod_vars="$missing_prod_vars MAIL_FROM_ADDRESS"
    [ -z "$FRONTEND_URL" ] && missing_prod_vars="$missing_prod_vars FRONTEND_URL"

    if [ -n "$missing_prod_vars" ]; then
        echo "ERROR FATAL: Faltan variables de entorno requeridas en produccion:$missing_prod_vars" >&2
        exit 1
    fi
fi

# Asignar DATABASE_URL a DB_URL si está presente en Render
if [ -n "$DATABASE_URL" ] && [ -z "$DB_URL" ]; then
    export DB_URL="$DATABASE_URL"
fi

if [ -z "$DB_CONNECTION" ]; then
    export DB_CONNECTION=pgsql
fi

# Validar configuración completa de base de datos antes de iniciar
if [ "$DB_CONNECTION" != "sqlite" ]; then
    if [ -z "$DB_URL" ] && [ -z "$DATABASE_URL" ]; then
        missing_db_vars=""
        [ -z "$DB_HOST" ] && missing_db_vars="$missing_db_vars DB_HOST"
        [ -z "$DB_DATABASE" ] && missing_db_vars="$missing_db_vars DB_DATABASE"
        [ -z "$DB_USERNAME" ] && missing_db_vars="$missing_db_vars DB_USERNAME"
        [ -z "$DB_PASSWORD" ] && missing_db_vars="$missing_db_vars DB_PASSWORD"

        if [ -n "$missing_db_vars" ]; then
            echo "ERROR FATAL: Configuracion de base de datos incompleta. Define DATABASE_URL/DB_URL o faltan:$missing_db_vars" >&2
            exit 1
        fi
    fi
fi

# Limpiar cachés previas de configuración y rutas
echo "Clearing Laravel configuration cache..."
php artisan config:clear
php artisan route:clear

# Ejecutar migraciones obligatorias y detener el arranque si fallan
echo "Running database migrations..."
if ! php artisan migrate --force; then
    echo "ERROR FATAL: Las migraciones de base de datos fallaron." >&2
    exit 1
fi

# Generar documentación Swagger solo fuera de producción
if [ "$APP_ENV" != "production" ]; then
    php artisan l5-swagger:generate || true
fi

# Preparar directorios temporales de Nginx para usuario no root y configurar puerto
PORT=${PORT:-8080}
mkdir -p /tmp/nginx_client_temp /tmp/nginx_proxy_temp /tmp/nginx_fastcgi_temp /tmp/nginx_uwsgi_temp /tmp/nginx_scgi_temp
sed "s/__PORT__/$PORT/g" /etc/nginx/nginx.conf.template > /tmp/nginx.conf

if ! nginx -e /dev/stderr -t -c /tmp/nginx.conf; then
    echo "ERROR FATAL: Configuración de Nginx inválida." >&2
    exit 1
fi

echo "Starting PHP-FPM and Nginx on port $PORT..."
php-fpm -F &
PHP_FPM_PID=$!

# Esperar brevemente a que PHP-FPM esté listo antes de abrir Nginx
sleep 1
if ! kill -0 "$PHP_FPM_PID" 2>/dev/null; then
    echo "ERROR FATAL: PHP-FPM no pudo iniciar." >&2
    exit 1
fi

nginx -e /dev/stderr -c /tmp/nginx.conf -g "daemon off;" &
NGINX_PID=$!

cleanup() {
    kill -TERM "$NGINX_PID" "$PHP_FPM_PID" 2>/dev/null || true
    wait "$NGINX_PID" 2>/dev/null || true
    wait "$PHP_FPM_PID" 2>/dev/null || true
}
trap cleanup INT TERM

while kill -0 "$PHP_FPM_PID" 2>/dev/null && kill -0 "$NGINX_PID" 2>/dev/null; do
    sleep 2 &
    wait $! || true
done

echo "ERROR FATAL: Uno de los procesos (PHP-FPM o Nginx) terminó inesperadamente." >&2
cleanup
exit 1
