# Clean-room acceptance test.
#
# php:8.3-cli ships WITHOUT ext-zip, ext-gd, poppler, tesseract, antiword or
# whisper. If a format converts here, it converts after a bare
# `composer require` on any machine.
FROM php:8.3-cli

# git + unzip are Composer's own requirements. libzip-dev + `docker-php-ext-install
# zip` satisfies this package's declared ext-zip requirement - exactly what a
# user does after composer tells them the extension is missing.
# Still absent on purpose: poppler, tesseract, antiword, whisper, ext-gd.
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip libzip-dev \
    && docker-php-ext-install zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# the package under test, wired in as a local path repository
COPY . /pkg

RUN composer init --no-interaction --name=cleanroom/test --quiet \
    && composer config repositories.docling-php path /pkg \
    && composer require nguyenthuan2412/docling-php:dev-main --no-interaction --no-progress

COPY docker/convert-all.php /app/convert-all.php

CMD ["php", "/app/convert-all.php"]
