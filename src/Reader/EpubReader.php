<?php

declare(strict_types=1);

namespace DoclingPhp\Reader;

use DoclingPhp\Contract\ReaderInterface;
use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;
use DoclingPhp\Exception\ConversionException;
use DoclingPhp\Support\Mime;
use DoclingPhp\Support\Zip;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * EPUB reader: reads the OPF spine and converts each chapter through the
 * existing HTML reader, so headings, lists and tables are handled once.
 */
final class EpubReader implements ReaderInterface
{
    public function name(): string
    {
        return 'epub';
    }

    public function supports(string $path): bool
    {
        return Mime::extension($path) === 'epub';
    }

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new ConversionException('ext-zip is required to read .epub files.');
        }

        $real = realpath($path);

        if ($real === false) {
            throw new ConversionException(sprintf('File not found: %s', $path));
        }

        Zip::assertSafe($real);

        $zip = new ZipArchive();

        if ($zip->open($real) !== true) {
            throw new ConversionException('Unable to open epub container.');
        }

        try {
            $chapters = $this->spine($zip);

            if ($chapters === []) {
                for ($index = 0; $index < $zip->numFiles; $index++) {
                    $name = (string) $zip->getNameIndex($index);

                    if (preg_match('/\.x?html?$/i', $name) === 1) {
                        $chapters[] = $name;
                    }
                }

                sort($chapters);
            }

            $reader = new HtmlReader();

            foreach ($chapters as $href) {
                $content = $zip->getFromName($href);

                if ($content === false || trim($content) === '') {
                    continue;
                }

                $base = tempnam(sys_get_temp_dir(), 'docling-epub-');

                if ($base === false) {
                    continue;
                }

                $file = $base . (preg_match('/\.xhtml$/i', $href) === 1 ? '.xhtml' : '.html');
                @rename($base, $file);
                file_put_contents($file, $content);

                try {
                    $reader->read($file, $doc, $options);
                } catch (\Throwable) {
                    // Skip a malformed chapter rather than losing the whole book.
                } finally {
                    @unlink($file);
                }
            }
        } finally {
            $zip->close();
        }

        if ($doc->isEmpty()) {
            throw new ConversionException('EPUB produced no extractable text.');
        }
    }

    /**
     * @return list<string>
     */
    private function spine(ZipArchive $zip): array
    {
        $container = $zip->getFromName('META-INF/container.xml');

        if ($container === false) {
            return [];
        }

        $dom = new DOMDocument();

        if (!@$dom->loadXML($container, LIBXML_NONET)) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('c', 'urn:oasis:names:tc:opendocument:xmlns:container');
        $root = $xpath->query('/c:container/c:rootfiles/c:rootfile')->item(0);

        if (!$root instanceof DOMElement) {
            return [];
        }

        $opfPath = $root->getAttribute('full-path');
        $opf = $zip->getFromName($opfPath);

        if ($opf === false) {
            return [];
        }

        $package = new DOMDocument();

        if (!@$package->loadXML($opf, LIBXML_NONET)) {
            return [];
        }

        $packageXpath = new DOMXPath($package);
        $packageXpath->registerNamespace('opf', 'http://www.idpf.org/2007/opf');

        $manifest = [];

        foreach ($packageXpath->query('/opf:package/opf:manifest/opf:item') as $item) {
            if ($item instanceof DOMElement) {
                $manifest[$item->getAttribute('id')] = $item->getAttribute('href');
            }
        }

        $base = dirname($opfPath);
        $base = $base === '.' ? '' : $base;
        $spine = [];

        foreach ($packageXpath->query('/opf:package/opf:spine/opf:itemref') as $reference) {
            if (!$reference instanceof DOMElement) {
                continue;
            }

            $id = $reference->getAttribute('idref');

            if (isset($manifest[$id])) {
                $spine[] = $base === '' ? $manifest[$id] : $base . '/' . $manifest[$id];
            }
        }

        return $spine;
    }
}
