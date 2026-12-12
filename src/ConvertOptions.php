<?php

declare(strict_types=1);

namespace DoclingPhp;

/**
 * Options bag mirroring docling's PdfPipelineOptions / ConvertOptions,
 * extended with the switches that make the PHP implementation fast.
 *
 * Layout modes
 *  - "heuristic": geometric reading-order + table detection straight from
 *    poppler word bounding boxes. No model loading, no per-page inference.
 *    This is what makes the PHP pipeline 10-100x faster than docling on
 *    digital documents.
 *  - "ml": delegate layout/table quality to the ML driver (docling-serve or
 *    ONNX runtime). Same speed as docling, higher accuracy on hard pages.
 *  - "auto": heuristic first, and only escalate *pages* that look pathological
 *    (no text layer, multi-column ambiguity, dense graphics) to the ML driver.
 *
 * Usage:
 *   $options = ConvertOptions::make()
 *       ->withLayout(ConvertOptions::LAYOUT_HEURISTIC)
 *       ->withWorkers(8)
 *       ->withOcr(true);
 */
final class ConvertOptions
{
    public const LAYOUT_AUTO = 'auto';
    public const LAYOUT_HEURISTIC = 'heuristic';
    public const LAYOUT_ML = 'ml';

    public const DEVICE_AUTO = 'auto';
    public const DEVICE_CPU = 'cpu';
    public const DEVICE_CUDA = 'cuda';
    public const DEVICE_MPS = 'mps';

    public const PARALLEL_AUTO = 'auto';
    public const PARALLEL_SWOOLE = 'swoole';
    public const PARALLEL_PCNTL = 'pcntl';
    public const PARALLEL_SERIAL = 'serial';

    /**
     * @param list<string>        $pageRange e.g. ['1-3', '7']
     * @param array<string,mixed> $extra     driver specific passthrough (e.g. docling-serve options)
     */
    public function __construct(
        public bool $ocr = true,
        public bool $tableStructure = true,
        public bool $imageExtraction = false,
        public bool $formulas = false,
        public bool $codeEnrichment = false,
        public string $layout = self::LAYOUT_AUTO,
        public string $device = self::DEVICE_AUTO,
        public string $parallel = self::PARALLEL_AUTO,
        public int $workers = 0,
        public array $pageRange = [],
        public int $timeout = 180,
        public int $maxPages = 0,
        public array $extra = [],
        public $progress = null,
    ) {
    }

    public static function make(): self
    {
        return new self();
    }

    public function withOcr(bool $enabled = true): self
    {
        $clone = clone $this;
        $clone->ocr = $enabled;

        return $clone;
    }

    public function withTableStructure(bool $enabled = true): self
    {
        $clone = clone $this;
        $clone->tableStructure = $enabled;

        return $clone;
    }

    public function withImages(bool $enabled = true): self
    {
        $clone = clone $this;
        $clone->imageExtraction = $enabled;

        return $clone;
    }

    public function withFormulas(bool $enabled = true): self
    {
        $clone = clone $this;
        $clone->formulas = $enabled;

        return $clone;
    }

    public function withLayout(string $mode): self
    {
        if (!in_array($mode, [self::LAYOUT_AUTO, self::LAYOUT_HEURISTIC, self::LAYOUT_ML], true)) {
            throw new \InvalidArgumentException(sprintf('Unknown layout mode "%s".', $mode));
        }

        $clone = clone $this;
        $clone->layout = $mode;

        return $clone;
    }

    /**
     * Target accelerator for ML work (docling-serve / ONNX backend).
     * The native driver is CPU-only by design - poppler already does the
     * heavy lifting in C, so a GPU would only add transfer overhead.
     *
     * "auto" resolves via Support\Device: cuda > mps > cpu.
     */
    public function withDevice(string $device): self
    {
        $clone = clone $this;
        $clone->device = $device;

        return $clone;
    }

    /**
     * Concurrency backend for page-level work:
     * auto | swoole | pcntl | serial.
     *
     * "auto" prefers Swoole coroutines (safe inside a Swoole server), then
     * pcntl forks in CLI, then serial.
     */
    public function withParallel(string $strategy): self
    {
        $clone = clone $this;
        $clone->parallel = $strategy;

        return $clone;
    }

    /**
     * Number of page-level workers. 0 = auto (detect CPU cores).
     */
    public function withWorkers(int $workers): self
    {
        $clone = clone $this;
        $clone->workers = max(0, $workers);

        return $clone;
    }

    public function withTimeout(int $seconds): self
    {
        $clone = clone $this;
        $clone->timeout = max(1, $seconds);

        return $clone;
    }

    public function withMaxPages(int $pages): self
    {
        $clone = clone $this;
        $clone->maxPages = max(0, $pages);

        return $clone;
    }

    /**
     * @param list<string> $range
     */
    public function withPageRange(array $range): self
    {
        $clone = clone $this;
        $clone->pageRange = $range;

        return $clone;
    }

    /**
     * @param array<string,mixed> $extra
     */
    public function withExtra(array $extra): self
    {
        $clone = clone $this;
        $clone->extra = $extra + $this->extra;

        return $clone;
    }

    /**
     * Per-stage progress callback: `function (array $event): bool`.
     * Returning false cancels the conversion.
     */
    public function withProgress(callable $progress): self
    {
        $clone = clone $this;
        $clone->progress = $progress;

        return $clone;
    }

    public function wantsMl(): bool
    {
        return $this->layout === self::LAYOUT_ML;
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return [
            'ocr' => $this->ocr,
            'table_structure' => $this->tableStructure,
            'image_extraction' => $this->imageExtraction,
            'formulas' => $this->formulas,
            'code_enrichment' => $this->codeEnrichment,
            'layout' => $this->layout,
            'device' => $this->device,
            'parallel' => $this->parallel,
            'workers' => $this->workers,
            'page_range' => $this->pageRange,
            'timeout' => $this->timeout,
            'max_pages' => $this->maxPages,
        ] + $this->extra;
    }
}
