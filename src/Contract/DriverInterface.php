<?php

declare(strict_types=1);

namespace DoclingPhp\Contract;

use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;

/**
 * A conversion backend.
 *
 * Implementations:
 *  - NativePhpDriver    : pure PHP + optional system binaries, zero ML, fastest path
 *  - DoclingServeDriver : HTTP client for a docling-serve instance (ML parity)
 */
interface DriverInterface
{
    /**
     * Stable identifier, e.g. "native" or "docling-serve".
     */
    public function name(): string;

    /**
     * Whether this driver can handle the given source
     * (file path, URL or raw text blob).
     */
    public function supports(string $source): bool;

    /**
     * Convert the source into a DoclingDocument.
     */
    public function convert(string $source, ?ConvertOptions $options = null): DoclingDocument;
}
