FROM php:8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev \
    && docker-php-ext-install mbstring pdo_mysql \
    && rm -rf /var/lib/apt/lists/* \
    && printf '%s\n' \
        'upload_max_filesize=6M' \
        'post_max_size=8M' \
        > /usr/local/etc/php/conf.d/beanstack-uploads.ini

WORKDIR /var/www/html
COPY . .

RUN mkdir -p /var/www/html/assets/uploads/recipes \
    && chown -R www-data:www-data /var/www/html

EXPOSE 80
