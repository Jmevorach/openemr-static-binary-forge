<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

use ArrayIterator;
use FilesystemIterator;
use InvalidArgumentException;
use Phar;
use RecursiveCallbackFilterIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class PharBuilder
{
    /** @var array<string, true> */
    private const EXCLUDED_NAMES = [
        'node_modules' => true,
        '.webpack-cache' => true,
        '.git' => true,
        'tests' => true,
        '.github' => true,
        'docs' => true,
    ];

    /** @var list<string> */
    private const REQUIRED_OPENEMR_FILES = [
        'version.php',
        'vendor/autoload.php',
        'oauth2/authorize.php',
        'public/themes/style_light.css',
        'interface/main/main_screen.php',
    ];

    public function build(
        string $sourceDir,
        string $outputPhar,
        ?string $expectedTag = null,
        bool $verifyOpenEmrLayout = true,
    ): int {
        $normalizedSource = rtrim($sourceDir, '/');
        if ($normalizedSource === '' || !is_dir($normalizedSource)) {
            throw new InvalidArgumentException("Source directory does not exist: {$sourceDir}");
        }

        if (!str_ends_with($outputPhar, '.phar')) {
            throw new InvalidArgumentException("Output path must end with .phar: {$outputPhar}");
        }

        $map = $this->collectFiles($normalizedSource);
        if ($map === []) {
            throw new RuntimeException("No readable files found in source directory: {$normalizedSource}");
        }

        if ($verifyOpenEmrLayout) {
            foreach (self::REQUIRED_OPENEMR_FILES as $required) {
                if (!isset($map[$required])) {
                    throw new RuntimeException("Required OpenEMR file missing before PHAR creation: {$required}");
                }
            }

            $versionContents = (string) file_get_contents($map['version.php']);
            $detectedTag = self::parseVersionPhpTag($versionContents);
            if ($expectedTag !== null && $expectedTag !== '' && $detectedTag !== $expectedTag) {
                throw new RuntimeException(
                    "Staged OpenEMR version mismatch: expected {$expectedTag}, found {$detectedTag}",
                );
            }
        }

        $outputDir = dirname($outputPhar);
        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        if (is_file($outputPhar)) {
            unlink($outputPhar);
        }

        $phar = new Phar($outputPhar);
        $phar->buildFromIterator(new ArrayIterator($map));
        $phar->setStub($phar->createDefaultStub('interface/main/main.php'));
        $phar->compressFiles(Phar::GZ);

        return count($map);
    }

    /**
     * @return array{tag: string, fileCount: int}
     */
    public function verify(string $pharPath, ?string $expectedTag = null): array
    {
        if (!is_file($pharPath)) {
            throw new InvalidArgumentException("PHAR archive does not exist: {$pharPath}");
        }

        $phar = new Phar($pharPath);
        $fileCount = iterator_count(new RecursiveIteratorIterator($phar));

        foreach (self::REQUIRED_OPENEMR_FILES as $required) {
            $entryUri = 'phar://' . $pharPath . '/' . $required;
            if (!is_file($entryUri)) {
                throw new RuntimeException("PHAR verification failed; missing entry: {$required}");
            }
        }

        $versionContents = (string) file_get_contents('phar://' . $pharPath . '/version.php');
        $detectedTag = self::parseVersionPhpTag($versionContents);

        if ($expectedTag !== null && $expectedTag !== '' && $detectedTag !== $expectedTag) {
            throw new RuntimeException(
                "PHAR OpenEMR version mismatch: expected {$expectedTag}, found {$detectedTag}",
            );
        }

        return [
            'tag' => $detectedTag,
            'fileCount' => $fileCount,
        ];
    }

    public static function parseVersionPhpTag(string $contents): string
    {
        $major = self::extractPhpVar($contents, 'v_major');
        $minor = self::extractPhpVar($contents, 'v_minor');
        $patch = self::extractPhpVar($contents, 'v_patch');
        if ($major === null || $minor === null || $patch === null) {
            throw new RuntimeException('Unable to parse v_major/v_minor/v_patch from version.php');
        }

        $realPatch = self::extractPhpVar($contents, 'v_realpatch');
        if ($realPatch !== null && $realPatch !== '' && $realPatch !== '0') {
            return "v{$major}_{$minor}_{$patch}_{$realPatch}";
        }

        return "v{$major}_{$minor}_{$patch}";
    }

    /**
     * @return array<string, string>
     */
    private function collectFiles(string $normalizedSource): array
    {
        $flags = FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS;
        $inner = new TolerantDirectoryIterator($normalizedSource, $flags);
        $filtered = new RecursiveCallbackFilterIterator(
            $inner,
            static fn ($current): bool => !isset(self::EXCLUDED_NAMES[$current->getFilename()]),
        );
        $iterator = new RecursiveIteratorIterator($filtered, RecursiveIteratorIterator::LEAVES_ONLY);

        $map = [];
        $prefixLength = strlen($normalizedSource) + 1;
        foreach ($iterator as $file) {
            $path = $file->getPathname();
            if (is_link($path) || !$file->isFile() || !is_readable($path)) {
                continue;
            }
            $relativePath = substr($path, $prefixLength);
            $map[$relativePath] = $path;
        }

        ksort($map);
        return $map;
    }

    private static function extractPhpVar(string $contents, string $variableName): ?string
    {
        $pattern = '/\$' . preg_quote($variableName, '/') . '\s*=\s*[\'"]?([^\'";\s]+)[\'"]?\s*;/';
        if (preg_match($pattern, $contents, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }
}
