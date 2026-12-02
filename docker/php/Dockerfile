FROM php:8.3-fpm

# Системные библиотеки для PostgreSQL, интернационализации (intl) и архивов (zip)
RUN apt-get update && apt-get install -y \
    git \
    unzip \
    libpq-dev \
    libicu-dev \
    libzip-dev \
    && docker-php-ext-install \
        pdo_pgsql \
        intl \
        zip \
        opcache \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/*

# Копируем Composer из официального образа (без ручной установки)
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html