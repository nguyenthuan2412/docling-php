<?php

declare(strict_types=1);

namespace DoclingPhp\Support;

/**
 * Detects and installs the *optional* native dependencies (poppler, tesseract,
 * antiword) for the current OS.
 *
 * Composer cannot do this for you: scripts declared in a dependency's
 * composer.json are never executed - only the root project's scripts run, and
 * an automatic hook requires a composer-plugin, which Composer 2 makes the
 * consumer opt into with `allow-plugins`. So this class powers
 * `vendor/bin/docling setup`, i.e. one command after `composer require`.
 */
final class Setup
{
    /**
     * capability => [binary, description]
     */
    public const CAPABILITIES = [
        'pdf' => ['pdftohtml', 'higher fidelity PDF layout + font metrics (poppler)'],
        'ocr' => ['tesseract', 'OCR for images and scanned PDFs'],
        'ocr-langs' => ['vie', 'tesseract language data (Vietnamese and others)'],
        'doc' => ['antiword', 'legacy binary .doc (Word 97)'],
    ];

    /**
     * @return array<string,bool> capability => present
     */
    public static function status(): array
    {
        $status = [];

        foreach (self::CAPABILITIES as $name => [$binary]) {
            $status[$name] = $name === 'ocr-langs'
                ? in_array('vie', Ocr::installed(), true)
                : Process::available($binary);
        }

        return $status;
    }

    /**
     * @return list<string>
     */
    public static function missing(): array
    {
        return array_keys(array_filter(self::status(), static fn (bool $present): bool => !$present));
    }

    /**
     * Package names to install for the given capabilities on the current OS.
     *
     * @param list<string> $capabilities
     *
     * @return list<string>
     */
    public static function packages(array $capabilities): array
    {
        $map = [
            // Linux
            'apt' => ['pdf' => 'poppler-utils', 'ocr' => 'tesseract-ocr', 'ocr-langs' => 'tesseract-ocr-all', 'doc' => 'antiword'],
            'dnf' => ['pdf' => 'poppler-utils', 'ocr' => 'tesseract', 'ocr-langs' => 'tesseract-langpack-vie', 'doc' => 'antiword'],
            'pacman' => ['pdf' => 'poppler', 'ocr' => 'tesseract', 'ocr-langs' => 'tesseract-data-vie', 'doc' => 'antiword'],
            'apk' => ['pdf' => 'poppler-utils', 'ocr' => 'tesseract-ocr', 'ocr-langs' => 'tesseract-ocr-data-vie', 'doc' => 'antiword'],
            'zypper' => ['pdf' => 'poppler-tools', 'ocr' => 'tesseract-ocr', 'ocr-langs' => 'tesseract-ocr-vie', 'doc' => 'antiword'],
            // macOS
            'brew' => ['pdf' => 'poppler', 'ocr' => 'tesseract', 'ocr-langs' => 'tesseract-lang', 'doc' => 'antiword'],
            // Windows
            'choco' => ['pdf' => 'poppler', 'ocr' => 'tesseract', 'ocr-langs' => '', 'doc' => ''],
            'scoop' => ['pdf' => 'poppler', 'ocr' => 'tesseract', 'ocr-langs' => '', 'doc' => ''],
        ];

        $manager = self::packageManager();
        $table = $map[$manager] ?? [];
        $packages = [];

        foreach ($capabilities as $capability) {
            $package = $table[$capability] ?? '';

            if ($package !== '' && !in_array($package, $packages, true)) {
                $packages[] = $package;
            }
        }

        return $packages;
    }

    public static function packageManager(): string
    {
        if (PHP_OS_FAMILY === 'Darwin') {
            return Process::available('brew') ? 'brew' : '';
        }

        if (PHP_OS_FAMILY === 'Windows') {
            if (Process::available('choco')) {
                return 'choco';
            }

            return Process::available('scoop') ? 'scoop' : '';
        }

        foreach (['apt-get' => 'apt', 'dnf' => 'dnf', 'pacman' => 'pacman', 'apk' => 'apk', 'zypper' => 'zypper'] as $binary => $manager) {
            if (Process::available($binary)) {
                return $manager;
            }
        }

        return '';
    }

    /**
     * @param list<string> $capabilities
     *
     * @return list<string> argv
     */
    public static function command(array $capabilities): array
    {
        $manager = self::packageManager();
        $packages = self::packages($capabilities);

        if ($manager === '' || $packages === []) {
            return [];
        }

        return match ($manager) {
            'apt' => array_merge(self::sudo(), ['apt-get', 'install', '-y'], $packages),
            'dnf' => array_merge(self::sudo(), ['dnf', 'install', '-y'], $packages),
            'pacman' => array_merge(self::sudo(), ['pacman', '-S', '--noconfirm'], $packages),
            'apk' => array_merge(self::sudo(), ['apk', 'add', '--no-cache'], $packages),
            'zypper' => array_merge(self::sudo(), ['zypper', 'install', '-y'], $packages),
            'brew' => array_merge(['brew', 'install'], $packages),
            'choco' => array_merge(['choco', 'install', '-y'], $packages),
            'scoop' => array_merge(['scoop', 'install'], $packages),
            default => [],
        };
    }

    /**
     * Metadata refresh needed before installing (apt/apk/dnf purge their caches
     * inside slim images).
     *
     * @return list<string> argv
     */
    public static function updateCommand(): array
    {
        return match (self::packageManager()) {
            'apt' => array_merge(self::sudo(), ['apt-get', 'update']),
            'apk' => array_merge(self::sudo(), ['apk', 'update']),
            'dnf' => array_merge(self::sudo(), ['dnf', 'makecache']),
            'zypper' => array_merge(self::sudo(), ['zypper', 'refresh']),
            default => [],
        };
    }

    /**
     * Copy-paste fallback for machines without a supported package manager
     * (or without Homebrew on macOS).
     */
    public static function manualInstructions(): string
    {
        return implode("\n", [
            'No supported package manager found. Install manually:',
            '',
            '  macOS (Homebrew):',
            '    /bin/bash -c "$(curl -fsSL https://raw.githubusercontent.com/Homebrew/install/HEAD/install.sh)"',
            '    brew install poppler tesseract tesseract-lang antiword',
            '',
            '  Debian / Ubuntu:',
            '    sudo apt-get update && sudo apt-get install -y poppler-utils tesseract-ocr tesseract-ocr-all antiword',
            '',
            '  Fedora / RHEL:',
            '    sudo dnf install -y poppler-utils tesseract antiword',
            '',
            '  Arch / Manjaro:',
            '    sudo pacman -S --noconfirm poppler tesseract antiword',
            '',
            '  Alpine:',
            '    sudo apk add --no-cache poppler-utils tesseract-ocr antiword',
            '',
            '  openSUSE:',
            '    sudo zypper install -y poppler-tools tesseract-ocr antiword',
        ]);
    }

    /**
     * Runs the install command for the requested capabilities.
     *
     * @param list<string> $capabilities
     */
    public static function install(array $capabilities, int $timeout = 900): bool
    {
        $command = self::command($capabilities);

        if ($command === []) {
            return false;
        }

        try {
            $update = self::updateCommand();

            if ($update !== []) {
                Process::run($update, null, $timeout);
            }

            Process::run($command, null, $timeout);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * Human readable summary, used by `docling doctor` and the setup command.
     */
    public static function summary(): string
    {
        $lines = [];
        $manager = self::packageManager();

        $lines[] = 'package manager: ' . ($manager !== '' ? $manager : 'not detected');

        foreach (self::CAPABILITIES as $name => [$binary, $description]) {
            $present = Process::available($binary);
            $lines[] = sprintf(
                '%-6s %-12s %-8s %s',
                $name,
                $binary,
                $present ? 'present' : 'missing',
                $description
            );
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    private static function sudo(): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return [];
        }

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return [];
        }

        return Process::available('sudo') ? ['sudo'] : [];
    }
}
