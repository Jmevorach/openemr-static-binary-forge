<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

use InvalidArgumentException;

final readonly class ProcOpenRunner implements ProcessRunnerInterface
{
    public function run(array $command, ?string $cwd = null, ?array $env = null): ProcessResult
    {
        if ($command === []) {
            throw new InvalidArgumentException('Command array must not be empty');
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pipes = [];
        $process = proc_open($command, $descriptors, $pipes, $cwd, $env);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return new ProcessResult($exitCode, $stdout, $stderr);
    }
}
