FROM php:8.2-fpm

# Instalar dependencias del sistema, Nginx y extensiones de PHP necesarias (incluye WebP y EXIF)
RUN apt-get update && apt-get install -y --no-install-recommends \
    nginx \
    libpq-dev \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libwebp-dev \
    zip \
    unzip \
    git \
    curl \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install pdo pdo_pgsql gd exif \
    && mkdir -p /var/log/nginx /var/lib/nginx \
    && chown -R www-data:www-data /var/log/nginx /var/lib/nginx \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Instalar Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Aumentar límites de PHP para payloads grandes (CV PDF base64)
RUN echo "post_max_size = 50M" >> /usr/local/etc/php/conf.d/uploads.ini \
    && echo "upload_max_filesize = 50M" >> /usr/local/etc/php/conf.d/uploads.ini \
    && echo "memory_limit = 256M" >> /usr/local/etc/php/conf.d/uploads.ini

WORKDIR /app

# 1. Copiar manifiestos de dependencias para optimizar la caché de capas
COPY composer.json composer.lock ./

# 2. Instalar dependencias de producción antes de copiar el código fuente
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-scripts

# 3. Copiado selectivo en lista blanca (Whitelist) de archivos productivos de Laravel
# Elimina 'COPY . .' para prevenir fuga accidental de secretos o artefactos de desarrollo (CWE-200 / S6476)
COPY app/ ./app/
COPY bootstrap/ ./bootstrap/
COPY config/ ./config/
COPY database/ ./database/
COPY public/ ./public/
COPY resources/ ./resources/
COPY routes/ ./routes/
COPY storage/ ./storage/
COPY artisan ./artisan

# 4. Asegurar directorios de runtime requeridos por Laravel
RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data /app/storage /app/bootstrap/cache \
    && chmod -R 775 /app/storage /app/bootstrap/cache

# Copiar configuración de Nginx, pool PHP-FPM y script de inicio
COPY docker/nginx.conf.template /etc/nginx/nginx.conf.template
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-genesis.conf
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

USER www-data

EXPOSE 8080

# Healthcheck: Render verifica que la app responde antes de marcarla Live
HEALTHCHECK --interval=30s --timeout=10s --start-period=90s --retries=3 \
    CMD curl -f http://127.0.0.1:${PORT:-8080}/api/health || exit 1

ENTRYPOINT ["docker-entrypoint.sh"]
