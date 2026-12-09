<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

final readonly class PlatformTarget
{
    public function __construct(
        public string $id,
        public string $osType,
        public string $binaryOs,
        public string $arch,
        public string $directory,
        public string $runnerDescription,
        public bool $includeUnversionedPhar,
        public bool $usesTarballPackage,
    ) {
    }
}
