FROM php:8.2-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
      libcurl4-openssl-dev \
      libonig-dev \
      pkg-config \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql curl mbstring \
    && a2enmod rewrite headers expires deflate \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
COPY . /var/www/html/

# Apache listens on Railway's PORT (configured by docker-entrypoint.sh).
RUN sed -i 's/Listen 80/Listen 8080/' /etc/apache2/ports.conf \
    && sed -i 's/<VirtualHost \*:80>/<VirtualHost *:8080>/' /etc/apache2/sites-available/000-default.conf \
    && sed -i 's#DocumentRoot /var/www/html#DocumentRoot /var/www/html\n    <Directory /var/www/html>\n        AllowOverride All\n        Require all granted\n    </Directory>#' /etc/apache2/sites-available/000-default.conf \
    && printf '\n# Railway public HTTPS host: prevent Apache-generated redirects exposing the internal port.\nServerName paweb-production.up.railway.app:443\nUseCanonicalName On\nSetEnvIf X-Forwarded-Proto \"^https$\" HTTPS=on\n' >> /etc/apache2/apache2.conf \
    && chown -R www-data:www-data /var/www/html \
    && chmod +x /var/www/html/docker-entrypoint.sh

EXPOSE 8080
ENTRYPOINT ["/var/www/html/docker-entrypoint.sh"]
