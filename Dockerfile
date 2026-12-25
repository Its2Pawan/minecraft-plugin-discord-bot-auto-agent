# Its2Pawan AI Builder — Docker image (PHP 8.3 + Apache, PDO SQLite).
#
#   docker build -t its2pawan-ai-builder .
#   docker run -d -p 8080:80 -v ai-builder-storage:/var/www/html/storage \
#       -e ADMIN_EMAIL=you@example.com its2pawan-ai-builder
#
# Or simply: docker compose up -d   (see docker-compose.yml)
#
# Only public/ is the document root, so .env, src/ and storage/ are never
# web-accessible. All mutable state (SQLite DB, sandboxes, logs, cache)
# lives in the /var/www/html/storage volume.

FROM php:8.3-apache

# System libraries for the PHP extensions the app uses:
# pdo_sqlite (database), zip (project downloads), curl (AI/payment APIs),
# mbstring, gd (images), xml.
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libzip-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libonig-dev \
        libxml2-dev \
        libcurl4-openssl-dev \
        libsqlite3-dev \
        curl \
        unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_sqlite \
        zip \
        curl \
        mbstring \
        gd \
        xml \
        opcache \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Serve from public/ only.
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' \
        /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' \
        /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

# Sensible production defaults; override via compose / -e flags.
# APP_KEY: set a real random value in production (openssl rand -hex 32).
ENV APP_NAME="Its2Pawan AI Builder" \
    APP_ENV=production \
    APP_DEBUG=false \
    APP_URL=http://localhost:8080 \
    APP_KEY=change-me-generate-a-real-key \
    ADMIN_EMAIL=admin@example.com \
    SIGNUP_CREDITS=100 \
    DB_DRIVER=sqlite \
    CURRENCY=INR \
    SESSION_SECURE=false

WORKDIR /var/www/html
COPY . /var/www/html

# Never bake a developer .env or local database into the image, and make
# storage writable by Apache. The app creates/migrates the SQLite DB and
# seeds plans automatically on first request (src/bootstrap.php).
RUN rm -f /var/www/html/.env \
    && rm -f /var/www/html/storage/*.sqlite \
             /var/www/html/storage/*.sqlite-journal \
             /var/www/html/storage/*.sqlite-wal \
             /var/www/html/storage/*.sqlite-shm \
    && mkdir -p /var/www/html/storage/logs \
                /var/www/html/storage/projects \
                /var/www/html/storage/sandboxes \
                /var/www/html/storage/cache \
                /var/www/html/storage/backups \
    && chown -R www-data:www-data /var/www/html/storage \
    && chmod -R 775 /var/www/html/storage \
    && chmod +x /var/www/html/cli /var/www/html/install.sh /var/www/html/update.sh

# Database + user projects survive container rebuilds via this volume.
VOLUME ["/var/www/html/storage"]

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD curl -fsS http://127.0.0.1/ >/dev/null || exit 1

CMD ["apache2-foreground"]
