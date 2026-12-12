# Codespaces/devcontainer image for docling-php.
#
# Enables ONLY the PHP extensions declared in composer.json's require section
# (ext-zip, ext-dom, ext-xmlreader). Nothing else is installed here: no poppler,
# no tesseract, no antiword - those stay opt-in via
# `php vendor/bin/docling setup --yes`.
FROM mcr.microsoft.com/devcontainers/php:1-8.3-bookworm

USER root

# libzip-dev / libxml2-dev are the compile-time headers for those extensions.
# Everything is baked into the image, so container startup does no work at all.
RUN set -eux; \
    missing=""; \
    for ext in zip dom xmlreader; do \
        php -m | grep -qi "^${ext}$" || missing="${missing} ${ext}"; \
    done; \
    if [ -n "${missing}" ]; then \
        apt-get update; \
        apt-get install -y --no-install-recommends libzip-dev libxml2-dev; \
        for ext in ${missing}; do docker-php-ext-install "${ext}"; done; \
        rm -rf /var/lib/apt/lists/*; \
    fi; \
    php -m | grep -E '^(zip|dom|xmlreader)$'

USER vscode
