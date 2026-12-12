# Contributing

Thanks for helping improve docling-php.

## Setup

```bash
composer install
php bin/docling doctor
```

## Tests

```bash
php tests/smoke.php          # 9 formats, self-generated fixtures, offline
php tests/features.php       # exports, chunking, provenance, edge cases (266 checks)
php tests/i18n.php           # text round-trip + OCR matrix (skips missing models)
php tests/all_formats.php    # every format + structural parity vs python docling
php tests/gen_complex.php && php tests/bench_complex.php
```

`tests/all_formats.php` needs a Python environment with docling for the parity
half (`.venv/bin/python` is used automatically):

```bash
uv venv .venv --python 3.12
uv pip install --python .venv/bin/python docling python-docx python-pptx openpyxl odfdo
```

Without it, only the PHP-side structure checks run.

## Architecture

- [`src/Reader`](src/Reader) — one reader per input format.
- [`src/Layout`](src/Layout) — geometric layout (columns, reading order, tables).
- [`src/Driver`](src/Driver) — native driver + docling-serve driver.
- [`src/Support`](src/Support) — process/parallel/zip/OCR/env helpers.
- [`src/DoclingDocument.php`](src/DoclingDocument.php) — data model + exporters.

## Pull requests

Please run `php tests/smoke.php`, `php tests/features.php` and
`php tests/all_formats.php` before opening a PR, and add a fixture or a check
for any new behaviour.
