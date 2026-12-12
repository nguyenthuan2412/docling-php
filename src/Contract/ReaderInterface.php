<?php

declare(strict_types=1);

namespace DoclingPhp\Contract;

use DoclingPhp\ConvertOptions;
use DoclingPhp\DoclingDocument;

/**
 * A format-specific reader.
 *
 * Readers write straight into the target DoclingDocument instead of
 * returning intermediate structures - that avoids holding two copies of the
 * document in memory at once.
 */
interface ReaderInterface
{
    public function name(): string;

    public function supports(string $path): bool;

    public function read(string $path, DoclingDocument $doc, ConvertOptions $options): void;
}
