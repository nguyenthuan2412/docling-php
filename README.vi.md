# docling-php

[![CI](https://github.com/nguyenthuan2412/docling-php/actions/workflows/ci.yml/badge.svg)](https://github.com/nguyenthuan2412/docling-php/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D8.2-777bb4?logo=php&logoColor=white)](composer.json)
[![License: MIT](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

[English](README.md) · **Tiếng Việt**

Thư viện chuyển đổi tài liệu cho PHP, tương thích với [Docling](https://github.com/docling-project/docling): cài bằng **một lệnh `composer require`**, không cần Python, không tải model, không cần Docker.

Đọc PDF, DOCX, PPTX, XLSX, HTML, Markdown, AsciiDoc, CSV, WebVTT, XML/JATS, ảnh và DoclingDocument JSON; xuất ra đúng cấu trúc `DoclingDocument` (JSON + Markdown) mà Docling tạo, nên code RAG/LLM phía sau dùng được cho cả hai.

## Cài đặt

```bash
composer require nguyenthuan2412/docling-php
```

Composer tự cài `smalot/pdfparser`, nên **PDF chạy được mà không cần cài gì thêm**. Nếu thiếu `ext-zip`, `ext-dom` hoặc `ext-xmlreader`, composer sẽ **dừng ngay khi cài** và nêu rõ tên extension.

> Package chưa có trên Packagist. Nếu composer báo không tìm thấy package, xem mục [Cài từ pre-release](#cài-từ-pre-release).

## Bắt đầu nhanh

```php
use DoclingPhp\Converter;
use DoclingPhp\ConvertOptions;

// Mặc định: đọc file, trả về DoclingDocument
$document = Converter::make()->convert('bao-cao.pdf');

echo $document->markdown();          // Markdown (GFM)
$document->saveJson('bao-cao.json'); // DoclingDocument JSON

// Chỉ lấy bảng dưới dạng mảng kết hợp
foreach ($document->tables() as $table) {
    print_r($table->toRecords());
}

// Tuỳ chỉnh pipeline
$options = ConvertOptions::make()
    ->withLayout(ConvertOptions::LAYOUT_HEURISTIC) // auto | heuristic | ml
    ->withTableStructure(true)
    ->withOcr(true)
    ->withMaxPages(50);

$document = Converter::make($options)->convert('tai-lieu.pdf');
```

## Định dạng hỗ trợ

| Định dạng | Đuôi file | Ghi chú |
|---|---|---|
| PDF | `.pdf` | Có 2 backend: poppler (`pdftohtml`) nếu có, hoặc **thuần PHP** qua `smalot/pdfparser` |
| Word | `.docx`, `.dotx` | Heading, list, bảng |
| Word cũ | `.doc`, `.dot` | Cần `antiword`/`catdoc` hoặc docling-serve |
| PowerPoint | `.pptx` | Slide, bảng |
| Excel | `.xlsx` | Nhiều sheet, bảng |
| HTML | `.html`, `.htm`, `.xhtml` | Heading, bảng, ảnh |
| Markdown | `.md`, `.markdown` | Bảng GFM, code fence |
| AsciiDoc | `.adoc`, `.asciidoc` | Section, bảng `\|===` |
| CSV / TSV | `.csv`, `.tsv` | Tự nhận dấu phân cách |
| WebVTT | `.vtt` | Giữ timestamp trong `prov` |
| XML / JATS | `.xml`, `.nxml` | Bài báo khoa học |
| Ảnh | `.png`, `.jpg`, `.tiff`, `.bmp`, `.webp` | Cần `tesseract` (OCR) |
| Audio | `.wav`, `.mp3`, `.m4a`, `.flac`, `.ogg` | Cần `whisper.cpp` hoặc docling-serve |
| Docling JSON | `.json` | Import lại tài liệu đã convert |

## Yêu cầu

**Bắt buộc** (đã khai báo trong `composer.json`, composer chặn nếu thiếu):

| Thành phần | Dùng cho |
|---|---|
| PHP >= 8.2 | tất cả |
| `ext-json`, `ext-mbstring` | tất cả |
| `ext-xmlreader` | DOCX / PPTX / XLSX / XML / JATS |
| `ext-zip` | đọc container DOCX / PPTX / XLSX |
| `ext-dom` | HTML |
| `smalot/pdfparser` | PDF (composer tự cài) |

**Tuỳ chọn** — chỉ dùng cho OCR / audio / chất lượng PDF cao hơn:

| Thành phần | Dùng cho |
|---|---|
| poppler (`pdftohtml`, `pdftotext`, `pdftoppm`, `pdfimages`) | Layout PDF chính xác hơn (có font size), trích ảnh nhúng |
| `tesseract` | OCR ảnh và PDF scan |
| `antiword` / `catdoc` | `.doc` đời cũ |
| `whisper.cpp` | Chuyển audio thành text |
| `ext-swoole` | Song song hoá bằng coroutine |
| `ext-pcntl` | Song song hoá bằng fork (CLI) |
| docling-serve | Đầy đủ tính năng ML + GPU |

## Cài các thư viện tuỳ chọn bằng một lệnh

```bash
php vendor/bin/docling doctor          # xem đang thiếu gì
php vendor/bin/docling setup           # in ra lệnh cài đúng cho OS của bạn
php vendor/bin/docling setup --yes     # thực thi (apt/dnf/pacman/apk/brew/choco/scoop)
php vendor/bin/docling setup --only=ocr --yes
```

Ví dụ trên Ubuntu:

```
$ php vendor/bin/docling setup
package manager: apt
pdf    pdftohtml    missing  higher fidelity PDF layout + font metrics (poppler)
ocr    tesseract    missing  OCR for images and scanned PDFs
doc    antiword     missing  legacy binary .doc (Word 97)

Will run:
  sudo apt-get install -y poppler-utils tesseract-ocr antiword

Re-run with --yes to execute (this may need sudo).
```

Hỗ trợ sẵn **macOS (Homebrew)** và **Linux (apt / dnf / pacman / apk / zypper)**, Windows qua `choco`/`scoop`; nếu không tìm thấy trình quản lý gói, lệnh sẽ in ra câu lệnh copy-paste cho từng hệ.

| Hệ | Lệnh được chạy |
|---|---|
| macOS | `brew install poppler tesseract antiword` |
| Debian / Ubuntu | `apt-get update` rồi `apt-get install -y poppler-utils tesseract-ocr antiword` |
| Fedora / RHEL | `dnf install -y poppler-utils tesseract antiword` |
| Arch | `pacman -S --noconfirm poppler tesseract antiword` |
| Alpine | `apk add --no-cache poppler-utils tesseract-ocr antiword` |
| openSUSE | `zypper install -y poppler-tools tesseract-ocr antiword` |

Đã kiểm chứng thực tế: trên Linux (`php:8.3-cli`) chạy `setup --yes` → cài xong poppler + tesseract → **PDF scan trước đó báo lỗi nay convert được** (2 trang, 170 block, 2.36 s).

**Vì sao không tự động khi `composer require`?** Composer chỉ chạy `scripts` khai báo ở project gốc; script trong package dependency bị bỏ qua. Muốn tự động phải là **composer-plugin**, và Composer 2 bắt project bật `allow-plugins` — vẫn là một bước thủ công. Vì vậy `docling setup` là cách gọn nhất: một lệnh, đúng OS.

## Hiệu năng (đo thực tế)

So với **docling 2.158.0 + torch 2.15.0** (Python 3.12.16), cùng máy, cùng file, model đã warm:

| Fixture | docling-php | python docling | Nhanh hơn |
|---|---|---|---|
| PDF 2 cột, 3 trang (warm) | 0.012 s | 0.380 s | **31x** |
| PDF bảng 23×4, 2 trang (warm) | 0.012 s | 2.237 s | **185x** |
| PDF 40 trang (warm) | 0.026 s | 5.017 s | **194x** |
| PDF 40 trang (cold, process mới) | 0.028 s | 8.153 s | **297x** |

RAM đỉnh: **~31 MB** (docling-php) so với **1618 MB** (docling). Container trắng `php:8.3-cli` xử lý **500 trang trong 672 ms**.

Nội dung trích ra gần như trùng khớp: markdown sau khi bỏ cú pháp/khoảng trắng là **0.00%** khác biệt ở 2 fixture (identical), 0.61% ở file 40 trang.

Cách đo và bảng đầy đủ: [`COMPARISON.md`](COMPARISON.md), [`BENCHMARK.md`](BENCHMARK.md). Chạy lại:

```bash
php tests/gen_complex.php
php tests/compare.php     # so sánh trực tiếp với python docling
```

## Cách hoạt động

1. **Trích xuất**: poppler (C++) hoặc `smalot/pdfparser` cho PDF; `XMLReader` streaming cho DOCX/PPTX/XLSX; DOM cho HTML.
2. **Phân tích layout** (`LayoutAnalyzer`): dò cột bằng projection profile, ghép các run cùng baseline thành dòng, sắp thứ tự đọc (cột trái → cột phải, phần tử spanning chia trang thành đoạn), nhận heading theo tỉ lệ font size, nhận bảng theo độ ổn định số cell.
3. **Xuất**: `DoclingDocument` (texts/tables/pictures + body children), Markdown, JSON streaming.

Không có model neural nào chạy trong tiến trình PHP, nên không có cold start và RAM không phình theo số trang.

## CLI

```bash
php vendor/bin/docling doctor                 # môi trường có gì
php vendor/bin/docling convert a.pdf          # -> a.md
php vendor/bin/docling convert a.docx --to=json
php vendor/bin/docling convert scan.pdf --layout=ml --serve=http://gpu-box:5001
php vendor/bin/docling bench big.pdf -n 5
php vendor/bin/docling setup --yes
```

## GPU

PHP không có binding CUDA/ROCm, nên GPU là **điều hướng công việc ML**, không phải chạy kernel trong tiến trình:

```bash
# trên máy có GPU
docling-serve run --device cuda
```

```php
$converter = Converter::make()->serve('http://gpu-box:5001');
$document = $converter->convert('scan.pdf', ConvertOptions::make()->withLayout('ml'));
```

Hoặc đặt biến môi trường `DOCLING_SERVE_URL=http://gpu-box:5001`. Driver native cố ý chạy CPU vì đã ~0.3 ms/trang; GPU chỉ có lợi cho trang scan/layout phức tạp.

## Xuất kết quả

```json
{
  "schema_name": "DoclingDocument",
  "body": { "children": [ { "$ref": "#/texts/0" } ] },
  "texts": [ { "self_ref": "#/texts/0", "label": "title", "text": "...", "level": 1, "prov": [{ "page_no": 1 }] } ],
  "tables": [ { "self_ref": "#/tables/0", "data": { "num_rows": 2, "num_cols": 2, "grid": [[{ "text": "Năm" }]] } } ]
}
```

Helper: `markdown()`, `plainText()`, `pageCount()`, `tables()[0]->toRecords()`, `saveJson()`, `saveMarkdown()`, `DoclingDocument::fromArray()`.

## Giới hạn (nói thẳng)

- **Heading trên đường dẫn PDF thuần PHP**: `smalot` không cung cấp font size, nên heading tách block đúng nhưng không gán được level `#`/`##`. Cài poppler nếu cần phân cấp heading.
- **Bảng không có đường kẻ, merged cell, nested table**: heuristic hình học có thể gộp/tách cột sai; nên route `layout=ml`.
- **Ảnh / PDF scan**: cần `tesseract` hoặc docling-serve. Không có thì báo lỗi rõ ràng chứ không trả kết quả rác.
- **Audio, `.doc` đời cũ**: cần `whisper.cpp` / `antiword`.
- **Picture classification, formula, code enrichment**: chỉ có qua docling-serve.

## Kiểm thử & CI

```bash
php tests/smoke.php        # 9 định dạng, tự sinh fixture, không cần mạng
php tests/gen_complex.php && php tests/bench_complex.php
docker build -f docker/Dockerfile -t docling-php-cleanroom . && docker run --rm docling-php-cleanroom
```

GitHub Actions ([`.github/workflows/ci.yml`](.github/workflows/ci.yml)) chạy trên Linux:

| Job | Chứng minh điều gì |
|---|---|
| `composer require (no system tools)` | runner **không có** `pdftohtml`/`pdftotext`/`tesseract`/`antiword`; cài package vào project rỗng rồi convert 12 fixture (0 lỗi); composer từ chối cài khi thiếu `ext-zip` |
| `PHP 8.2 / 8.3 / 8.4` | smoke 9 định dạng, fixture khó, backend PDF thuần PHP, `docling doctor` |
| `docker clean room (php:8.3-cli)` | 25 fixture trong container không có poppler/tesseract: 19 ok, 3 skip (OCR), 0 lỗi |

## Cài từ pre-release

Package chưa có trên Packagist. Trỏ composer vào repo một lần, sau đó require:

```bash
composer config repositories.docling-php vcs https://github.com/nguyenthuan2412/docling-php
composer require nguyenthuan2412/docling-php:dev-main
```

Sau khi phát hành lên Packagist thì xoá dòng `repositories` đó, chỉ cần `composer require nguyenthuan2412/docling-php`.

## Giấy phép

MIT — xem [`LICENSE`](LICENSE).
