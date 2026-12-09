<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

final readonly class UpstreamVersionChecker
{
    public const ISSUE_LABEL = 'build-update';
    public const MARKER_PREFIX = '<!-- forge-upstream-check:';

    private const LINUX_TAG_PATTERN = '/^linux_(amd64|arm64)-(php\d+)-openemr-(v\d+(?:_\d+)+)-\1-(\d{8})$/';

    public function __construct(
        private HttpClientInterface $httpClient,
        private string $githubApiBase = 'https://api.github.com',
        private string $phpReleasesUrl = 'https://www.php.net/releases/index.php',
        private string $freebsdVmImagesUrl = 'https://download.freebsd.org/releases/VM-IMAGES/',
        private string $nodeDistIndexUrl = 'https://nodejs.org/dist/index.json',
        private string $ubuntuMetaReleaseLtsUrl = 'https://changelogs.ubuntu.com/meta-release-lts',
        private string $debianStableReleaseUrl = 'https://deb.debian.org/debian/dists/stable/Release',
        private string $gitlabApiBase = 'https://gitlab.com/api/v4',
    ) {
    }

    public function resolveOpenEmrTag(string $requestedVersion, string $openEmrRepo = 'openemr/openemr'): string
    {
        $trimmed = trim($requestedVersion);
        if ($trimmed !== '' && strtolower($trimmed) !== 'latest') {
            $tag = ReleaseNaming::normalizeOpenEmrTag($trimmed);
            if (!$this->openEmrTagHasTests($openEmrRepo, $tag)) {
                throw new RuntimeException(
                    "OpenEMR tag {$tag} on {$openEmrRepo} does not exist or lacks tests/ directory",
                );
            }
            return $tag;
        }

        $releases = $this->fetchJsonList("{$this->githubApiBase}/repos/{$openEmrRepo}/releases?per_page=30");
        $candidates = [];

        foreach ($releases as $release) {
            if (($release['draft'] ?? false) === true || ($release['prerelease'] ?? false) === true) {
                continue;
            }
            $tagName = $release['tag_name'] ?? null;
            if (!is_string($tagName) || preg_match('/^v\d+(?:_\d+)+$/', $tagName) !== 1) {
                continue;
            }
            $candidates[] = $tagName;
        }

        usort(
            $candidates,
            static fn (string $a, string $b): int => version_compare(
                ReleaseNaming::dottedOpenEmrVersion($b),
                ReleaseNaming::dottedOpenEmrVersion($a),
            ),
        );

        foreach ($candidates as $candidate) {
            if ($this->openEmrTagHasTests($openEmrRepo, $candidate)) {
                return $candidate;
            }
        }

        throw new RuntimeException("No valid published OpenEMR release tag found on {$openEmrRepo}");
    }

    /**
     * @return array{
     *   line: string,
     *   version: string,
     *   releaseDateYmd: ?string,
     *   isSecurity: bool,
     *   newestSupportedLine: ?string
     * }
     */
    public function resolvePhpRelease(string $phpVersionInput): array
    {
        $trimmed = trim($phpVersionInput);
        if (preg_match('/^(\d+\.\d+)\.(\d+)$/', $trimmed, $exactMatch) === 1) {
            return [
                'line' => $exactMatch[1],
                'version' => $trimmed,
                'releaseDateYmd' => null,
                'isSecurity' => false,
                'newestSupportedLine' => null,
            ];
        }

        $line = ReleaseNaming::phpMajorMinor($trimmed);
        $url = $this->phpReleasesUrl . '?json&version=' . rawurlencode($line);
        $payload = $this->fetchJsonObject($url);

        $version = $payload['version'] ?? null;
        if (!is_string($version) || preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1) {
            throw new RuntimeException("php.net did not return a valid patch version for PHP {$line}");
        }

        $tags = $payload['tags'] ?? [];
        $isSecurity = is_array($tags) && in_array('security', $tags, true);

        $dateYmd = null;
        if (is_string($payload['date'] ?? null) && $payload['date'] !== '') {
            $parsedDate = DateTimeImmutable::createFromFormat('!j M Y', $payload['date']);
            if ($parsedDate !== false) {
                $dateYmd = $parsedDate->format('Ymd');
            }
        }

        $newestSupportedLine = null;
        $supported = $payload['supported_versions'] ?? [];
        if (is_array($supported)) {
            foreach ($supported as $candidateLine) {
                if (
                    is_string($candidateLine)
                    && preg_match('/^\d+\.\d+$/', $candidateLine) === 1
                    && version_compare($candidateLine, $line, '>')
                    && ($newestSupportedLine === null || version_compare($candidateLine, $newestSupportedLine, '>'))
                ) {
                    $newestSupportedLine = $candidateLine;
                }
            }
        }

        return [
            'line' => $line,
            'version' => $version,
            'releaseDateYmd' => $dateYmd,
            'isSecurity' => $isSecurity,
            'newestSupportedLine' => $newestSupportedLine,
        ];
    }

    public function resolveLatestFreebsdRelease(): string
    {
        $html = $this->fetchText($this->freebsdVmImagesUrl);
        if (preg_match_all('/\b(\d+\.\d+)-RELEASE\b/', $html, $matches) < 1) {
            throw new RuntimeException("Unable to discover FreeBSD releases from {$this->freebsdVmImagesUrl}");
        }

        $versions = array_values(array_unique($matches[1]));
        usort($versions, static fn (string $a, string $b): int => version_compare($b, $a));
        return $versions[0];
    }

    public function resolveLatestGithubReleaseTag(string $repo, bool $includePrerelease = false): string
    {
        $releases = $this->fetchJsonList("{$this->githubApiBase}/repos/{$repo}/releases?per_page=20");
        $versions = [];
        foreach ($releases as $release) {
            if (($release['draft'] ?? false) === true) {
                continue;
            }
            if (!$includePrerelease && ($release['prerelease'] ?? false) === true) {
                continue;
            }
            $tag = $release['tag_name'] ?? null;
            if (is_string($tag) && $tag !== '') {
                $versions[] = $tag;
            }
        }

        if ($versions === []) {
            throw new RuntimeException("No stable releases found on {$repo}");
        }

        usort(
            $versions,
            static fn (string $a, string $b): int => version_compare(ltrim($b, 'vV'), ltrim($a, 'vV')),
        );
        return $versions[0];
    }

    public function resolveGithubBranchHeadSha(string $repo, string $branch = 'master'): string
    {
        $payload = $this->fetchJsonObject("{$this->githubApiBase}/repos/{$repo}/commits/" . rawurlencode($branch));
        $sha = $payload['sha'] ?? null;
        if (!is_string($sha) || preg_match('/^[0-9a-f]{40}$/i', $sha) !== 1) {
            throw new RuntimeException("Unable to resolve HEAD commit SHA for {$repo}@{$branch}");
        }
        return strtolower($sha);
    }

    public function resolveLatestGitlabStableTag(string $encodedProject): string
    {
        $tags = $this->fetchJsonList("{$this->gitlabApiBase}/projects/{$encodedProject}/repository/tags?per_page=25");
        $versions = [];
        foreach ($tags as $tagEntry) {
            $name = $tagEntry['name'] ?? null;
            if (is_string($name) && preg_match('/^v\d+\.\d+\.\d+$/', $name) === 1) {
                $versions[] = $name;
            }
        }
        if ($versions === []) {
            throw new RuntimeException("No stable vX.Y.Z tags found on GitLab project {$encodedProject}");
        }
        usort(
            $versions,
            static fn (string $a, string $b): int => version_compare(ltrim($b, 'vV'), ltrim($a, 'vV')),
        );
        return $versions[0];
    }

    /**
     * @return array{major: string, fullVersion: string, codename: string}
     */
    public function resolveLatestNodeLts(): array
    {
        $entries = $this->fetchJsonList($this->nodeDistIndexUrl);
        $best = null;

        foreach ($entries as $entry) {
            $lts = $entry['lts'] ?? false;
            $version = $entry['version'] ?? null;
            if ($lts === false || !is_string($lts) || !is_string($version)) {
                continue;
            }
            if (preg_match('/^v(\d+)\.(\d+)\.(\d+)$/', $version, $m) !== 1) {
                continue;
            }
            $normalized = "{$m[1]}.{$m[2]}.{$m[3]}";
            if ($best === null || version_compare($normalized, $best['normalized'], '>')) {
                $best = [
                    'major' => $m[1],
                    'fullVersion' => $version,
                    'codename' => $lts,
                    'normalized' => $normalized,
                ];
            }
        }

        if ($best === null) {
            throw new RuntimeException("Unable to find an Active LTS release in {$this->nodeDistIndexUrl}");
        }

        return [
            'major' => $best['major'],
            'fullVersion' => $best['fullVersion'],
            'codename' => $best['codename'],
        ];
    }

    public function resolveLatestUbuntuLts(): string
    {
        $text = $this->fetchText($this->ubuntuMetaReleaseLtsUrl);
        if (preg_match_all('/^Version:\s*(\d{2}\.04)(?:\.\d+)?\s+LTS\b/m', $text, $matches) < 1) {
            throw new RuntimeException("Unable to parse Ubuntu LTS versions from {$this->ubuntuMetaReleaseLtsUrl}");
        }

        $versions = array_values(array_unique($matches[1]));
        usort($versions, static fn (string $a, string $b): int => version_compare($b, $a));
        return $versions[0];
    }

    /**
     * @return array{codename: string, version: string}
     */
    public function resolveLatestDebianStable(): array
    {
        $text = $this->fetchText($this->debianStableReleaseUrl);
        if (preg_match('/^Codename:\s*([a-z0-9]+)\s*$/m', $text, $codeMatch) !== 1) {
            throw new RuntimeException("Unable to parse Debian stable codename from {$this->debianStableReleaseUrl}");
        }
        $version = preg_match('/^Version:\s*([0-9.]+)\s*$/m', $text, $verMatch) === 1
            ? $verMatch[1]
            : 'stable';

        return [
            'codename' => $codeMatch[1],
            'version' => $version,
        ];
    }

    /**
     * @return array{
     *   openemrTag: string,
     *   releaseDate: string,
     *   chronologicalDate: string,
     *   phpPatchVersion: ?string
     * }|null
     */
    public function findLatestPublishedForgeState(string $forgeRepo, string $phpLine): ?array
    {
        $selector = ReleaseNaming::phpSelector($phpLine);
        $releases = $this->fetchJsonList("{$this->githubApiBase}/repos/{$forgeRepo}/releases?per_page=100");

        /**
         * @var array<string, array{
         *   openemrTag: string,
         *   releaseDate: string,
         *   chronologicalDate: string,
         *   arches: array<string, list<string>>,
         *   phpPatchVersion: ?string
         * }> $grouped
         */
        $grouped = [];

        foreach ($releases as $release) {
            if (($release['draft'] ?? false) === true) {
                continue;
            }
            $tagName = $release['tag_name'] ?? null;
            if (!is_string($tagName) || preg_match(self::LINUX_TAG_PATTERN, $tagName, $matches) !== 1) {
                continue;
            }

            [, $arch, $tagPhpSelector, $openemrTag, $releaseDate] = $matches;
            if ($tagPhpSelector !== $selector) {
                continue;
            }

            $key = "{$openemrTag}@{$releaseDate}";
            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'openemrTag' => $openemrTag,
                    'releaseDate' => $releaseDate,
                    'chronologicalDate' => ReleaseNaming::chronologicalDate($releaseDate),
                    'arches' => [],
                    'phpPatchVersion' => null,
                ];
            }

            $assets = [];
            if (is_array($release['assets'] ?? null)) {
                foreach ($release['assets'] as $asset) {
                    if (is_array($asset) && is_string($asset['name'] ?? null)) {
                        $assets[] = $asset['name'];
                    }
                }
            }
            $grouped[$key]['arches'][$arch] = $assets;

            $body = is_string($release['body'] ?? null) ? $release['body'] : '';
            if (preg_match('/PHP Patch Version:\s*(\d+\.\d+\.\d+)/i', $body, $phpMatch) === 1) {
                $grouped[$key]['phpPatchVersion'] = $phpMatch[1];
            }
        }

        $complete = array_values(array_filter(
            $grouped,
            static function (array $candidate): bool {
                foreach (['amd64', 'arm64'] as $arch) {
                    if (!isset($candidate['arches'][$arch])) {
                        return false;
                    }
                    $target = ReleaseNaming::target("linux_{$arch}");
                    foreach (ReleaseNaming::expectedAssets($target, $candidate['openemrTag']) as $required) {
                        if (!in_array($required, $candidate['arches'][$arch], true)) {
                            return false;
                        }
                    }
                }
                return true;
            },
        ));

        if ($complete === []) {
            return null;
        }

        usort($complete, static function (array $a, array $b): int {
            $verCmp = version_compare(
                ReleaseNaming::dottedOpenEmrVersion($b['openemrTag']),
                ReleaseNaming::dottedOpenEmrVersion($a['openemrTag']),
            );
            return $verCmp !== 0 ? $verCmp : ($b['chronologicalDate'] <=> $a['chronologicalDate']);
        });

        $best = $complete[0];
        return [
            'openemrTag' => $best['openemrTag'],
            'releaseDate' => $best['releaseDate'],
            'chronologicalDate' => $best['chronologicalDate'],
            'phpPatchVersion' => $best['phpPatchVersion'],
        ];
    }

    /**
     * @return array{
     *   needsBuild: bool,
     *   needsPinUpdate: bool,
     *   needsAttention: bool,
     *   action: string,
     *   issueUrl: ?string,
     *   latestOpenEmrTag: string,
     *   latestPhpVersion: string,
     *   currentOpenEmrTag: ?string,
     *   currentPhpVersion: ?string,
     *   reasons: list<string>,
     *   reportMarkdown: string
     * }
     */
    public function checkAndNotify(
        string $forgeRepo = ReleaseNotesRenderer::DEFAULT_REPO,
        string $openEmrRepo = 'openemr/openemr',
        string $phpLine = '8.6',
        bool $dryRun = false,
        ?string $repoRoot = null,
    ): array {
        $pins = $repoRoot !== null ? (new RepoPinInventory())->read($repoRoot) : null;
        $effectivePhpLine = $pins['phpLine'] ?? $phpLine;

        $latestOpenEmrTag = $this->resolveOpenEmrTag('latest', $openEmrRepo);
        $latestPhp = $this->resolvePhpRelease($effectivePhpLine);
        $forgeState = $this->findLatestPublishedForgeState($forgeRepo, $latestPhp['line']);

        $buildReasons = [];
        $pinReasons = [];
        $componentRows = [];

        if ($forgeState === null) {
            $buildReasons[] = "No complete published forge release exists yet for PHP `{$latestPhp['line']}`.";
            $componentRows[] = [
                'OpenEMR Release',
                'None (for `php' . str_replace('.', '', $latestPhp['line']) . '`)',
                "`{$latestOpenEmrTag}`",
                'Action needed (build release)',
            ];
            $componentRows[] = [
                "PHP ({$latestPhp['line']} patch)",
                'None',
                "`{$latestPhp['version']}`",
                'Action needed (build release)',
            ];
        } else {
            $openEmrBehind = version_compare(
                ReleaseNaming::dottedOpenEmrVersion($latestOpenEmrTag),
                ReleaseNaming::dottedOpenEmrVersion($forgeState['openemrTag']),
                '>',
            );
            if ($openEmrBehind) {
                $buildReasons[] = "New OpenEMR release available: `{$latestOpenEmrTag}` (latest forge release is `{$forgeState['openemrTag']}`).";
            }
            $componentRows[] = [
                'OpenEMR Release',
                "`{$forgeState['openemrTag']}` (`{$forgeState['releaseDate']}`)",
                "`{$latestOpenEmrTag}`",
                $openEmrBehind ? 'Update available' : 'Up to date',
            ];

            $phpPatchBehind = false;
            if ($forgeState['phpPatchVersion'] !== null) {
                if (version_compare($latestPhp['version'], $forgeState['phpPatchVersion'], '>')) {
                    $phpPatchBehind = true;
                    $secSuffix = $latestPhp['isSecurity'] ? ' (security release)' : '';
                    $buildReasons[] = "New PHP patch version available: `{$latestPhp['version']}`{$secSuffix} (latest forge release built `{$forgeState['phpPatchVersion']}`).";
                }
            } elseif (
                $latestPhp['releaseDateYmd'] !== null
                && $latestPhp['releaseDateYmd'] > $forgeState['chronologicalDate']
            ) {
                $phpPatchBehind = true;
                $secSuffix = $latestPhp['isSecurity'] ? ' (security release)' : '';
                $buildReasons[] = "New PHP patch version `{$latestPhp['version']}`{$secSuffix} was released after the latest forge build date (`{$forgeState['releaseDate']}`).";
            }

            $currentPhpLabel = $forgeState['phpPatchVersion'] !== null
                ? "`{$forgeState['phpPatchVersion']}`"
                : "`{$latestPhp['line']}.x` (built `{$forgeState['releaseDate']}`)";
            $latestPhpLabel = "`{$latestPhp['version']}`" . ($latestPhp['isSecurity'] ? ' (security)' : '');
            $componentRows[] = [
                "PHP ({$latestPhp['line']} patch)",
                $currentPhpLabel,
                $latestPhpLabel,
                $phpPatchBehind ? 'Update available' : 'Up to date',
            ];
        }

        $fingerprintParts = [
            "openemr={$latestOpenEmrTag}",
            "php={$latestPhp['version']}",
        ];

        if ($latestPhp['newestSupportedLine'] !== null) {
            $pinReasons[] = "New stable PHP major.minor series available: `{$latestPhp['newestSupportedLine']}` (repo defaults to `{$latestPhp['line']}`).";
            $fingerprintParts[] = "phpline={$latestPhp['newestSupportedLine']}";
            $componentRows[] = [
                'PHP Series Line',
                "`{$latestPhp['line']}`",
                "`{$latestPhp['newestSupportedLine']}`",
                'Newer series available',
            ];
        } else {
            $componentRows[] = [
                'PHP Series Line',
                "`{$latestPhp['line']}`",
                "`{$latestPhp['line']}`",
                'Up to date',
            ];
        }

        if ($pins !== null) {
            $latestFreebsd = $this->resolveLatestFreebsdRelease();
            $freebsdBehind = version_compare($latestFreebsd, $pins['freebsdVersion'], '>');
            if ($freebsdBehind) {
                $pinReasons[] = "New FreeBSD release available: `{$latestFreebsd}` (repo pins `{$pins['freebsdVersion']}` in `.github/workflows/build-and-release.yml` and `scripts/lib/freebsd_vm.sh`).";
            }
            $fingerprintParts[] = "freebsd={$latestFreebsd}";
            $componentRows[] = [
                'FreeBSD VM Image',
                "`{$pins['freebsdVersion']}`",
                "`{$latestFreebsd}`",
                $freebsdBehind ? 'Update available' : 'Up to date',
            ];

            $latestSpc = $this->resolveLatestGithubReleaseTag('crazywhalecc/static-php-cli');
            $spcBehind = version_compare(ltrim($latestSpc, 'vV'), ltrim($pins['spcVersion'], 'vV'), '>');
            if ($spcBehind) {
                $pinReasons[] = "New Static PHP CLI (SPC) release available: `{$latestSpc}` (repo pins `{$pins['spcVersion']}` in `.github/workflows/build-and-release.yml` and `scripts/lib/build_spc.sh`).";
            }
            $fingerprintParts[] = "spc={$latestSpc}";
            $componentRows[] = [
                'Static PHP CLI (SPC)',
                "`{$pins['spcVersion']}`",
                "`{$latestSpc}`",
                $spcBehind ? 'Update available' : 'Up to date',
            ];

            $latestNode = $this->resolveLatestNodeLts();
            $nodeBehind = version_compare($latestNode['major'], $pins['nodeMajor'], '>');
            if ($nodeBehind) {
                $pinReasons[] = "New Node.js Active LTS major available: `{$latestNode['major']}` (`{$latestNode['fullVersion']}`, {$latestNode['codename']}; repo pins `{$pins['nodeMajor']}` in `.github/workflows/build-and-release.yml` and `config/Dockerfile.linux-builder`).";
            }
            $fingerprintParts[] = "node={$latestNode['major']}";
            $componentRows[] = [
                'Node.js Active LTS',
                "`{$pins['nodeMajor']}.x`",
                "`{$latestNode['major']}.x` (`{$latestNode['fullVersion']}` {$latestNode['codename']})",
                $nodeBehind ? 'Update available' : 'Up to date',
            ];

            $latestUbuntu = $this->resolveLatestUbuntuLts();
            $ubuntuDockerBehind = version_compare($latestUbuntu, $pins['ubuntuRelease'], '>');
            $ubuntuArmBehind = version_compare($latestUbuntu, $pins['ubuntuArmRunner'], '>');
            if ($ubuntuDockerBehind || $ubuntuArmBehind) {
                $pinReasons[] = "New Ubuntu LTS available: `{$latestUbuntu}` (Docker base pins `ubuntu:{$pins['ubuntuRelease']}`, ARM64 runner pins `ubuntu-{$pins['ubuntuArmRunner']}-arm`).";
            }
            $fingerprintParts[] = "ubuntu={$latestUbuntu}";
            $componentRows[] = [
                'Ubuntu LTS (Docker & ARM64 Runner)',
                "`ubuntu:{$pins['ubuntuRelease']}` / `ubuntu-{$pins['ubuntuArmRunner']}-arm`",
                "`ubuntu:{$latestUbuntu}`",
                ($ubuntuDockerBehind || $ubuntuArmBehind) ? 'Update available' : 'Up to date',
            ];

            $latestDebian = $this->resolveLatestDebianStable();
            $debianDiff = $latestDebian['codename'] !== $pins['debianCodename'];
            if ($debianDiff) {
                $pinReasons[] = "Debian stable codename changed to `{$latestDebian['codename']}` (Debian `{$latestDebian['version']}`; `linux_*/Dockerfile` pins `debian:{$pins['debianCodename']}-slim`).";
            }
            $fingerprintParts[] = "debian={$latestDebian['codename']}";
            $componentRows[] = [
                'Debian Slim Runtime Container',
                "`debian:{$pins['debianCodename']}-slim`",
                "`debian:{$latestDebian['codename']}-slim` (`{$latestDebian['version']}`)",
                $debianDiff ? 'Update available' : 'Up to date',
            ];

            $latestKcov = $this->resolveLatestGithubReleaseTag('SimonKagstrom/kcov');
            $kcovBehind = version_compare(ltrim($latestKcov, 'vV'), ltrim($pins['kcovTag'], 'vV'), '>');
            if ($kcovBehind) {
                $pinReasons[] = "New kcov release available: `{$latestKcov}` (CI pins `{$pins['kcovTag']}` in `.github/workflows/ci.yml`).";
            }
            $fingerprintParts[] = "kcov={$latestKcov}";
            $componentRows[] = [
                'kcov Coverage Engine',
                "`{$pins['kcovTag']}`",
                "`{$latestKcov}`",
                $kcovBehind ? 'Update available' : 'Up to date',
            ];

            $latestImagickRelease = $this->resolveLatestGithubReleaseTag('Imagick/imagick');
            $latestImagickSha = $this->resolveGithubBranchHeadSha('Imagick/imagick', 'master');
            $pinnedImagick = $pins['imagickRef'];
            $isCommitPin = preg_match('/^[0-9a-f]{40}$/i', $pinnedImagick) === 1;
            $pinnedShort = $isCommitPin ? substr($pinnedImagick, 0, 7) : $pinnedImagick;
            $latestShort = substr($latestImagickSha, 0, 7);

            $imagickBehind = false;
            if ($isCommitPin) {
                if (version_compare(ltrim($latestImagickRelease, 'vV'), '3.8.1', '>')) {
                    $imagickBehind = true;
                    $pinReasons[] = "New tagged `Imagick/imagick` release `{$latestImagickRelease}` is available (can replace commit pin `{$pinnedShort}` in `scripts/lib/common.sh`).";
                } elseif (strtolower($pinnedImagick) !== $latestImagickSha) {
                    $imagickBehind = true;
                    $pinReasons[] = "Newer `Imagick/imagick` master commit `{$latestShort}` is available (repo pins `{$pinnedShort}` in `scripts/lib/common.sh`).";
                }
            } elseif (version_compare(ltrim($latestImagickRelease, 'vV'), ltrim($pinnedImagick, 'vV'), '>')) {
                $imagickBehind = true;
                $pinReasons[] = "New `Imagick/imagick` release `{$latestImagickRelease}` is available (repo pins `{$pinnedImagick}` in `scripts/lib/common.sh`).";
            }
            $fingerprintParts[] = "imagick={$latestImagickRelease}@{$latestShort}";
            $componentRows[] = [
                'ext-imagick (`Imagick/imagick`)',
                "`{$pinnedShort}`",
                "release `{$latestImagickRelease}` / master `{$latestShort}`",
                $imagickBehind ? 'Update available' : 'Up to date',
            ];

            $latestPhpredisAny = $this->resolveLatestGithubReleaseTag('phpredis/phpredis', true);
            $pinnedRedis = $pins['phpredisRef'];
            $redisBehind = version_compare(
                strtolower(ltrim($latestPhpredisAny, 'vV')),
                strtolower(ltrim($pinnedRedis, 'vV')),
                '>',
            );
            if ($redisBehind) {
                $pinReasons[] = "New `phpredis/phpredis` release `{$latestPhpredisAny}` is available (repo pins `{$pinnedRedis}` in `scripts/lib/common.sh`).";
            }
            $fingerprintParts[] = "phpredis={$latestPhpredisAny}";
            $componentRows[] = [
                'ext-redis (`phpredis/phpredis`)',
                "`{$pinnedRedis}`",
                "`{$latestPhpredisAny}`",
                $redisBehind ? 'Update available' : 'Up to date',
            ];

            $latestLibtiff = $this->resolveLatestGitlabStableTag('libtiff%2Flibtiff');
            $libtiffBehind = version_compare(ltrim($latestLibtiff, 'vV'), ltrim($pins['libtiffTag'], 'vV'), '>');
            if ($libtiffBehind) {
                $pinReasons[] = "New `libtiff` release `{$latestLibtiff}` is available on GitLab (repo pins `{$pins['libtiffTag']}` in `scripts/lib/common.sh`).";
            }
            $fingerprintParts[] = "libtiff={$latestLibtiff}";
            $componentRows[] = [
                'libtiff Mirror (`gitlab.com/libtiff/libtiff`)',
                "`{$pins['libtiffTag']}`",
                "`{$latestLibtiff}`",
                $libtiffBehind ? 'Update available' : 'Up to date',
            ];

            foreach ($pins['githubActions'] as $actionRepo => $pinnedMajor) {
                $latestActionTag = $this->resolveLatestGithubReleaseTag($actionRepo);
                $latestMajor = explode('.', ltrim($latestActionTag, 'vV'))[0];
                $actionBehind = version_compare($latestMajor, $pinnedMajor, '>');
                if ($actionBehind) {
                    $pinReasons[] = "New major version of GitHub Action `{$actionRepo}` available: `v{$latestMajor}` (`{$latestActionTag}`; workflows pin `@v{$pinnedMajor}`).";
                }
                $fingerprintParts[] = "action:{$actionRepo}=v{$latestMajor}";
                $componentRows[] = [
                    "Action `{$actionRepo}`",
                    "`@v{$pinnedMajor}`",
                    "`@v{$latestMajor}` (`{$latestActionTag}`)",
                    $actionBehind ? 'Update available' : 'Up to date',
                ];
            }
        }

        $needsBuild = $buildReasons !== [];
        $needsPinUpdate = $pinReasons !== [];
        $allReasons = array_merge($buildReasons, $pinReasons);
        $reportTable = $this->renderComponentTable($componentRows);

        if ($allReasons === []) {
            $cleanReport = "## Monthly Upstream & Toolchain Report\n\nAll published binaries, OS images, containers, and build-tool pins are up to date.\n\n{$reportTable}";
            return [
                'needsBuild' => false,
                'needsPinUpdate' => false,
                'needsAttention' => false,
                'action' => 'up_to_date',
                'issueUrl' => null,
                'latestOpenEmrTag' => $latestOpenEmrTag,
                'latestPhpVersion' => $latestPhp['version'],
                'currentOpenEmrTag' => $forgeState['openemrTag'],
                'currentPhpVersion' => $forgeState['phpPatchVersion'],
                'reasons' => [],
                'reportMarkdown' => $cleanReport,
            ];
        }

        $marker = self::buildMarkerFromParts($fingerprintParts);
        $title = $this->buildIssueTitle($needsBuild, $needsPinUpdate, $latestOpenEmrTag, $latestPhp['version']);
        $body = $this->renderIssueBody(
            $forgeRepo,
            $latestOpenEmrTag,
            $latestPhp['line'],
            $allReasons,
            $reportTable,
            $needsBuild,
            $marker,
        );

        if ($dryRun) {
            return [
                'needsBuild' => $needsBuild,
                'needsPinUpdate' => $needsPinUpdate,
                'needsAttention' => true,
                'action' => 'dry_run',
                'issueUrl' => null,
                'latestOpenEmrTag' => $latestOpenEmrTag,
                'latestPhpVersion' => $latestPhp['version'],
                'currentOpenEmrTag' => $forgeState['openemrTag'] ?? null,
                'currentPhpVersion' => $forgeState['phpPatchVersion'] ?? null,
                'reasons' => $allReasons,
                'reportMarkdown' => $body,
            ];
        }

        [$action, $issueUrl] = $this->upsertTrackingIssue($forgeRepo, $title, $body, $marker);

        return [
            'needsBuild' => $needsBuild,
            'needsPinUpdate' => $needsPinUpdate,
            'needsAttention' => true,
            'action' => $action,
            'issueUrl' => $issueUrl,
            'latestOpenEmrTag' => $latestOpenEmrTag,
            'latestPhpVersion' => $latestPhp['version'],
            'currentOpenEmrTag' => $forgeState['openemrTag'] ?? null,
            'currentPhpVersion' => $forgeState['phpPatchVersion'] ?? null,
            'reasons' => $allReasons,
            'reportMarkdown' => $body,
        ];
    }

    public static function buildMarker(string $openEmrTag, string $phpPatchVersion): string
    {
        return self::buildMarkerFromParts([
            "openemr={$openEmrTag}",
            "php={$phpPatchVersion}",
        ]);
    }

    /**
     * @param list<string> $parts
     */
    public static function buildMarkerFromParts(array $parts): string
    {
        return self::MARKER_PREFIX . implode(';', $parts) . ' -->';
    }

    private function buildIssueTitle(
        bool $needsBuild,
        bool $needsPinUpdate,
        string $latestOpenEmrTag,
        string $latestPhpVersion,
    ): string {
        if ($needsBuild && $needsPinUpdate) {
            return "Monthly Forge Report: OpenEMR {$latestOpenEmrTag} / PHP {$latestPhpVersion} + toolchain updates available";
        }
        if ($needsBuild) {
            return "New upstream release available: OpenEMR {$latestOpenEmrTag} / PHP {$latestPhpVersion}";
        }
        return 'Monthly Forge Report: FreeBSD / container / toolchain updates available';
    }

    /**
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $rows
     */
    private function renderComponentTable(array $rows): string
    {
        $lines = [
            '| Component | Current Forge / Repo Pin | Latest Upstream | Status |',
            '|-----------|--------------------------|-----------------|--------|',
        ];
        foreach ($rows as [$name, $current, $latest, $status]) {
            $lines[] = "| **{$name}** | {$current} | {$latest} | {$status} |";
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<string> $reasons
     */
    private function renderIssueBody(
        string $forgeRepo,
        string $latestOpenEmrTag,
        string $phpLine,
        array $reasons,
        string $reportTable,
        bool $needsBuild,
        string $marker,
    ): string {
        $lines = [
            $marker,
            '## Monthly Upstream & Toolchain Report',
            '',
            'The automated upstream check detected updates across monitored releases, OS images, containers, or build tools:',
            '',
        ];

        foreach ($reasons as $reason) {
            $lines[] = "- {$reason}";
        }

        $lines[] = '';
        $lines[] = '### Component & Container Matrix';
        $lines[] = '';
        $lines[] = rtrim($reportTable);

        if ($needsBuild) {
            $workflowUrl = "https://github.com/{$forgeRepo}/actions/workflows/build-and-release.yml";
            $lines = array_merge($lines, [
                '',
                '### How to Build & Publish All Platforms',
                '',
                "Run the parallel workflow manually from the [GitHub Actions tab]({$workflowUrl}) or via GitHub CLI:",
                '',
                '```bash',
                "gh workflow run build-and-release.yml --repo {$forgeRepo} \\",
                "  -f openemr_version={$latestOpenEmrTag} \\",
                "  -f php_version={$phpLine}",
                '```',
            ]);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function upsertTrackingIssue(
        string $forgeRepo,
        string $title,
        string $body,
        string $marker,
    ): array {
        $this->ensureLabelExists($forgeRepo);

        $openIssues = $this->fetchJsonList(
            "{$this->githubApiBase}/repos/{$forgeRepo}/issues?state=open&labels=" . rawurlencode(self::ISSUE_LABEL) . '&per_page=50',
        );

        foreach ($openIssues as $issue) {
            $issueBody = is_string($issue['body'] ?? null) ? $issue['body'] : '';
            $issueUrl = is_string($issue['html_url'] ?? null) ? $issue['html_url'] : '';
            $issueNumber = $issue['number'] ?? null;

            if (!is_int($issueNumber) || !str_contains($issueBody, self::MARKER_PREFIX)) {
                continue;
            }

            if (str_contains($issueBody, $marker)) {
                return ['already_open', $issueUrl];
            }

            $patchResponse = $this->httpClient->request(
                'PATCH',
                "{$this->githubApiBase}/repos/{$forgeRepo}/issues/{$issueNumber}",
                [],
                (string) json_encode(['title' => $title, 'body' => $body], JSON_THROW_ON_ERROR),
            );
            if ($patchResponse->statusCode < 200 || $patchResponse->statusCode >= 300) {
                throw new RuntimeException(
                    "Failed updating tracking issue #{$issueNumber} (HTTP {$patchResponse->statusCode})",
                );
            }

            $this->httpClient->request(
                'POST',
                "{$this->githubApiBase}/repos/{$forgeRepo}/issues/{$issueNumber}/comments",
                [],
                (string) json_encode(
                    ['body' => "Updated monthly report for newer upstream changes: **{$title}**."],
                    JSON_THROW_ON_ERROR,
                ),
            );

            return ['updated', $issueUrl];
        }

        $createResponse = $this->httpClient->request(
            'POST',
            "{$this->githubApiBase}/repos/{$forgeRepo}/issues",
            [],
            (string) json_encode(
                [
                    'title' => $title,
                    'body' => $body,
                    'labels' => [self::ISSUE_LABEL],
                ],
                JSON_THROW_ON_ERROR,
            ),
        );

        if ($createResponse->statusCode < 200 || $createResponse->statusCode >= 300) {
            throw new RuntimeException(
                "Failed creating tracking issue on {$forgeRepo} (HTTP {$createResponse->statusCode})",
            );
        }

        $created = json_decode($createResponse->body, true, 512, JSON_THROW_ON_ERROR);
        $createdUrl = is_array($created) && is_string($created['html_url'] ?? null)
            ? $created['html_url']
            : '';

        return ['created', $createdUrl];
    }

    private function ensureLabelExists(string $forgeRepo): void
    {
        $response = $this->httpClient->request(
            'POST',
            "{$this->githubApiBase}/repos/{$forgeRepo}/labels",
            [],
            (string) json_encode(
                [
                    'name' => self::ISSUE_LABEL,
                    'color' => '0e8a16',
                    'description' => 'Automated upstream OpenEMR, PHP, FreeBSD, container, or toolchain update notification',
                ],
                JSON_THROW_ON_ERROR,
            ),
        );

        if ($response->statusCode !== 422 && ($response->statusCode < 200 || $response->statusCode >= 300)) {
            throw new RuntimeException(
                "Failed ensuring label '" . self::ISSUE_LABEL . "' exists (HTTP {$response->statusCode})",
            );
        }
    }

    private function openEmrTagHasTests(string $openEmrRepo, string $tag): bool
    {
        $url = "{$this->githubApiBase}/repos/{$openEmrRepo}/contents/tests?ref=" . rawurlencode($tag);
        $response = $this->httpClient->request('GET', $url);
        return $response->statusCode === 200;
    }

    private function fetchText(string $url): string
    {
        $response = $this->httpClient->request('GET', $url, ['Accept' => 'text/plain, text/html, */*']);
        if ($response->statusCode < 200 || $response->statusCode >= 300) {
            throw new RuntimeException("GET {$url} failed with HTTP {$response->statusCode}");
        }

        return $response->body;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchJsonList(string $url): array
    {
        $response = $this->httpClient->request('GET', $url);
        if ($response->statusCode < 200 || $response->statusCode >= 300) {
            throw new RuntimeException("GET {$url} failed with HTTP {$response->statusCode}");
        }

        $decoded = json_decode($response->body, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new InvalidArgumentException("Expected JSON array from {$url}");
        }

        /** @var list<array<string, mixed>> $decoded */
        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchJsonObject(string $url): array
    {
        $response = $this->httpClient->request('GET', $url);
        if ($response->statusCode < 200 || $response->statusCode >= 300) {
            throw new RuntimeException("GET {$url} failed with HTTP {$response->statusCode}");
        }

        $decoded = json_decode($response->body, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException("Expected JSON object from {$url}");
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
