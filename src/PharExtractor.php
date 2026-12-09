<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

use FilesystemIterator;
use InvalidArgumentException;
use Phar;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class PharExtractor
{
    public function extract(string $pharPath, string $targetDir, bool $cleanFirst = true): int
    {
        if (!is_file($pharPath)) {
            throw new InvalidArgumentException("PHAR archive does not exist: {$pharPath}");
        }

        if ($cleanFirst && is_dir($targetDir)) {
            self::removeDirectory($targetDir);
        }

        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $phar = new Phar($pharPath);
        $phar->extractTo($targetDir, null, true);

        return self::countFiles($targetDir);
    }

    public static function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            $path = $item->getPathname();
            if (is_link($path) || $item->isFile()) {
                unlink($path);
            } else {
                rmdir($path);
            }
        }

        rmdir($dir);
    }

    private static function countFiles(string $dir): int
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        );

        $count = 0;
        foreach ($iterator as $item) {
            if ($item->isFile()) {
                $count++;
            }
        }

        return $count;
    }
}
