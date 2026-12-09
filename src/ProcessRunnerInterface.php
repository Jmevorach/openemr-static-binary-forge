<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

interface ProcessRunnerInterface
{
    /**
     * @param list<string> $command
     * @param array<string, string>|null $env
     */
    public function run(array $command, ?string $cwd = null, ?array $env = null): ProcessResult;
}
