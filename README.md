# docling-php

[![CI](https://github.com/nguyenthuan2412/docling-php/actions/workflows/ci.yml/badge.svg)](https://github.com/nguyenthuan2412/docling-php/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D8.2-777bb4?logo=php&logoColor=white)](composer.json)
[![License: MIT](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

**English** · [Tiếng Việt](README.vi.md)

Docling-compatible document conversion for PHP: no Python, no model download.

Reads PDF, DOCX, PPTX, XLSX, ODT, EPUB, RTF, EML, HTML, Markdown, AsciiDoc, CSV, WebVTT, XML/JATS, images and DoclingDocument JSON, and emits the same `DoclingDocument` structure docling produces — so RAG/LLM code can switch between the two without changes.

---

## Install

```bash
composer require nguyenthuan2412/docling-php && php vendor/bin/docling setup --yes
```

The first command installs the library — enough on its own for **PDF, DOCX, PPTX, XLSX, HTML, Markdown, AsciiDoc, CSV, WebVTT, XML/JATS and Docling JSON**. The second installs the remaining optional tools for your OS (poppler, tesseract, antiword), which you want for **image OCR, scanned PDFs, legacy `.doc`, and the most accurate PDF layout**.

```bash
php vendor/bin/docling setup            # dry run: what is missing + the exact command for this OS
php vendor/bin/docling setup --only=ocr --yes
php vendor/bin/docling doctor           # verify
```

`setup` understands **macOS (Homebrew)** and **Linux (apt, dnf, pacman, apk, zypper)**; on Windows it tries `choco` / `scoop`, and prints copy-paste instructions when nothing is detected.

| Platform | Command it runs |
|---|---|
| macOS | `brew install poppler tesseract antiword` |
| Debian / Ubuntu | `apt-get update` then `apt-get install -y poppler-utils tesseract-ocr antiword` |
| Fedora / RHEL | `dnf install -y poppler-utils tesseract antiword` |
| Arch | `pacman -S --noconfirm poppler tesseract antiword` |
| Alpine | `apk add --no-cache poppler-utils tesseract-ocr antiword` |
| openSUSE | `zypper install -y poppler-tools tesseract-ocr antiword` |

## Quick start

```php
use DoclingPhp\Converter;
use DoclingPhp\ConvertOptions;

$document = Converter::make()->convert('report.pdf');

echo $document->markdown();           // GFM markdown
$document->saveJson('report.json');   // DoclingDocument JSON

foreach ($document->tables() as $table) {
    print_r($table->toRecords());     // [['Year' => '2024', 'Revenue' => '1.2M'], ...]
}

// Tune the pipeline
$options = ConvertOptions::make()
    ->withLayout(ConvertOptions::LAYOUT_HEURISTIC)  // auto | heuristic | ml
    ->withTableStructure(true)
    ->withOcr(true)
    ->withMaxPages(50);

$document = Converter::make($options)->convert('document.pdf');
```

## Requirements

**Required** — declared in `composer.json`, so a bare `composer require` fails immediately and names what is missing:

| Requirement | Used for |
|---|---|
| PHP >= 8.2 | everything |
| `ext-json`, `ext-mbstring` | everything |
| `ext-xmlreader` | DOCX / PPTX / XLSX / XML / JATS |
| `ext-zip` | DOCX / PPTX / XLSX containers |
| `ext-dom` | HTML |
| `smalot/pdfparser` | PDF |

**Optional** — installed by `docling setup`, only for formats that need native tools:

| Optional | Enables |
|---|---|
| poppler (`pdftohtml`, `pdftotext`, `pdftoppm`, `pdfimages`) | better PDF layout (font sizes → heading levels), embedded image extraction |
| `tesseract` | image OCR, scanned PDFs |
| `antiword` / `catdoc` | legacy `.doc` |
| `whisper.cpp` | audio transcription |
| `ext-swoole` / `ext-pcntl` | parallel page processing (coroutines / forks) |
| docling-serve | full ML feature set (layout model, TableFormer, formulas, picture classification) and GPU |

## What works, per format

| Format | Extensions | Needs | Notes |
|---|---|---|---|
| PDF | `.pdf` | **nothing** | pure-PHP backend out of the box; poppler improves layout accuracy |
| Word | `.docx`, `.dotx` | `ext-zip` | headings, lists, tables |
| Word legacy | `.doc`, `.dot` | `antiword` / `catdoc` | or route to docling-serve |
| OpenDocument | `.odt` | `ext-zip` | headings, paragraphs, tables |
| EPUB | `.epub` | `ext-zip` | spine chapters via the HTML reader |
| Rich Text | `.rtf` | nothing | basic text extraction |
| Email | `.eml` | nothing | subject + text/html (or text/plain) parts |
| PowerPoint | `.pptx` | `ext-zip` | slides, tables |
| Excel | `.xlsx` | `ext-zip` | sheets → tables |
| HTML | `.html`, `.htm`, `.xhtml` | `ext-dom` | headings, tables, images |
| Markdown | `.md`, `.markdown` | nothing | GFM tables, code fences |
| AsciiDoc | `.adoc`, `.asciidoc` | nothing | sections, `\|===` tables |
| CSV / TSV | `.csv`, `.tsv` | nothing | delimiter auto-detect |
| WebVTT | `.vtt` | nothing | timestamps kept in `prov` |
| XML / JATS | `.xml`, `.nxml` | nothing | article-title, `sec` nesting, `table-wrap` |
| Images | `.png`, `.jpg`, `.tiff`, `.bmp`, `.webp` | `tesseract` | OCR |
| Audio | `.wav`, `.mp3`, `.m4a`, `.flac`, `.ogg` | `whisper.cpp` or docling-serve | transcript |
| Docling JSON | `.json` | nothing | imports an existing DoclingDocument |

A clean `php:8.3-cli` container (no poppler, no tesseract) converts **19 of 25 fixtures**, including a 500-page PDF in 672 ms; the rest are OCR-only and say exactly which tool to install.

## Languages

OCR does not assume English. For each page it:

1. narrows the installed models to a script (Cyrillic → `rus`/`ukr`, Han → `chi_sim`/`chi_tra`/`jpn`, …) and adds `vie` + `eng` when present. OSD is only run when a non-Latin model is installed — a Latin-only install skips that process entirely,
2. runs **one** tesseract pass with the candidates combined (`-l vie+eng`),
3. reads the language off the resulting text with diacritic + stopword scoring (pure PHP), and reuses that choice for the rest of the document.

Because the combined pass *is* the OCR result there is no second run: roughly **1 process instead of OSD + one probe per candidate + the final OCR** (2-4x faster). Detection is cached per file signature, so repeated conversions skip the probe. `Ocr::explain()` keeps the old per-language mean-confidence diagnostics for tuning.

```php
ConvertOptions::make()->withExtra(['ocr_lang' => 'vie+eng']);   // explicit
ConvertOptions::make()->withExtra(['ocr_lang' => '*']);         // every installed model
```

```bash
php vendor/bin/docling convert cv.jpg --ocr-lang=vie+eng
DOCLING_OCR_LANG=deu+fra php vendor/bin/docling convert scan.pdf
php vendor/bin/docling convert scan.pdf --tessdata=.tessdata   # project-local models
```

Language data is installed by tesseract: `php vendor/bin/docling setup --only=ocr-langs --yes` (`tesseract-ocr-all` on Debian/Ubuntu, `tesseract-lang` on macOS).

Covered by [`tests/i18n.php`](tests/i18n.php): text round-trip for 16 languages through DOCX/HTML/Markdown/CSV, plus OCR for **22 languages** — `eng vie deu fra spa por ita pol ces tur hun rus ukr ell ara heb hin tha chi_sim chi_tra jpn kor`.

## How it works

1. **Extract** — poppler (`pdftohtml -xml`) or `smalot/pdfparser` text matrices for PDF; `XMLReader` streaming for DOCX/PPTX/XLSX; DOM/XPath for HTML.
2. **Analyse layout** ([`LayoutAnalyzer`](src/Layout/LayoutAnalyzer.php)) — column detection by x-projection, same-baseline runs merged into rows, reading order (spanning elements split the page into segments), headings by font-size ratio (or by line gaps when font metrics are unavailable), tables by cell-count consistency.
3. **Emit** — `DoclingDocument` (texts / tables / pictures + body order), Markdown, or streaming JSON.

No neural network runs inside PHP, so there is no cold start and memory stays flat as pages grow.

## Performance (measured, reproducible)

Against **docling 2.158.0 + torch 2.15.0** (Python 3.12.16) on the same machine and the same PDFs, models warm on both sides, peak RSS from `getrusage(ru_maxrss)`:

| Fixture | docling-php | python docling | Speedup |
|---|---|---|---|
| 3-page two-column PDF (warm) | 0.012 s | 0.380 s | **31x** |
| 2-page table PDF, 23×4 grid (warm) | 0.012 s | 2.237 s | **185x** |
| 40-page PDF (warm) | 0.026 s | 5.017 s | **194x** |
| 40-page PDF (cold, new process) | 0.028 s | 8.153 s | **297x** |

Peak RSS: **~31 MB** for docling-php versus **1618 MB** for docling.

Speed only counts if the same text comes out — markdown stripped of syntax and whitespace is **identical** on two fixtures (0.00% delta) and 0.61% apart on the 40-page file. Cell-level counts match exactly (`Widget-` 44 = 44, `Backordered` 14 = 14, `In stock` 30 = 30).

```bash
php tests/gen_complex.php
php tests/compare.php      # writes COMPARISON.md with your machine's numbers
```

Full method and caveats: [`COMPARISON.md`](COMPARISON.md) · [`BENCHMARK.md`](BENCHMARK.md).

## Configuration

```php
ConvertOptions::make()
    ->withLayout(ConvertOptions::LAYOUT_AUTO)       // auto | heuristic | ml
    ->withOcr(true)
    ->withTableStructure(true)
    ->withImages(true)                             // extract embedded images
    ->withPageRange(['1-3', '7'])
    ->withMaxPages(100)
    ->withWorkers(8)                               // page-level parallelism
    ->withParallel(ConvertOptions::PARALLEL_SWOOLE) // auto | swoole | pcntl | serial
    ->withDevice(ConvertOptions::DEVICE_AUTO)       // auto | cpu | cuda | mps (ML driver only)
    ->withProgress(fn (array $event) => true)       // per-reader/page events; false cancels
    ->withExtra(['password' => 'secret']);          // backend-specific passthrough
```

`LAYOUT_AUTO` runs the native driver first and escalates to docling-serve only when the document comes back empty (scanned PDF without OCR, audio, legacy `.doc`).

Force the composer-only PDF backend: `DOCLING_PDF_BACKEND=pure`.

**GPU:** PHP has no CUDA bindings, so GPU means routing ML work to a GPU-hosted docling-serve (`docling-serve run --device cuda`, then `Converter::make()->serve('http://gpu-box:5001')`). The native driver is CPU by design — it is ~0.3 ms/page.

## CLI

```bash
php vendor/bin/docling doctor                 # environment report
php vendor/bin/docling convert a.pdf          # -> a.md
php vendor/bin/docling convert a.docx --to=json
php vendor/bin/docling convert a.pdf --to=html
php vendor/bin/docling convert a.pdf --to=doctags
php vendor/bin/docling convert scan.pdf --layout=ml --serve=http://gpu-box:5001
php vendor/bin/docling convert 'docs/*.pdf'            # glob batch
php vendor/bin/docling convert a.pdf --json            # machine-readable summary
php vendor/bin/docling doctor --json
php vendor/bin/docling bench big.pdf -n 5
php vendor/bin/docling setup --yes
```

## Output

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

Helpers: `markdown()`, `plainText()`, `toHtml()`, `toDocTags()`, `toLatex()`, `pageCount()`, `pages()`, `tables()[n]->toRecords()`, `tables()[n]->toCsv()`, `saveJson()` (streaming), `saveMarkdown()`, `saveHtml()`, `saveDocTags()`, `saveLatex()`, `chunks()`, `DoclingDocument::fromArray()`.

The JSON also carries a `pages` map (size, optional image), `groups` (section tree with `parent` links), `furniture` (stripped running headers/footers), and `key_value_items` / `form_items` (via `addKeyValue()` / `addFormItem()`) when present. They are read back by `fromArray()`; `key_value_items` / `form_items` are also rendered in markdown, text, HTML, DocTags and LaTeX and included in chunks.

Each text item may carry `prov` (`page_no`, `bbox` `{l,t,r,b,coord_origin}`, `charspan`) and an optional `confidence` (OCR mean). Items produced by the poppler PDF path get a real bounding box; other readers emit page numbers only.

## Chunking (RAG)

`DoclingDocument::chunks(int $maxChars = 2000, int $overlap = 0)` splits along titles/sections and a character budget, ready to embed:

```php
foreach ($document->chunks(1500, 150) as $chunk) {
    // $chunk['text']     heading path + body
    // $chunk['headings'] ['1. Intro', '1.2 Method']
    // $chunk['page']     first page, $chunk['pages'] all pages
    // $chunk['refs']     self_refs the chunk came from
    store($chunk['text'], $chunk['page']);
}
```

Pure PHP, no tokeniser by default: `maxChars` is a character budget (~4 chars/token for English). Oversized blocks split on sentence boundaries when possible (falling back to word boundaries), and `minChars` merges tiny trailing chunks into the previous one. Pass a fourth argument to make the budget token-aware:

```php
$document->chunks(400, 0, 50, fn (string $t) => count(preg_split('/\s+/', trim($t)) ?: []));
```

## Safety limits

Untrusted input is bounded through environment variables (all optional):

| Variable | Default | Effect |
|---|---|---|
| `DOCLING_MAX_BYTES` | 256 MiB | local file / download size cap |
| `DOCLING_MAX_ZIP_ENTRIES` | 20000 | OOXML/ODF entry-count cap |
| `DOCLING_MAX_UNCOMPRESSED_BYTES` | 512 MiB | zip-bomb expansion cap |
| `DOCLING_ALLOW_PRIVATE` | off | allow private/loopback URL downloads |

URL inputs must be `http(s)` and resolve to a public address; redirects are followed manually and **every hop is re-validated** (SSRF guard). EPUB XML is parsed with `LIBXML_NONET`. Repeated running headers/footers are stripped by default (disable with `extra['keep_furniture' => true]`); set `extra['ocr_images' => true]` to OCR embedded PDF images too.

## Limitations

- **Heading levels on the pure-PHP PDF path** — `smalot/pdfparser` exposes text matrices but not font metrics, so headings are detected by line spacing instead of size. Install poppler for reliable `#`/`##` levels.
- **Tables without ruling lines, merged cells, nested tables** — the geometric heuristic can merge or split columns; route these through `layout=ml`.
- **Scanned pages** need `tesseract` + `pdftoppm`, otherwise the reader throws a clear error instead of returning garbage.
- **Picture classification, formulas, code enrichment** — ML only, via docling-serve.
- **Audio and legacy `.doc`** need `whisper.cpp` / `antiword`.

## Testing & CI

```bash
php tests/smoke.php                                     # 9 formats, self-generated fixtures, offline
php tests/features.php                                  # exports, chunking, provenance, edge cases, 266 checks
php tests/all_formats.php                               # every format + structural parity vs python docling (needs .venv)
php tests/gen_complex.php && php tests/bench_complex.php # hard fixtures + quality assertions
php tests/compare.php                                    # head-to-head vs python docling
docker build -f docker/Dockerfile -t docling-php-cleanroom . && docker run --rm docling-php-cleanroom
```

[`.github/workflows/ci.yml`](.github/workflows/ci.yml) runs on Linux:

| Job | What it proves |
|---|---|
| `composer require (no system tools)` | asserts the runner has **no** `pdftohtml`/`pdftotext`/`tesseract`/`antiword`; installs into an empty project and converts 12 fixtures (0 failures); also asserts composer **refuses** to install without `ext-zip` |
| `PHP 8.2 / 8.3 / 8.4` | `composer validate --strict`, 9-format smoke, hard fixtures, pure-PHP PDF backend, `doctor` |
| `docker clean room (php:8.3-cli)` | builds the clean-room image and converts 25 fixtures with no poppler/tesseract: 19 ok, 3 skipped (OCR), 0 failures |

## Development

```bash
composer install
php tests/smoke.php
php bin/docling doctor
```

Structure: [`src/Reader`](src/Reader) format readers · [`src/Layout`](src/Layout) geometric layout · [`src/Driver`](src/Driver) native + docling-serve · [`src/Support`](src/Support) process/parallel/zip/env helpers · [`src/DoclingDocument.php`](src/DoclingDocument.php) data model.

## Pre-release builds

The package is not on Packagist yet, so composer cannot resolve it by name. Point composer at this repository once, then require it:

```bash
composer config repositories.docling-php vcs https://github.com/nguyenthuan2412/docling-php
composer require nguyenthuan2412/docling-php:dev-main
```

Remove that repository entry after the first Packagist release. Already installed an older build? `composer update nguyenthuan2412/docling-php`.

## License

MIT — see [`LICENSE`](LICENSE).
