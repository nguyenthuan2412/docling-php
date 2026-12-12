<?php

declare(strict_types=1);

namespace DoclingPhp\Support;

use DoclingPhp\Exception\ConversionException;
use ZipArchive;

/**
 * Cheap guards for untrusted OOXML/ODF containers.
 *
 * A tiny .docx can expand to gigabytes ("zip bomb") or contain hundreds of
 * thousands of entries. The readers stream entries, so a crafted file would
 * otherwise exhaust CPU/RAM before failing. These limits are intentionally
 * generous and overridable through the environment.
 */
final class Zip
{
    public static function assertSafe(string $path, ?int $maxEntries = null, ?int $maxBytes = null): void
    {
        if (!class_exists(ZipArchive::class)) {
            return;
        }

        $maxEntries ??= (int) (getenv('DOCLING_MAX_ZIP_ENTRIES') ?: 20000);
        $maxBytes ??= (int) (getenv('DOCLING_MAX_UNCOMPRESSED_BYTES') ?: 536870912); // 512 MiB

        $zip = new ZipArchive();

        if ($zip->open($path) !== true) {
            // Let the reader report its own, more specific error.
            return;
        }

        try {
            if ($zip->numFiles > $maxEntries) {
                throw new ConversionException(sprintf(
                    'Refusing "%s": %d entries exceeds the limit of %d (DOCLING_MAX_ZIP_ENTRIES).',
                    basename($path),
                    $zip->numFiles,
                    $maxEntries
                ));
            }

            $total = 0;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);

                if ($stat === false) {
                    continue;
                }

                $total += (int) ($stat['size'] ?? 0);

                if ($total > $maxBytes) {
                    throw new ConversionException(sprintf(
                        'Refusing "%s": uncompressed size exceeds %d bytes (DOCLING_MAX_UNCOMPRESSED_BYTES).',
                        basename($path),
                        $maxBytes
                    ));
                }
            }
        } finally {
            $zip->close();
        }
    }
}
