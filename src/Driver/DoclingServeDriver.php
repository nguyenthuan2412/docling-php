<?php

declare(strict_types=1);

namespace DoclingPhp\Driver;

use DoclingPhp\Contract\DriverInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Support\Mime;

/**
 * Talks to a docling-serve instance (https://github.com/docling-project/docling-serve).
 *
 * This is the "full parity" escape hatch: layout model, TableFormer, picture
 * classification, formula recognition - whatever the running server exposes.
 * Same speed as docling, because it *is* docling; use it only for pages the
 * native driver cannot handle.
 */
final class DoclingServeDriver implements DriverInterface
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey = null,
        private readonly int $timeout = 300,
    ) {
    }

    public static function fromEnv(): ?self
    {
        $url = getenv('DOCLING_SERVE_URL');

        if ($url === false || trim($url) === '') {
            return null;
        }

        $key = getenv('DOCLING_SERVE_API_KEY');

        return new self(rtrim(trim($url), '/'), $key === false || trim($key) === '' ? null : trim($key));
    }

    public function name(): string
    {
        return 'docling-serve';
    }

    public function supports(string $source): bool
    {
        return is_file($source);
    }

    public function convert(string $source, ?ConvertOptions $options = null): DoclingDocument
    {
        $options ??= ConvertOptions::make();

        if (!is_file($source)) {
            throw new ConversionException(sprintf('docling-serve driver needs a readable file, got "%s".', $source));
        }

        $fields = [
            'to_formats' => 'json',
            'do_ocr' => $options->ocr ? 'true' : 'false',
            'do_table_structure' => $options->tableStructure ? 'true' : 'false',
            'include_images' => $options->imageExtraction ? 'true' : 'false',
            'abort_on_error' => 'false',
        ];

        if ($options->formulas) {
            $fields['do_formula_enrichment'] = 'true';
        }

        if ($options->codeEnrichment) {
            $fields['do_code_enrichment'] = 'true';
        }

        if ($options->pageRange !== []) {
            $fields['page_range'] = implode(',', $options->pageRange);
        }

        foreach ($options->extra as $key => $value) {
            if (is_scalar($value)) {
                $fields[(string) $key] = (string) $value;
            }
        }

        $payload = $this->post(
            $this->baseUrl . '/v1/convert/file',
            $fields,
            'files',
            $source,
            basename($source)
        );

        $decoded = json_decode($payload, true);

        if (!is_array($decoded)) {
            throw new ConversionException('docling-serve returned a non-JSON response.');
        }

        $document = $this->extractDocument($decoded);

        if (isset($document['json_content']) && is_array($document['json_content'])) {
            return DoclingDocument::fromArray($document['json_content'])
                ->withMeta('converter', 'docling-php')
                ->withMeta('driver', $this->name());
        }

        if (isset($document['md_content']) && is_string($document['md_content'])) {
            $doc = $this->fromMarkdown($document['md_content'], basename($source));

            return $doc->withMeta('converter', 'docling-php')->withMeta('driver', $this->name());
        }

        throw new ConversionException('docling-serve response contained no json_content / md_content.');
    }

    /**
     * @param array<string,mixed> $decoded
     *
     * @return array<string,mixed>
     */
    private function extractDocument(array $decoded): array
    {
        if (isset($decoded['document']) && is_array($decoded['document'])) {
            return $decoded['document'];
        }

        if (isset($decoded['documents'][0]) && is_array($decoded['documents'][0])) {
            return $decoded['documents'][0];
        }

        if (isset($decoded['data']['document']) && is_array($decoded['data']['document'])) {
            return $decoded['data']['document'];
        }

        return $decoded;
    }

    private function fromMarkdown(string $markdown, string $name): DoclingDocument
    {
        $temp = tempnam(sys_get_temp_dir(), 'docling-serve-');

        if ($temp === false) {
            throw new ConversionException('Cannot allocate temporary file.');
        }

        $path = $temp . '.md';
        @rename($temp, $path);
        file_put_contents($path, $markdown);

        $doc = new DoclingDocument($name, 'text/markdown');

        try {
            (new \DoclingPhp\Reader\MarkdownReader())->read($path, $doc, ConvertOptions::make());
        } finally {
            @unlink($path);
        }

        return $doc;
    }

    /**
     * @param array<string,string> $fields
     */
    private function post(string $url, array $fields, string $fileField, string $filePath, string $fileName): string
    {
        if (extension_loaded('curl')) {
            return $this->postWithCurl($url, $fields, $fileField, $filePath, $fileName);
        }

        return $this->postWithStreams($url, $fields, $fileField, $filePath, $fileName);
    }

    /**
     * @param array<string,string> $fields
     */
    private function postWithCurl(string $url, array $fields, string $fileField, string $filePath, string $fileName): string
    {
        $payload = $fields;
        $payload[$fileField] = new \CURLFile($filePath, Mime::fromPath($filePath), $fileName);

        $handle = curl_init($url);

        if ($handle === false) {
            throw new ConversionException('Cannot initialise cURL.');
        }

        $headers = ['Accept: application/json'];

        if ($this->apiKey !== null) {
            $headers[] = 'X-Api-Key: ' . $this->apiKey;
        }

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => max(1, $this->timeout),
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);

        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($response === false || $status >= 400) {
            throw new ConversionException(sprintf(
                'docling-serve request failed (HTTP %d): %s',
                $status,
                $response === false ? $error : substr((string) $response, 0, 500)
            ));
        }

        return (string) $response;
    }

    /**
     * @param array<string,string> $fields
     */
    private function postWithStreams(string $url, array $fields, string $fileField, string $filePath, string $fileName): string
    {
        $boundary = '----doclingphp' . bin2hex(random_bytes(8));
        $body = '';

        foreach ($fields as $key => $value) {
            $body .= '--' . $boundary . "\r\n";
            $body .= 'Content-Disposition: form-data; name="' . $key . '"' . "\r\n\r\n";
            $body .= $value . "\r\n";
        }

        $body .= '--' . $boundary . "\r\n";
        $body .= 'Content-Disposition: form-data; name="' . $fileField . '"; filename="' . $fileName . '"' . "\r\n";
        $body .= 'Content-Type: ' . Mime::fromPath($filePath) . "\r\n\r\n";
        $body .= (string) file_get_contents($filePath) . "\r\n";
        $body .= '--' . $boundary . "--\r\n";

        $headers = [
            'Content-Type: multipart/form-data; boundary=' . $boundary,
            'Accept: application/json',
        ];

        if ($this->apiKey !== null) {
            $headers[] = 'X-Api-Key: ' . $this->apiKey;
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => $body,
                'timeout' => max(1, $this->timeout),
                'ignore_errors' => true,
            ],
        ]);

        $response = @file_get_contents($url, false, $context);

        if ($response === false) {
            throw new ConversionException('docling-serve request failed (no response).');
        }

        return $response;
    }
}
