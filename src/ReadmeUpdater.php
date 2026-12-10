<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

use RuntimeException;

final class ReadmeUpdater
{
    /** @var array<string, string> targetId => relative README path */
    private const PLATFORM_READMES = [
        'mac_os' => 'mac_os/README.md',
        'linux_amd64' => 'linux_amd64/README.md',
        'linux_arm64' => 'linux_arm64/README.md',
        'freebsd' => 'freebsd/README.md',
    ];

    /**
     * Updates root and platform README.md files to point at the given release set.
     *
     * @return list<string> Relative paths of files whose contents changed
     */
    public function updateAll(
        string $repoRoot,
        string $openEmrTag,
        string $phpLine,
        string $phpPatchVersion,
        string $freebsdVersion,
        string $releaseDate,
        string $repo = ReleaseNotesRenderer::DEFAULT_REPO,
    ): array {
        $root = rtrim($repoRoot, '/');
        $normalizedTag = ReleaseNaming::normalizeOpenEmrTag($openEmrTag);
        $dottedOpenEmr = ReleaseNaming::dottedOpenEmrVersion($normalizedTag);
        $normalizedPhpLine = ReleaseNaming::phpMajorMinor($phpLine);
        $validDate = ReleaseNaming::validateReleaseDate($releaseDate);
        $targets = ReleaseNaming::targets($freebsdVersion);

        $tagsById = [];
        foreach ($targets as $id => $target) {
            $tagsById[$id] = ReleaseNaming::releaseTag($target, $normalizedPhpLine, $normalizedTag, $validDate);
        }

        $modified = [];

        $rootRel = 'README.md';
        $rootPath = "{$root}/{$rootRel}";
        $rootOrig = $this->readFile($rootPath);
        $rootNext = $this->transformRootReadme($rootOrig, $tagsById, $repo);
        if ($rootNext !== $rootOrig) {
            file_put_contents($rootPath, $rootNext);
            $modified[] = $rootRel;
        }

        foreach (self::PLATFORM_READMES as $targetId => $relPath) {
            $fullPath = "{$root}/{$relPath}";
            $orig = $this->readFile($fullPath);
            $next = $this->transformPlatformReadme(
                $orig,
                $targets[$targetId],
                $tagsById[$targetId],
                $normalizedTag,
                $dottedOpenEmr,
                $normalizedPhpLine,
                $phpPatchVersion,
                $freebsdVersion,
                $repo,
            );
            if ($next !== $orig) {
                file_put_contents($fullPath, $next);
                $modified[] = $relPath;
            }
        }

        return $modified;
    }

    /**
     * @param array<string, string> $tagsById
     */
    private function transformRootReadme(string $content, array $tagsById, string $repo): string
    {
        $map = [
            'macOS' => $tagsById['mac_os'],
            'Linux amd64' => $tagsById['linux_amd64'],
            'Linux arm64' => $tagsById['linux_arm64'],
            'FreeBSD' => $tagsById['freebsd'],
        ];

        $updated = $content;
        foreach ($map as $label => $newTag) {
            $url = "https://github.com/{$repo}/releases/tag/{$newTag}";
            $pattern = '/^-\s+\*\*' . preg_quote($label, '/') . '\*\*:\s+\[[^\]]+\]\([^)]+\)/m';
            $replacement = "- **{$label}**: [{$newTag}]({$url})";
            $updated = (string) preg_replace($pattern, $replacement, $updated);
        }

        return $updated;
    }

    private function transformPlatformReadme(
        string $content,
        PlatformTarget $target,
        string $newReleaseTag,
        string $openEmrTag,
        string $dottedOpenEmr,
        string $phpLine,
        string $phpPatchVersion,
        string $freebsdVersion,
        string $repo,
    ): string {
        $releaseUrl = "https://github.com/{$repo}/releases/tag/{$newReleaseTag}";
        $updated = $content;

        // 1. Update pre-built binary links & Latest Release badge line
        $updated = (string) preg_replace(
            '#\[releases page\]\(https://github\.com/[^)]+/releases/tag/[^)]+\)#',
            "[releases page]({$releaseUrl})",
            $updated,
        );
        $updated = (string) preg_replace(
            '/^\*\*Latest Release\*\*:\s*\[[^\]]+\]\([^)]+\)/m',
            "**Latest Release**: [{$newReleaseTag}]({$releaseUrl})",
            $updated,
        );

        // 2. Update example version prose & default descriptions
        $updated = (string) preg_replace(
            '/For example, to build OpenEMR version [0-9.]+:/',
            "For example, to build OpenEMR version {$dottedOpenEmr}:",
            $updated,
        );
        $updated = (string) preg_replace(
            '/If no version is specified, it defaults to `v\d+(?:_\d+)+` with PHP \d+\.\d+ \(the current \d+\.\d+ patch, \d+\.\d+\.\d+\)\./',
            "If no version is specified, it defaults to `{$openEmrTag}` with PHP {$phpLine} (the current {$phpLine} patch, {$phpPatchVersion}).",
            $updated,
        );
        $updated = (string) preg_replace(
            '/^The default PHP version is \d+\.\d+\./m',
            "The default PHP version is {$phpLine}.",
            $updated,
        );

        // 3. Update versioned CLI examples & artifact filenames
        $updated = (string) preg_replace(
            '#(\./build-freebsd\.sh)\s+v\d+(?:_\d+)+\s+\d+\.\d+\s+\d+\.\d+#',
            "\$1 {$openEmrTag} {$freebsdVersion} {$phpLine}",
            $updated,
        );
        $updated = (string) preg_replace(
            '#(\./build-(?:macos|linux|freebsd)\.sh)\s+v\d+(?:_\d+)+(\s|$)#m',
            '$1 ' . $openEmrTag . '$2',
            $updated,
        );
        $updated = (string) preg_replace(
            '/(PHP_VERSION=\d+\.\d+\s+\.\/build-(?:macos|linux)\.sh)\s+v\d+(?:_\d+)+/',
            '$1 ' . $openEmrTag,
            $updated,
        );

        // Update artifact filename examples (and FreeBSD arch to match official amd64 release)
        $updated = (string) preg_replace(
            '/\bopenemr-v\d+(?:_\d+)+-freebsd-(?:arm64|amd64)\b/',
            "openemr-{$openEmrTag}-freebsd-{$target->arch}",
            $updated,
        );
        $updated = (string) preg_replace(
            '/\b(php-(?:cli|cgi|fpm))-v\d+(?:_\d+)+-freebsd-(?:arm64|amd64)\b/',
            '$1-' . $openEmrTag . "-freebsd-{$target->arch}",
            $updated,
        );
        $updated = (string) preg_replace(
            '/\b(openemr|php-cli|php-cgi|php-fpm)-v\d+(?:_\d+)+-(macos|linux)-(arm64|x86_64|amd64)\b/',
            '$1-' . $openEmrTag . '-$2-$3',
            $updated,
        );
        $updated = (string) preg_replace(
            '/\bopenemr-v\d+(?:_\d+)+\.phar\b/',
            "openemr-{$openEmrTag}.phar",
            $updated,
        );

        // FreeBSD arguments table & git clone example
        if ($target->id === 'freebsd') {
            $updated = (string) preg_replace(
                '/^\|\s*`openemr_version`\s*\|\s*OpenEMR tag to build\s*\|\s*v\d+(?:_\d+)+\s*\|/m',
                "| `openemr_version` | OpenEMR tag to build | {$openEmrTag} |",
                $updated,
            );
            $updated = (string) preg_replace(
                '/^\|\s*`freebsd_version`\s*\|\s*FreeBSD version\s*\|\s*\d+\.\d+\s*\|/m',
                "| `freebsd_version` | FreeBSD version | {$freebsdVersion} |",
                $updated,
            );
            $updated = (string) preg_replace(
                '/^\|\s*`php_version`\s*\|\s*PHP version to build\s*\|\s*[^|]+\|/m',
                "| `php_version` | PHP version to build | {$phpLine} (current patch, {$phpPatchVersion}) |",
                $updated,
            );
            $updated = (string) preg_replace(
                '/(git clone --depth 1 --branch )v\d+(?:_\d+)+( https:\/\/github\.com\/openemr\/openemr\.git)/',
                '${1}' . $openEmrTag . '${2}',
                $updated,
            );
            $updated = (string) preg_replace(
                '/(git clone --depth 1 --branch )php-\d+\.\d+( https:\/\/github\.com\/php\/php-src\.git)/',
                '${1}php-' . $phpLine . '${2}',
                $updated,
            );
        }

        return $updated;
    }

    private function readFile(string $path): string
    {
        if (!is_file($path)) {
            throw new RuntimeException("README file not found: {$path}");
        }
        return (string) file_get_contents($path);
    }
}
