# Produktiv-Image: PHP 8.3 + Apache, SQLite-Datenbank im Volume.
# Bauen (aus dem Repo-Wurzelverzeichnis): docker build -f deploy/Dockerfile -t planbar .
# Die offiziellen PHP-Images enthalten bereits pdo_sqlite, curl, openssl, mbstring, dom und iconv.
FROM php:8.3-apache-bookworm

RUN a2enmod rewrite headers remoteip \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY deploy/php.ini "$PHP_INI_DIR/conf.d/zz-planbar.ini"
COPY deploy/apache.conf /etc/apache2/sites-available/000-default.conf

WORKDIR /var/www/app
# Code gehört root und ist für Apache nur lesbar. Beschreibbar ist nur var/ (Volume).
COPY public/ public/
COPY src/ src/
COPY bin/ bin/
# config.php liest alle Einstellungen aus Umgebungsvariablen (env_file .env, siehe deploy/env.example)
COPY deploy/config.env.php config.php
RUN mkdir -p var && chown www-data:www-data var && chmod 770 var

VOLUME ["/var/www/app/var"]
EXPOSE 80

HEALTHCHECK --interval=15s --timeout=5s --start-period=30s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1/") === false ? 1 : 0);'
