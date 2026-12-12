# docling-php

[![CI](https://github.com/nguyenthuan2412/docling-php/actions/workflows/ci.yml/badge.svg)](https://github.com/nguyenthuan2412/docling-php/actions/workflows/ci.yml)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D8.2-777bb4?logo=php&logoColor=white)](composer.json)
[![License: MIT](https://img.shields.io/badge/license-MIT-green.svg)](LICENSE)

[English](README.md) · **Tiếng Việt**

Thư viện chuyển đổi tài liệu cho PHP, tương thích [Docling](https://github.com/docling-project/docling): không cần Python, không tải model.

Đọc PDF, DOCX, PPTX, XLSX, ODT, EPUB, RTF, EML, HTML, Markdown, AsciiDoc, CSV, WebVTT, XML/JATS, ảnh và DoclingDocument JSON; xuất ra đúng cấu trúc `DoclingDocument` như Docling — nên code RAG/LLM phía sau dùng được cho cả hai mà không phải sửa.

---

## Cài đặt

```bash
composer require nguyenthuan2412/docling-php && php vendor/bin/docling setup --yes
```

Lệnh đầu cài thư viện — riêng nó đã đủ cho **PDF, DOCX, PPTX, XLSX, HTML, Markdown, AsciiDoc, CSV, WebVTT, XML/JATS và Docling JSON**. Lệnh sau cài các công cụ tuỳ chọn còn thiếu cho OS của bạn (poppler, tesseract, antiword), cần khi bạn muốn **OCR ảnh, PDF scan, `.doc` đời cũ, hoặc layout PDF chính xác nhất**.

```bash
php vendor/bin/docling setup            # chạy thử: thiếu gì + lệnh cài chính xác cho OS
php vendor/bin/docling setup --only=ocr --yes
php vendor/bin/docling doctor           # kiểm tra lại
```

`setup` hiểu **macOS (Homebrew)** và **Linux (apt, dnf, pacman, apk, zypper)**; Windows thử `choco` / `scoop`; không tìm thấy trình quản lý gói thì in câu lệnh copy-paste cho từng distro.

| Hệ | Lệnh được chạy |
|---|---|
| macOS | `brew install poppler tesseract antiword` |
| Debian / Ubuntu | `apt-get update` rồi `apt-get install -y poppler-utils tesseract-ocr antiword` |
| Fedora / RHEL | `dnf install -y poppler-utils tesseract antiword` |
| Arch | `pacman -S --noconfirm poppler tesseract antiword` |
| Alpine | `apk add --no-cache poppler-utils tesseract-ocr antiword` |
| openSUSE | `zypper install -y poppler-tools tesseract-ocr antiword` |

## Bắt đầu nhanh

```php
use DoclingPhp\Converter;
use DoclingPhp\ConvertOptions;

$document = Converter::make()->convert('bao-cao.pdf');

echo $document->markdown();           // Markdown (GFM)
$document->saveJson('bao-cao.json');  // DoclingDocument JSON

foreach ($document->tables() as $table) {
    print_r($table->toRecords());     // [['Năm' => '2024', 'Doanh thu' => '1.2M'], ...]
}

// Tuỳ chỉnh pipeline
$options = ConvertOptions::make()
    ->withLayout(ConvertOptions::LAYOUT_HEURISTIC)  // auto | heuristic | ml
    ->withTableStructure(true)
    ->withOcr(true)
    ->withMaxPages(50);

$document = Converter::make($options)->convert('tai-lieu.pdf');
```

## Yêu cầu

**Bắt buộc** — khai báo trong `composer.json`, composer dừng ngay khi thiếu và nêu rõ tên:

| Thành phần | Dùng cho |
|---|---|
| PHP >= 8.2 | tất cả |
| `ext-json`, `ext-mbstring` | tất cả |
| `ext-xmlreader` | DOCX / PPTX / XLSX / XML / JATS |
| `ext-zip` | container DOCX / PPTX / XLSX |
| `ext-dom` | HTML |
| `smalot/pdfparser` | PDF |

**Tuỳ chọn** — cài bằng `docling setup`, chỉ cho các định dạng cần công cụ native:

| Tuỳ chọn | Mở khoá |
|---|---|
| poppler (`pdftohtml`, `pdftotext`, `pdftoppm`, `pdfimages`) | layout PDF tốt hơn (font size → cấp heading), trích ảnh nhúng |
| `tesseract` | OCR ảnh và PDF scan |
| `antiword` / `catdoc` | `.doc` đời cũ |
| `whisper.cpp` | chuyển audio thành text |
| `ext-swoole` / `ext-pcntl` | xử lý song song theo trang (coroutine / fork) |
| docling-serve | đầy đủ ML (layout model, TableFormer, formula, picture classification) và GPU |

## Định dạng nào dùng được gì

| Định dạng | Đuôi file | Cần | Ghi chú |
|---|---|---|---|
| PDF | `.pdf` | **không cần gì** | backend thuần PHP chạy ngay; poppler chỉ để chính xác hơn |
| Word | `.docx`, `.dotx` | `ext-zip` | heading, list, bảng |
| Word cũ | `.doc`, `.dot` | `antiword` / `catdoc` | hoặc route sang docling-serve |
| OpenDocument | `.odt` | `ext-zip` | heading, đoạn văn, bảng |
| EPUB | `.epub` | `ext-zip` | chapter theo spine qua HTML reader |
| Rich Text | `.rtf` | không cần | trích text cơ bản |
| Email | `.eml` | không cần | subject + phần text/html (hoặc text/plain) |
| PowerPoint | `.pptx` | `ext-zip` | slide, bảng |
| Excel | `.xlsx` | `ext-zip` | sheet → bảng |
| HTML | `.html`, `.htm`, `.xhtml` | `ext-dom` | heading, bảng, ảnh |
| Markdown | `.md`, `.markdown` | không cần | bảng GFM, code fence |
| AsciiDoc | `.adoc`, `.asciidoc` | không cần | section, bảng `\|===` |
| CSV / TSV | `.csv`, `.tsv` | không cần | tự nhận dấu phân cách |
| WebVTT | `.vtt` | không cần | giữ timestamp trong `prov` |
| XML / JATS | `.xml`, `.nxml` | không cần | article-title, `sec`, `table-wrap` |
| Ảnh | `.png`, `.jpg`, `.tiff`, `.bmp`, `.webp` | `tesseract` | OCR |
| Audio | `.wav`, `.mp3`, `.m4a`, `.flac`, `.ogg` | `whisper.cpp` hoặc docling-serve | transcript |
| Docling JSON | `.json` | không cần | import lại tài liệu đã convert |

Trên container `php:8.3-cli` trắng (không poppler, không tesseract): convert được **19/25 fixture**, gồm PDF 500 trang trong 672 ms; phần còn lại là OCR và thông báo nói rõ cần cài gì.

## Ngôn ngữ

OCR **không mặc định tiếng Anh**. Với mỗi trang, thư viện:

1. lọc các model đã cài theo script (Cyrillic → `rus`/`ukr`, Han → `chi_sim`/`chi_tra`/`jpn`, …) và thêm `vie` + `eng` nếu có. OSD chỉ được chạy khi có model ngoài Latin — cài đặt chỉ Latin sẽ **bỏ qua** bước OSD,
2. chạy **một** lượt tesseract với các ứng viên gộp lại (`-l vie+eng`),
3. đọc ngôn ngữ từ chính text vừa ra bằng dấu câu đặc trưng + stopword (thuần PHP), rồi dùng lại cho toàn tài liệu.

Vì lượt gộp **chính là kết quả OCR**, không cần chạy lần hai: còn **1 tiến trình thay vì OSD + mỗi ứng viên một lượt + lượt OCR cuối** (nhanh hơn 2-4x). Kết quả dò được cache theo chữ ký file nên convert lại không phải dò. `Ocr::explain()` vẫn giữ chẩn đoán mean-confidence theo từng ngôn ngữ để tinh chỉnh.

```php
ConvertOptions::make()->withExtra(['ocr_lang' => 'vie+eng']);   // chỉ định rõ
ConvertOptions::make()->withExtra(['ocr_lang' => '*']);         // dùng mọi model đã cài
```

```bash
php vendor/bin/docling convert cv.jpg --ocr-lang=vie+eng
DOCLING_OCR_LANG=deu+fra php vendor/bin/docling convert scan.pdf
php vendor/bin/docling convert scan.pdf --tessdata=.tessdata   # model đặt trong project
```

Dữ liệu ngôn ngữ do tesseract cung cấp: `php vendor/bin/docling setup --only=ocr-langs --yes` (`tesseract-ocr-all` trên Debian/Ubuntu, `tesseract-lang` trên macOS).

Được kiểm bằng [`tests/i18n.php`](tests/i18n.php): round-trip văn bản 16 ngôn ngữ qua DOCX/HTML/Markdown/CSV, và OCR cho **22 ngôn ngữ** — `eng vie deu fra spa por ita pol ces tur hun rus ukr ell ara heb hin tha chi_sim chi_tra jpn kor`.

## Cách hoạt động

1. **Trích xuất** — poppler (`pdftohtml -xml`) hoặc text matrix của `smalot/pdfparser` cho PDF; `XMLReader` streaming cho DOCX/PPTX/XLSX; DOM/XPath cho HTML.
2. **Phân tích layout** ([`LayoutAnalyzer`](src/Layout/LayoutAnalyzer.php)) — dò cột bằng projection trục x, ghép các run cùng baseline thành dòng, sắp thứ tự đọc (phần tử spanning chia trang thành đoạn), nhận heading theo tỉ lệ font size (hoặc theo khoảng cách dòng khi không có font metric), nhận bảng theo độ ổn định số cell.
3. **Xuất** — `DoclingDocument` (texts / tables / pictures + thứ tự body), Markdown, hoặc JSON streaming.

Không có mạng neural nào chạy trong tiến trình PHP, nên không có cold start và RAM không phình theo số trang.

## Hiệu năng (đo thực tế, tái lập được)

So với **docling 2.158.0 + torch 2.15.0** (Python 3.12.16), cùng máy, cùng file, model warm cả hai bên, RAM đỉnh lấy từ `getrusage(ru_maxrss)`:

| Fixture | docling-php | python docling | Nhanh hơn |
|---|---|---|---|
| PDF 2 cột 3 trang (warm) | 0.012 s | 0.380 s | **31x** |
| PDF bảng 23×4, 2 trang (warm) | 0.012 s | 2.237 s | **185x** |
| PDF 40 trang (warm) | 0.026 s | 5.017 s | **194x** |
| PDF 40 trang (cold, process mới) | 0.028 s | 8.153 s | **297x** |

RAM đỉnh: **~31 MB** cho docling-php so với **1618 MB** cho docling.

Nhanh chỉ có nghĩa nếu nội dung trích ra như nhau — markdown sau khi bỏ cú pháp/khoảng trắng **trùng khớp hoàn toàn** ở 2 fixture (0.00%) và lệch 0.61% ở file 40 trang. Số cell khớp chính xác (`Widget-` 44 = 44, `Backordered` 14 = 14, `In stock` 30 = 30).

```bash
php tests/gen_complex.php
php tests/compare.php      # ghi COMPARISON.md với số đo trên máy bạn
```

Chi tiết cách đo: [`COMPARISON.md`](COMPARISON.md) · [`BENCHMARK.md`](BENCHMARK.md).

## Tuỳ chỉnh

```php
ConvertOptions::make()
    ->withLayout(ConvertOptions::LAYOUT_AUTO)        // auto | heuristic | ml
    ->withOcr(true)
    ->withTableStructure(true)
    ->withImages(true)                              // trích ảnh nhúng
    ->withPageRange(['1-3', '7'])
    ->withMaxPages(100)
    ->withWorkers(8)                                // song song theo trang
    ->withParallel(ConvertOptions::PARALLEL_SWOOLE) // auto | swoole | pcntl | serial
    ->withDevice(ConvertOptions::DEVICE_AUTO)       // auto | cpu | cuda | mps (chỉ ML driver)
    ->withProgress(fn (array $event) => true)       // sự kiện reader/trang; false để huỷ
    ->withExtra(['password' => 'secret']);          // tham số riêng của backend
```

`LAYOUT_AUTO` chạy native trước, chỉ escalate sang docling-serve khi kết quả rỗng (PDF scan không OCR, audio, `.doc` cũ).

Ép backend PDF thuần PHP: `DOCLING_PDF_BACKEND=pure`.

**GPU:** PHP không có binding CUDA, nên GPU nghĩa là đẩy việc ML sang docling-serve trên máy GPU (`docling-serve run --device cuda`, rồi `Converter::make()->serve('http://gpu-box:5001')`). Driver native cố ý chạy CPU vì đã ~0.3 ms/trang.

## CLI

```bash
php vendor/bin/docling doctor                 # báo cáo môi trường
php vendor/bin/docling convert a.pdf          # -> a.md
php vendor/bin/docling convert a.docx --to=json
php vendor/bin/docling convert a.pdf --to=html
php vendor/bin/docling convert a.pdf --to=doctags
php vendor/bin/docling convert scan.pdf --layout=ml --serve=http://gpu-box:5001
php vendor/bin/docling convert 'docs/*.pdf'            # batch glob
php vendor/bin/docling convert a.pdf --json            # tóm tắt dạng JSON
php vendor/bin/docling doctor --json
php vendor/bin/docling bench big.pdf -n 5
php vendor/bin/docling setup --yes
```

## Định dạng xuất

```json
{
  "schema_name": "DoclingDocument",
  "body": { "children": [ { "$ref": "#/texts/0" } ] },
  "texts": [
    { "self_ref": "#/texts/0", "label": "title", "text": "...", "level": 1, "prov": [{ "page_no": 1 }] }
  ],
  "tables": [
    { "self_ref": "#/tables/0", "label": "table",
      "data": { "num_rows": 2, "num_cols": 2, "grid": [[{ "text": "Năm" }]] } }
  ],
  "pictures": []
}
```

Helper: `markdown()`, `plainText()`, `toHtml()`, `toDocTags()`, `toLatex()`, `pageCount()`, `pages()`, `tables()[n]->toRecords()`, `tables()[n]->toCsv()`, `saveJson()` (streaming), `saveMarkdown()`, `saveHtml()`, `saveDocTags()`, `saveLatex()`, `chunks()`, `DoclingDocument::fromArray()`.

JSON cũng có map `pages` (kích thước, ảnh tuỳ chọn), `groups` (cây section kèm `parent`), `furniture` (header/footer bị lọc), và `key_value_items` / `form_items` (qua `addKeyValue()` / `addFormItem()`) khi có. `fromArray()` đọc lại tất cả; riêng `key_value_items` / `form_items` còn được render ở markdown, text, HTML, DocTags, LaTeX và đưa vào chunk.

Mỗi text item có thể mang `prov` (`page_no`, `bbox` `{l,t,r,b,coord_origin}`, `charspan`) và `confidence` (điểm OCR trung bình) tuỳ chọn. Item từ đường PDF poppler có bounding box thật; reader khác chỉ có số trang.

## Chunk cho RAG

`DoclingDocument::chunks(int $maxChars = 2000, int $overlap = 0)` tách theo title/section và ngân sách ký tự, sẵn sàng để embed:

```php
foreach ($document->chunks(1500, 150) as $chunk) {
    // $chunk['text']     heading path + nội dung
    // $chunk['headings'] ['1. Intro', '1.2 Method']
    // $chunk['page']     trang đầu, $chunk['pages'] tất cả trang
    // $chunk['refs']     self_ref nguồn
    store($chunk['text'], $chunk['page']);
}
```

Mặc định thuần PHP, không tokenizer: `maxChars` là ngân sách ký tự (~4 ký tự/token với tiếng Anh). Block quá dài cắt theo ranh giới câu khi có thể (không thì theo ranh giới từ), và `minChars` gộp mẩu chunk cuối quá nhỏ vào chunk trước. Truyền tham số thứ tư để ngân sách theo token:

```php
$document->chunks(400, 0, 50, fn (string $t) => count(preg_split('/\s+/', trim($t)) ?: []));
```

## Giới hạn an toàn

Đầu vào không tin cậy được chặn qua biến môi trường (đều tuỳ chọn):

| Biến | Mặc định | Tác dụng |
|---|---|---|
| `DOCLING_MAX_BYTES` | 256 MiB | giới hạn file nội bộ / tải về |
| `DOCLING_MAX_ZIP_ENTRIES` | 20000 | giới hạn số entry OOXML/ODF |
| `DOCLING_MAX_UNCOMPRESSED_BYTES` | 512 MiB | chặn zip-bomb |
| `DOCLING_ALLOW_PRIVATE` | tắt | cho phép tải URL private/loopback |

URL phải là `http(s)` và phân giải ra địa chỉ công khai; redirect được theo dõi thủ công và **mỗi bước đều kiểm tra lại** (chống SSRF). XML của EPUB parse với `LIBXML_NONET`. Header/footer lặp lại được lọc mặc định (tắt bằng `extra['keep_furniture' => true]`); đặt `extra['ocr_images' => true]` để OCR cả ảnh nhúng trong PDF.

## Giới hạn (nói thẳng)

- **Cấp heading trên đường dẫn PDF thuần PHP** — `smalot/pdfparser` có text matrix nhưng không có font metric, nên heading được dò theo khoảng cách dòng thay vì cỡ chữ. Cài poppler nếu cần `#`/`##` chính xác.
- **Bảng không kẻ đường, merged cell, nested table** — heuristic hình học có thể gộp/tách cột sai; nên dùng `layout=ml`.
- **Trang scan** cần `tesseract` + `pdftoppm`, thiếu thì báo lỗi rõ chứ không trả kết quả rác.
- **Picture classification, formula, code enrichment** — chỉ có qua docling-serve.
- **Audio và `.doc` đời cũ** cần `whisper.cpp` / `antiword`.

## Kiểm thử & CI

```bash
php tests/smoke.php                                     # 9 định dạng, tự sinh fixture, không cần mạng
php tests/features.php                                  # export, chunking, provenance, edge case (266 check)
php tests/all_formats.php                               # mọi định dạng + parity cấu trúc với python docling (cần .venv)
php tests/gen_complex.php && php tests/bench_complex.php # fixture khó + assertion chất lượng
php tests/compare.php                                    # so sánh trực tiếp với python docling
docker build -f docker/Dockerfile -t docling-php-cleanroom . && docker run --rm docling-php-cleanroom
```

[`.github/workflows/ci.yml`](.github/workflows/ci.yml) chạy trên Linux:

| Job | Chứng minh điều gì |
|---|---|
| `composer require (no system tools)` | runner **không có** `pdftohtml`/`pdftotext`/`tesseract`/`antiword`; cài vào project rỗng rồi convert 12 fixture (0 lỗi); composer **từ chối** cài khi thiếu `ext-zip` |
| `PHP 8.2 / 8.3 / 8.4` | `composer validate --strict`, smoke 9 định dạng, fixture khó, backend PDF thuần PHP, `doctor` |
| `docker clean room (php:8.3-cli)` | build image sạch và convert 25 fixture không có poppler/tesseract: 19 ok, 3 skip (OCR), 0 lỗi |

## Phát triển

```bash
composer install
php tests/smoke.php
php bin/docling doctor
```

Cấu trúc: [`src/Reader`](src/Reader) reader theo định dạng · [`src/Layout`](src/Layout) phân tích layout hình học · [`src/Driver`](src/Driver) native + docling-serve · [`src/Support`](src/Support) process/parallel/zip/env · [`src/DoclingDocument.php`](src/DoclingDocument.php) data model.

## Cài từ pre-release

Package chưa có trên Packagist nên composer không resolve được theo tên. Trỏ composer vào repo một lần, rồi require:

```bash
composer config repositories.docling-php vcs https://github.com/nguyenthuan2412/docling-php
composer require nguyenthuan2412/docling-php:dev-main
```

Sau khi phát hành lên Packagist thì xoá dòng `repositories` đó. Đã cài bản cũ? Chạy `composer update nguyenthuan2412/docling-php`.

## Giấy phép

MIT — xem [`LICENSE`](LICENSE).
