FROM php:8.2-apache

# System dependencies: pdftotext (poppler-utils), zip libs
RUN apt-get update && apt-get install -y --no-install-recommends \
        poppler-utils \
        libzip-dev \
        libcurl4-openssl-dev \
        libonig-dev \
        libpng-dev \
        libjpeg-dev \
        unzip \
    && docker-php-ext-install \
        pdo_mysql \
        curl \
        zip \
        mbstring \
        gd \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

# PHP upload/execution settings for large file parsing
RUN echo "upload_max_filesize = 50M\n\
post_max_size = 60M\n\
max_execution_time = 600\n\
max_input_time = 300\n\
memory_limit = 512M\n\
file_uploads = On" > /usr/local/etc/php/conf.d/uploads.ini

WORKDIR /var/www/html

COPY . /var/www/html/

RUN chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html

EXPOSE 80
