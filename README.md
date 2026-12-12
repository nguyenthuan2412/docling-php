# docling-php

[![CI](https://github.com/nguyenthuan2412/docling-php/actions/workflows/ci.yml/badge.svg)](https://github.com/nguyenthuan2412/docling-php/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D8.2-777bb4?logo=php&logoColor=white)](composer.json)
[![License: MIT](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

**English** · [Tiếng Việt](README.vi.md)

Docling-compatible document conversion for PHP — one `composer require`, no Python, no model download.

Reads PDF, DOCX, PPTX, XLSX, HTML, Markdown, AsciiDoc, CSV, WebVTT, XML/JATS, images and DoclingDocument JSON, and emits the same `DoclingDocument` structure docling produces (JSON + Markdown), so downstream RAG/LLM code is portable between the two.

## Installation

```bash
composer require nguyenthuan2412/docling-php
```

Composer installs `smalot/pdfparser` for you, so PDF works with no system binaries. It also refuses to install when `ext-zip`, `ext-dom` or `ext-xmlreader` are missing — see [Requirements](#requirements). Clean-room proof: [`docker/Dockerfile`](docker/Dockerfile).

> Installing from a pre-release branch? See [Pre-release builds](#pre-release-builds).

## Quick start

```php
use DoclingPhp\Converter;

$document = Converter::make()->convert('report.pdf');

echo $document->markdown();          // GFM markdown
$document->saveJson('report.json');  // DoclingDocument JSON
```

---

## Supported formats

| Format | Extension | Native reader | Notes |
|---|---|---|---|
| PDF | `.pdf` | poppler `pdftohtml -xml` → geometric layout | password via `extra['password']` |
| Word | `.docx`, `.dotx` | streaming `XMLReader` | headings, lists, tables |
| Word legacy | `.doc`, `.dot` | `antiword` / `catdoc` | else escalates to ML |
| PowerPoint | `.pptx` | streaming `XMLReader` | slides, tables, title detection |
| Excel | `.xlsx` | streaming `XMLReader` | shared strings, sparse cells, per-sheet tables |
| HTML | `.html`, `.htm`, `.xhtml` | DOM + XPath | headings, tables, images |
| Markdown | `.md`, `.markdown` | single-pass parser | headings, GFM tables, code fences |
| AsciiDoc | `.adoc`, `.asciidoc` | single-pass parser | sections, `|===` tables, lists |
| CSV / TSV | `.csv`, `.tsv` | `fgetcsv` | delimiter auto-detect, header-aware |
| WebVTT | `.vtt` | cue parser | timestamp kept in `prov` |
| XML / JATS | `.xml`, `.nxml` | streaming `XMLReader` | article-title, sec nesting, table-wrap |
| Images | `.png`, `.jpg`, `.tiff`, `.bmp`, `.webp`, `.gif` | `tesseract` (if installed) | OCR |
| Audio | `.wav`, `.mp3`, `.m4a`, `.flac`, `.ogg` | `whisper.cpp` or ML driver | ASR |
| Docling JSON | `.json` | native import | also unwraps docling-serve envelopes |

---

## Why it is faster than docling

docling runs a **neural layout model on every page** (RT-DETR/Heron), **TableFormer on every table** and OCR on every scan. That is ~150–600 ms per page of pure inference, plus a 2–5 s cold start to import torch.

docling-php removes that cost entirely for digital documents:

| Step | docling | docling-php |
|---|---|---|
| Process start | 2–5 s (torch import) | ~25 ms |
| Text + bbox extraction | render page → DETR forward | poppler C++ (`pdftohtml -xml`) |
| Reading order | layout model | x-projection + gap clustering, O(n log n) |
| Headings | layout classes | font-size ratio vs body size |
| Tables | TableFormer (500–2000 ms/table) | cell-count consistency heuristic (~1 ms) |
| Table cells | model output | whitespace-cell split |

Measured on this repo's smoke fixtures (PHP 8.3, Apple Silicon):

```
fmt    blocks   tables         ms  peak
docx        6        1        1.1  4.0 MB
pdf         7        0       33.1  4.0 MB   <- 2 pages, includes poppler spawn
html        6        1        0.4  4.0 MB
md          7        1        0.1  4.0 MB
csv         1        1        0.1  4.0 MB
txt         4        0        0.1  4.0 MB
adoc        7        1        0.1  4.0 MB
vtt         2        0        0.1  4.0 MB
jats        6        1        0.1  4.0 MB
```

Warm runs are faster still (poppler process spawn amortises):

```
$ php bin/docling bench tests/tmp/sample.pdf -n 5
sample.pdf   min 9.8 ms | median 10.1 ms | max 26.6 ms | rss 4.0 MB
```

### Head-to-head vs python docling (measured, reproducible)

docling **2.158.0** + torch **2.15.0** in `.venv` (Python 3.12.16). Same machine, same PDF bytes, both warmed up, peak RSS from `getrusage(ru_maxrss)` on both sides.

**Cold** — a fresh process per document, i.e. what a CLI or queue worker pays:

| Fixture | docling-php | python docling | Speedup |
|---|---|---|---|
| `complex-two-column.pdf` (3 p) | 0.015 s | 3.444 s | **233x** |
| `complex-tables.pdf` (2 p, 23×4 grid) | 0.014 s | 4.916 s | **354x** |
| `complex-40p.pdf` (40 p) | 0.028 s | 8.153 s | **297x** |

docling spends ~1.1 s importing docling/torch and ~0.3 s building the converter before the first page is touched. docling-php loads nothing.

**Warm** — one long-lived process, models loaded, median of 3:

| Fixture | docling-php | python docling | Speedup | PHP peak RSS | docling peak RSS |
|---|---|---|---|---|---|
| `complex-two-column.pdf` | 0.012 s | 0.380 s | **31x** | 31 MB | 1618 MB |
| `complex-tables.pdf` | 0.012 s | 2.237 s | **185x** | 31 MB | 1618 MB |
| `complex-40p.pdf` | 0.026 s | 5.017 s | **194x** | 32 MB | 1618 MB |

**Speed only counts if the same text comes out.** The harness verifies that automatically — markdown stripped of syntax and whitespace:

| Fixture | docling-php chars | docling chars | Delta | Text |
|---|---|---|---|---|
| `complex-two-column.pdf` | 3,285 | 3,285 | 0.00% | identical |
| `complex-tables.pdf` | 1,066 | 1,066 | 0.00% | identical |
| `complex-40p.pdf` | 126,485 | 125,710 | 0.61% | differs slightly |

Cell-level spot check on the table fixture: `Widget-` 44 vs 44, `Backordered` 14 vs 14, `In stock` 30 vs 30. Raw markdown is longer on the docling side only because its exporter pads cells to align columns.

How to read these numbers honestly:

- The cold ratio (~300x) is dominated by docling's 1.4 s of import + model construction. It is **not** a per-page measure.
- The warm ratio ranges 31x → 194x and grows with pages and tables; on a 3-page file docling's fixed ~0.4 s overhead shrinks the ratio.
- docling's RSS includes mmap'd torch weights and grows with the document; PHP stays ~31 MB. Part of docling's RSS is shareable, so the ratio is not the whole story.
- Fixtures are synthetic text-layer PDFs, which is docling-php's best case. Scanned pages would need `tesseract` on our side to be comparable, so they are excluded.

```bash
php tests/gen_complex.php
php tests/compare.php        # writes COMPARISON.md
```

Full method, caveats and the "where docling wins" list: [`COMPARISON.md`](COMPARISON.md).
---

## Memory model

| Technique | Effect |
|---|---|
| `XMLReader` (SAX) for DOCX/PPTX/XLSX instead of `simplexml_load_string` | 50 MB docx: ~500 MB → **~5 MB** |
| PDF pages parsed one at a time from a generator, page object released after emit | peak = one page, not the whole file |
| Block/table cells stored as flat arrays, not objects | ~10x less per-cell overhead |
| `DoclingDocument::saveJson()` streams to disk | no giant JSON string in RAM |
| Readers write directly into the target document | no duplicate intermediate tree |

---

## Parallelism (Swoole / pcntl)

`Support\Parallel` picks the best backend automatically:

| Strategy | When | Notes |
|---|---|---|
| `swoole` | extension present (default) | coroutines + `SWOOLE_HOOK_PROC`; no forks, so it is safe inside a Swoole HTTP/WS worker |
| `pcntl` | CLI | fork per job; the child exits, so the OS reclaims its RSS |
| `serial` | fallback | plain loop |

```php
ConvertOptions::make()
    ->withWorkers(8)
    ->withParallel(ConvertOptions::PARALLEL_SWOOLE); // auto | swoole | pcntl | serial
```

Subprocess fan-out uses [`AsyncExec`](src/Support/AsyncExec.php:21), which calls the native, non-blocking `Swoole\Coroutine\System::exec()` — **not** `SWOOLE_HOOK_PROC`. That distinction matters: hooking `proc_open`/`stream_select` measured 50–90% *slower* than plain blocking I/O.

Measured on a 500-page mixed layout PDF (PHP 8.3, Apple Silicon):

| Mode | best | median |
|---|---|---|
| serial | 179 ms | 180 ms |
| pcntl × 4 | 148 ms | 152 ms |
| swoole × 4 | 147 ms | 148 ms |

Text extraction is already cheap (poppler is C, ~0.35 ms/page), so splitting it yields ~18%, not 4×. **OCR is the real target**: each page spawns a tesseract process (1–3 s), so OCR pages are dispatched with 4 workers by default — opt out with `withWorkers(1)`.

---

## GPU

PHP has no CUDA/ROCm bindings, so GPU acceleration is **routing**, not in-process kernels:

```bash
# on a GPU machine
docling-serve run --device cuda
```

```php
$converter = Converter::make()->serve('http://gpu-box:5001');
$document = $converter->convert('scanned-report.pdf', ConvertOptions::make()->withLayout('ml'));
```

Or via environment: `DOCLING_SERVE_URL=http://gpu-box:5001`.

Notes:

- The native driver is CPU-only **on purpose** — it is already ~10 ms/page, so a GPU round-trip would be slower.
- `Support\Device::detect()` reports CUDA/Metal availability and resolves `device=auto` → `cuda` > `mps` > `cpu`.
- For custom GPU backends (e.g. ONNX Runtime + CUDA EP through `ext-ffi`), implement `Contract\DriverInterface` and register it with `Converter::withDriver()`.

---

## Layout modes

```php
use DoclingPhp\ConvertOptions;

ConvertOptions::make()
    ->withLayout(ConvertOptions::LAYOUT_AUTO)      // default: native, escalate if empty
    ->withLayout(ConvertOptions::LAYOUT_HEURISTIC) // native only, fastest
    ->withLayout(ConvertOptions::LAYOUT_ML)        // docling-serve first (full parity)
    ->withOcr(true)
    ->withTableStructure(true)
    ->withImages(true)
    ->withMaxPages(50)
    ->withPageRange(['1-3', '7'])
    ->withDevice('cuda')
    ->withWorkers(8);
```

`auto` behaviour: run native; if the document comes back empty (scanned PDF with OCR unavailable, audio, legacy `.doc` without `antiword`), the next registered driver handles it.

---

## CLI

```bash
php bin/docling doctor                        # what is available on this machine
php bin/docling convert report.pdf            # -> report.md
php bin/docling convert a.docx --to=json      # -> a.json
php bin/docling convert scan.pdf --layout=ml --serve=http://gpu-box:5001
php bin/docling bench big.pdf -n 5
```

---

## Output shape

`DoclingDocument` mirrors docling's JSON:

```json
{
  "schema_name": "DoclingDocument",
  "body": { "children": [ { "$ref": "#/texts/0" } ] },
  "texts": [
    { "self_ref": "#/texts/0", "label": "title", "text": "...", "level": 1, "prov": [{ "page_no": 1 }] }
  ],
  "tables": [
    { "self_ref": "#/tables/0", "label": "table",
      "data": { "num_rows": 2, "num_cols": 2, "grid": [[{ "text": "Year" }]] } }
  ],
  "pictures": []
}
```

Useful helpers:

```php
$document->markdown();
$document->plainText();
$document->pageCount();
$document->tables()[0]->toRecords();  // [['Year' => '2024', 'Revenue' => '1.2M'], ...]
DoclingDocument::fromArray($array);   // round-trip
```

---

## Requirements

**Hard requirements** — declared in `composer.json`, so `composer require` itself fails with a clear message if one is missing:

| Requirement | Needed for |
|---|---|
| PHP >= 8.2 | everything |
| `ext-json`, `ext-mbstring` | everything |
| `ext-xmlreader` | DOCX / PPTX / XLSX / XML / JATS |
| `ext-zip` | DOCX / PPTX / XLSX containers |
| `ext-dom` | HTML |
| `smalot/pdfparser` | PDF (installed automatically by composer) |

Composer refuses to install when one is absent:

```
Root composer.json requires PHP extension ext-zip * but the ext-zip package is disabled.
Install it (e.g. `docker-php-ext-install zip`, `apt install php8.3-zip`, `brew install php`) and re-run.
```

**Optional** — only for formats that inherently need native software:

| Optional | Enables |
|---|---|
| poppler (`pdftohtml`, `pdftotext`, `pdfimages`, `pdftoppm`) | faster/higher-fidelity PDF layout + embedded image extraction |
| `tesseract` | image OCR, scanned PDFs |
| `antiword` / `catdoc` | legacy `.doc` |
| `whisper.cpp` | audio transcription |
| `ext-swoole` | coroutine parallelism (preferred inside a Swoole server) |
| `ext-pcntl` | fork parallelism for CLI (used when Swoole is absent) |
| docling-serve | ML layout/table/formula parity + GPU |

Check with `php bin/docling doctor`.

### Clean-room verification

[`docker/Dockerfile`](docker/Dockerfile) builds `php:8.3-cli` with **only** Composer's own prerequisites (git, unzip) plus `ext-zip`, then requires the package through a path repository and converts every fixture. No poppler, no tesseract, no antiword, no GD.

```bash
docker build -f docker/Dockerfile -t docling-php-cleanroom .
docker run --rm docling-php-cleanroom
```

Result on that container (PHP 8.3.37, ext-zip=yes, no external binaries):

| Fixture | Result |
|---|---|
| `sample.pdf` (2 p) | ok — 2 pages, 7 texts |
| `complex-two-column.pdf` (3 p) | ok — 12 texts, column order preserved |
| `complex-tables.pdf` (2 p, 23×4 grid) | ok — **2 tables detected** |
| `complex-40p.pdf`, `big.pdf` (200 p), `complex-large.pdf` (500 p) | ok — 500 pages in 442 ms |
| `sample.docx` | ok — 5 texts, 1 table |
| `sample.pptx` | ok — 2 slides, 2 tables |
| `sample.xlsx` | ok — 1 table |
| `sample.html`, `.md`, `.adoc`, `.vtt`, `.xml` (JATS), `.csv`, `.txt` | ok |
| `complex-image.png`, `complex-scan-page.jpg`, `complex-scanned.pdf` | FAIL — needs `tesseract` (or docling-serve); the error says so explicitly |

22 of 25 fixtures convert with nothing but `composer require`; the 3 remaining are OCR, which no PHP-only package can do.

### Optional native dependencies (one command)

```bash
php vendor/bin/docling setup            # show what is missing + the exact command for this OS
php vendor/bin/docling setup --yes      # run it (apt/dnf/pacman/apk/brew/choco/scoop)
php vendor/bin/docling setup --only=ocr --yes
```

Detects **Homebrew** on macOS, **apt / dnf / pacman / apk / zypper** on Linux (`choco` / `scoop` on Windows), and prints copy-paste instructions when neither is available.

| Platform | Command it runs |
|---|---|
| macOS | `brew install poppler tesseract antiword` |
| Debian / Ubuntu | `apt-get update` then `apt-get install -y poppler-utils tesseract-ocr antiword` |
| Fedora / RHEL | `dnf install -y poppler-utils tesseract antiword` |
| Arch | `pacman -S --noconfirm poppler tesseract antiword` |
| Alpine | `apk add --no-cache poppler-utils tesseract-ocr antiword` |
| openSUSE | `zypper install -y poppler-tools tesseract-ocr antiword` |

**Why this is not automatic.** Composer only executes `scripts` declared by the **root** project; a dependency's scripts are deliberately ignored. A package can hook installation only as a **composer-plugin**, and Composer 2 makes the consumer opt in first:

```bash
composer config allow-plugins.nguyenthuan2412/docling-php-installer true
composer require nguyenthuan2412/docling-php-installer
```

That installer package is optional - without it, the two-command flow above is the entire setup for OCR/audio/legacy `.doc`.

---

## Honest limitations

- **Heading levels on the pure-PHP PDF path.** poppler gives font sizes, so headings come out as `#`/`##`. `smalot/pdfparser` exposes text matrices but not font metrics, so on that path headings are structurally separate blocks without a reliable level. Install poppler if heading hierarchy matters.

- **Tables without ruling lines** in PDFs: the whitespace heuristic can merge or split columns where TableFormer would not. Route those documents through `LAYOUT_ML`.
- **Scanned PDFs** need `tesseract` + `pdftoppm`; without them the reader throws and `auto` escalates to the ML driver.
- **Picture classification / description, formula recognition, code enrichment** are ML features — available only through docling-serve.
- **Audio** requires an ASR backend (`whisper.cpp` model or docling-serve).
- Handwritten text and non-Latin scripts depend entirely on the installed OCR/ASR engine.

---

## Troubleshooting

### Already ran `composer require`, still get "No PDF backend available"?

Composer pins a VCS package to the commit it resolved at install time. Update it explicitly:

```bash
composer update nguyenthuan2412/docling-php
```

That message only exists in builds from before `smalot/pdfparser` became a hard requirement; current builds cannot emit it.

### `composer require` fails with "requires PHP extension ext-zip"

Install the extension, then re-run: `docker-php-ext-install zip` (official images), `apt install php8.3-zip` (Debian/Ubuntu), or enable `extension=zip` in `php.ini`.

## CI (GitHub Actions, Linux)

[`.github/workflows/ci.yml`](.github/workflows/ci.yml) runs three jobs on `ubuntu-latest`:

| Job | What it proves |
|---|---|
| `composer require (no system tools)` | asserts the runner has **no** `pdftohtml`/`pdftotext`/`tesseract`/`antiword`, installs the package into an empty project with a path repository, converts 12 fixtures through `vendor/autoload.php`, and checks that composer **refuses** to install when `ext-zip` is disabled |
| `PHP 8.2 / 8.3 / 8.4` | `composer validate --strict`, 9-format smoke, hard fixtures + quality assertions, pure-PHP PDF backend (`DOCLING_PDF_BACKEND=pure`), `bin/docling doctor` |
| `docker clean room (php:8.3-cli)` | builds [`docker/Dockerfile`](docker/Dockerfile) and converts 25 fixtures inside it; OCR-only fixtures are explicitly listed as expected failures |

Latest run on this commit:

```
✓ composer require (no system tools)   12 fixture(s), 0 failure(s)
✓ PHP 8.2 / 8.3 / 8.4                 ALL CHECKS PASSED
✓ docker clean room                 19 ok, 3 skipped (OCR), 0 failures
```

## Pre-release builds

The package is not on Packagist yet, so composer cannot resolve it by name. Point composer at this repository once, then require it:

```bash
composer config repositories.docling-php vcs https://github.com/nguyenthuan2412/docling-php
composer require nguyenthuan2412/docling-php:dev-main
```

Remove that extra repository entry after the first Packagist release.

## Development

```bash
php tests/smoke.php        # 9 formats, builds its own fixtures, no network, no composer install
composer bench             # hard fixtures: 2-column, 4-column tables, scanned/bitmap, 500 pages
php bin/docling doctor     # what this machine can actually do
```

`composer bench` writes [`BENCHMARK.md`](BENCHMARK.md) with the numbers this machine measured. What the stress suite covers:

| Fixture | Verifies |
|---|---|
| `complex-two-column.pdf` (3 pages) | column gutter detection, per-column reading order, spanning heading |
| `complex-tables.pdf` (2 pages, 23×4 grid) | same-baseline cell assembly, cell-count consistency, header = first row |
| `complex-scanned.pdf` (embedded JPEG) | no text layer → OCR path or a clear error, never silent corruption |
| `complex-image.png` (dense text + grid) | image OCR entry point |
| `complex-large.pdf` (500 pages, mixed 1/2 column) | throughput, RSS flatness, chunked parallelism |

Not covered by the suite (needs external software): OCR/dictation accuracy, encrypted PDFs, RTL and CJK layouts, real-world scanned scans with skew/noise.

## License

MIT.
