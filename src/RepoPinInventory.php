<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

use RuntimeException;

final class RepoPinInventory
{
    /**
     * Inspects repository workflow and Dockerfile configurations to extract
     * every pinned OS, container base image, build tool, and GitHub Action version.
     *
     * @return array{
     *   phpLine: string,
     *   freebsdVersion: string,
     *   spcVersion: string,
     *   nodeMajor: string,
     *   ubuntuRelease: string,
     *   ubuntuArmRunner: string,
     *   debianCodename: string,
     *   kcovTag: string,
     *   imagickRef: string,
     *   phpredisRef: string,
     *   libtiffTag: string,
     *   githubActions: array<string, string>
     * }
     */
    public function read(string $repoRoot): array
    {
        $root = rtrim($repoRoot, '/');
        $buildWorkflow = $this->readFile("{$root}/.github/workflows/build-and-release.yml");
        $checkWorkflow = $this->readFile("{$root}/.github/workflows/check-upstream-versions.yml");
        $ciWorkflow = $this->readFile("{$root}/.github/workflows/ci.yml");
        $builderDockerfile = $this->readFile("{$root}/config/Dockerfile.linux-builder");
        $runtimeDockerfile = $this->readFile("{$root}/linux_amd64/Dockerfile");
        $commonShell = $this->readFile("{$root}/scripts/lib/common.sh");

        $allWorkflows = $buildWorkflow . "\n" . $checkWorkflow . "\n" . $ciWorkflow;

        return [
            'phpLine' => $this->extractYamlInputDefault($buildWorkflow, 'php_version'),
            'freebsdVersion' => $this->extractYamlInputDefault($buildWorkflow, 'freebsd_version'),
            'spcVersion' => $this->extractYamlInputDefault($buildWorkflow, 'spc_version'),
            'nodeMajor' => $this->extractRegex(
                $buildWorkflow,
                '/node-version:\s*"([0-9]+)"/',
                'node-version in build-and-release.yml',
            ),
            'ubuntuRelease' => $this->extractRegex(
                $builderDockerfile,
                '/^ARG\s+DOCKER_BASE_IMAGE=ubuntu:([0-9]+\.[0-9]+)/m',
                'DOCKER_BASE_IMAGE in config/Dockerfile.linux-builder',
            ),
            'ubuntuArmRunner' => $this->extractRegex(
                $buildWorkflow,
                '/runs-on:\s*ubuntu-([0-9]+\.[0-9]+)-arm/',
                'ARM64 Ubuntu runner in build-and-release.yml',
            ),
            'debianCodename' => $this->extractRegex(
                $runtimeDockerfile,
                '/^FROM\s+debian:([a-z0-9]+)-slim/m',
                'Debian slim base image in linux_amd64/Dockerfile',
            ),
            'kcovTag' => $this->extractRegex(
                $ciWorkflow,
                '/--branch\s+(v[0-9]+)\s+https:\/\/github\.com\/SimonKagstrom\/kcov/',
                'kcov tag in ci.yml',
            ),
            'imagickRef' => $this->extractRegex(
                $commonShell,
                '/^export\s+FORGE_DEFAULT_IMAGICK_REF="([^"]+)"/m',
                'FORGE_DEFAULT_IMAGICK_REF in scripts/lib/common.sh',
            ),
            'phpredisRef' => $this->extractRegex(
                $commonShell,
                '/^export\s+FORGE_DEFAULT_PHPREDIS_REF="([^"]+)"/m',
                'FORGE_DEFAULT_PHPREDIS_REF in scripts/lib/common.sh',
            ),
            'libtiffTag' => $this->extractRegex(
                $commonShell,
                '/^export\s+FORGE_DEFAULT_LIBTIFF_TAG="([^"]+)"/m',
                'FORGE_DEFAULT_LIBTIFF_TAG in scripts/lib/common.sh',
            ),
            'githubActions' => $this->extractGithubActionPins($allWorkflows),
        ];
    }

    /**
     * @return array<string, string> Map of "owner/repo" => lowest pinned major string (e.g. "7")
     */
    private function extractGithubActionPins(string $workflowsContent): array
    {
        preg_match_all('/^\s*(?:-\s*)?uses:\s*([A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+)@v([0-9]+)/m', $workflowsContent, $matches, PREG_SET_ORDER);
        $pins = [];
        foreach ($matches as $match) {
            $actionRepo = $match[1];
            $major = $match[2];
            if (!isset($pins[$actionRepo]) || version_compare($major, $pins[$actionRepo], '<')) {
                $pins[$actionRepo] = $major;
            }
        }
        ksort($pins);
        return $pins;
    }

    private function readFile(string $path): string
    {
        if (!is_file($path)) {
            throw new RuntimeException("Repository configuration file not found: {$path}");
        }
        return (string) file_get_contents($path);
    }

    private function extractYamlInputDefault(string $yaml, string $inputName): string
    {
        $pattern = '/^\s*' . preg_quote($inputName, '/') . ':\s*(?:\n\s+[^\n]+)*?\n\s+default:\s*"([^"]+)"/m';
        return $this->extractRegex($yaml, $pattern, "input '{$inputName}' default");
    }

    private function extractRegex(string $content, string $pattern, string $label): string
    {
        if (preg_match($pattern, $content, $matches) !== 1) {
            throw new RuntimeException("Unable to parse {$label}");
        }
        return $matches[1];
    }
}
