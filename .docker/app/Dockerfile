FROM php:8.5-fpm

ARG UID=1000
ARG GID=1000

ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip curl \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions pdo_mysql redis pcntl bcmath opcache zip intl

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY php-fpm.conf /usr/local/etc/php-fpm.d/zz-pool.conf

# -o permite UID/GID repetidos (ex.: GID 20 "staff" do macOS), evitando arquivos de root no bind mount.
RUN groupadd -o -g ${GID} app \
    && useradd -o -u ${UID} -g ${GID} -m -s /bin/sh app \
    && mkdir -p /var/www/html \
    && chown app:app /var/www/html

WORKDIR /var/www/html
USER app

EXPOSE 9000
CMD ["php-fpm"]
