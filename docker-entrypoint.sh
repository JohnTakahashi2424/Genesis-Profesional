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
<<<<<<< HEAD
fi

if [ "$APP_ENV" = "production" ]; then
    missing_prod_vars=""
    [ -z "$MAIL_FROM_ADDRESS" ] && missing_prod_vars="$missing_prod_vars MAIL_FROM_ADDRESS"
    [ -z "$FRONTEND_URL" ] && missing_prod_vars="$missing_prod_vars FRONTEND_URL"

    if [ -n "$missing_prod_vars" ]; then
        echo "ERROR FATAL: Faltan variables de entorno requeridas en produccion:$missing_prod_vars" >&2
        exit 1
    fi
=======
>>>>>>> efd7445a51b61d8e3d96ba9346d30d22828c5b4b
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

# Iniciar servidor Laravel en el puerto asignado por Render ($PORT)
PORT=${PORT:-8080}
echo "Starting Laravel server on port $PORT..."
exec php artisan serve --host=0.0.0.0 --port=$PORT
