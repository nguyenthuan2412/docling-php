#!/usr/bin/env bash
#
# Codespaces bootstrap: enables ONLY the PHP extensions declared in
# composer.json require (ext-zip, ext-dom, ext-xmlreader).
#
# Nothing else is installed - no poppler, no tesseract, no antiword. Those are
# optional accelerators; run `php vendor/bin/docling setup --yes` if you want
# them.
set -euo pipefail

missing=()

for ext in zip dom xmlreader; do
    if ! php -m | grep -qi "^${ext}$"; then
        missing+=("$ext")
    fi
done

if [ ${#missing[@]} -eq 0 ]; then
    echo "All required PHP extensions are already enabled: zip dom xmlreader"
    exit 0
fi

echo "Missing PHP extensions: ${missing[*]}"

if command -v docker-php-ext-install >/dev/null 2>&1; then
    # libzip-dev/libxml2-dev are the compile-time headers for those extensions
    # and nothing more. dom and xmlreader usually ship already.
    build_deps=()
    for ext in "${missing[@]}"; do
        case "$ext" in
            zip) build_deps+=("libzip-dev") ;;
            dom|xmlreader|simplexml) build_deps+=("libxml2-dev") ;;
        esac
    done

    if [ ${#build_deps[@]} -gt 0 ]; then
        unique_deps=$(printf '%s\n' "${build_deps[@]}" | sort -u | tr '\n' ' ')
        # shellcheck disable=SC2086
        sudo apt-get update -qq && sudo apt-get install -y --no-install-recommends $unique_deps
    fi

    for ext in "${missing[@]}"; do
        sudo docker-php-ext-install "$ext"
    done
else
    # distro-packaged PHP (module names differ)
    sudo apt-get update -qq
    for ext in "${missing[@]}"; do
        case "$ext" in
            zip) sudo apt-get install -y --no-install-recommends php-zip ;;
            dom|xmlreader) sudo apt-get install -y --no-install-recommends php-xml ;;
        esac
    done
fi

echo "--- result ---"
php -v | head -1

for ext in zip dom xmlreader; do
    if php -m | grep -qi "^${ext}$"; then
        echo "  ext-${ext}: ok"
    else
        echo "  ext-${ext}: MISSING"
    fi
done

echo
echo "Next: composer install && php vendor/bin/docling doctor"
echo "Optional OCR/poppler: php vendor/bin/docling setup --yes"
