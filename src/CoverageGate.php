<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

use InvalidArgumentException;
use RuntimeException;
use SimpleXMLElement;

final class CoverageGate
{
    /**
     * @param list<string> $expectedPhpFiles Relative paths from repo root
     * @param list<string> $expectedBashFiles Relative paths from repo root
     * @return array{
     *   phpTotalLines: int,
     *   phpCoveredLines: int,
     *   bashTotalLines: int,
     *   bashCoveredLines: int,
     *   failures: list<string>
     * }
     */
    public function verify(
        string $repoRoot,
        string $phpCloverXmlPath,
        string $bashCoberturaXmlPath,
        array $expectedPhpFiles,
        array $expectedBashFiles,
    ): array {
        $normalizedRoot = rtrim((string) (realpath($repoRoot) ?: $repoRoot), '/');

        $phpMap = $this->parseClover($phpCloverXmlPath, $normalizedRoot);
        $bashMap = $this->parseCobertura($bashCoberturaXmlPath, $normalizedRoot);

        $failures = [];
        $phpTotal = 0;
        $phpCovered = 0;

        foreach ($expectedPhpFiles as $relFile) {
            $absFile = $normalizedRoot . '/' . ltrim($relFile, '/');
            if (!isset($phpMap[$relFile])) {
                if ($this->isPureInterfaceFile($absFile)) {
                    continue;
                }
                $failures[] = "PHP file missing from Clover coverage report: {$relFile}";
                continue;
            }

            foreach ($phpMap[$relFile] as $lineNum => $hits) {
                $phpTotal++;
                if ($hits > 0) {
                    $phpCovered++;
                } else {
                    $failures[] = "Uncovered PHP line: {$relFile}:{$lineNum}";
                }
            }
        }

        $bashTotal = 0;
        $bashCovered = 0;

        foreach ($expectedBashFiles as $relFile) {
            if (!isset($bashMap[$relFile])) {
                $failures[] = "Bash script missing from kcov Cobertura report: {$relFile}";
                continue;
            }

            foreach ($bashMap[$relFile] as $lineNum => $hits) {
                $bashTotal++;
                if ($hits > 0) {
                    $bashCovered++;
                } else {
                    $failures[] = "Uncovered Bash line: {$relFile}:{$lineNum}";
                }
            }
        }

        return [
            'phpTotalLines' => $phpTotal,
            'phpCoveredLines' => $phpCovered,
            'bashTotalLines' => $bashTotal,
            'bashCoveredLines' => $bashCovered,
            'failures' => $failures,
        ];
    }

    /**
     * @return array<string, array<int, int>>
     */
    public function parseClover(string $xmlPath, string $repoRoot): array
    {
        $xml = $this->loadXml($xmlPath);
        $fileNodes = $xml->xpath('//file') ?: [];

        $coverage = [];
        foreach ($fileNodes as $fileNode) {
            $rawName = (string) ($fileNode['name'] ?? '');
            if ($rawName === '') {
                continue;
            }
            $relPath = $this->toRelativePath($rawName, $repoRoot);
            if (!isset($coverage[$relPath])) {
                $coverage[$relPath] = [];
            }

            foreach ($fileNode->line as $lineNode) {
                if ((string) ($lineNode['type'] ?? '') !== 'stmt') {
                    continue;
                }
                $lineNum = (int) ($lineNode['num'] ?? 0);
                $count = (int) ($lineNode['count'] ?? 0);
                $coverage[$relPath][$lineNum] = ($coverage[$relPath][$lineNum] ?? 0) + $count;
            }
        }

        return $coverage;
    }

    /**
     * @return array<string, array<int, int>>
     */
    public function parseCobertura(string $xmlPath, string $repoRoot): array
    {
        $xml = $this->loadXml($xmlPath);
        $sources = [];
        foreach ($xml->xpath('//sources/source') ?: [] as $sourceNode) {
            $src = rtrim(trim((string) $sourceNode), '/');
            if ($src !== '') {
                $sources[] = $src;
            }
        }

        $coverage = [];
        foreach ($xml->xpath('//class') ?: [] as $classNode) {
            $filename = ltrim((string) ($classNode['filename'] ?? ''), '/');
            if ($filename === '') {
                continue;
            }

            $resolved = '/' . $filename;
            foreach ($sources as $srcPrefix) {
                $candidate = $srcPrefix . '/' . $filename;
                if (is_file($candidate)) {
                    $resolved = $candidate;
                    break;
                }
            }
            if (!is_file($resolved) && is_file($repoRoot . '/' . $filename)) {
                $resolved = $repoRoot . '/' . $filename;
            }

            $relPath = $this->toRelativePath($resolved, $repoRoot);
            if (!isset($coverage[$relPath])) {
                $coverage[$relPath] = [];
            }

            $lineNodes = $classNode->xpath('lines/line') ?: [];
            foreach ($lineNodes as $lineNode) {
                $lineNum = (int) ($lineNode['number'] ?? 0);
                $hits = (int) ($lineNode['hits'] ?? 0);
                $coverage[$relPath][$lineNum] = ($coverage[$relPath][$lineNum] ?? 0) + $hits;
            }
        }

        return $coverage;
    }

    private function loadXml(string $xmlPath): SimpleXMLElement
    {
        if (!is_file($xmlPath)) {
            throw new InvalidArgumentException("Coverage XML file does not exist: {$xmlPath}");
        }

        $contents = (string) file_get_contents($xmlPath);
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($contents);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            throw new RuntimeException("Malformed coverage XML file: {$xmlPath}");
        }

        return $xml;
    }

    private function toRelativePath(string $path, string $repoRoot): string
    {
        $real = realpath($path);
        $normalized = $real !== false ? $real : $path;

        $prefix = $repoRoot . '/';
        if (str_starts_with($normalized, $prefix)) {
            return substr($normalized, strlen($prefix));
        }

        $repoBasename = basename($repoRoot) . '/';
        $pos = strpos($normalized, $repoBasename);
        if ($pos !== false) {
            return substr($normalized, $pos + strlen($repoBasename));
        }

        return ltrim($normalized, '/');
    }

    private function isPureInterfaceFile(string $absFile): bool
    {
        if (!is_file($absFile)) {
            return false;
        }
        $contents = (string) file_get_contents($absFile);
        return preg_match('/^\s*interface\s+\w+/m', $contents) === 1
            && preg_match('/^\s*(?:final\s+|readonly\s+)*class\s+\w+/m', $contents) !== 1;
    }
}
