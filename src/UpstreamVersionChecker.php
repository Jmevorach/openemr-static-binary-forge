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
     *   action: string,
     *   issueUrl: ?string,
     *   latestOpenEmrTag: string,
     *   latestPhpVersion: string,
     *   currentOpenEmrTag: ?string,
     *   currentPhpVersion: ?string,
     *   reasons: list<string>
     * }
     */
    public function checkAndNotify(
        string $forgeRepo = ReleaseNotesRenderer::DEFAULT_REPO,
        string $openEmrRepo = 'openemr/openemr',
        string $phpLine = '8.6',
        bool $dryRun = false,
    ): array {
        $latestOpenEmrTag = $this->resolveOpenEmrTag('latest', $openEmrRepo);
        $latestPhp = $this->resolvePhpRelease($phpLine);
        $forgeState = $this->findLatestPublishedForgeState($forgeRepo, $latestPhp['line']);

        $reasons = [];
        if ($forgeState === null) {
            $reasons[] = "No complete published forge release exists yet for PHP {$latestPhp['line']}.";
        } else {
            if (
                version_compare(
                    ReleaseNaming::dottedOpenEmrVersion($latestOpenEmrTag),
                    ReleaseNaming::dottedOpenEmrVersion($forgeState['openemrTag']),
                    '>',
                )
            ) {
                $reasons[] = "New OpenEMR release available: `{$latestOpenEmrTag}` (latest forge release is `{$forgeState['openemrTag']}`).";
            }

            if ($forgeState['phpPatchVersion'] !== null) {
                if (version_compare($latestPhp['version'], $forgeState['phpPatchVersion'], '>')) {
                    $secSuffix = $latestPhp['isSecurity'] ? ' (security release)' : '';
                    $reasons[] = "New PHP patch version available: `{$latestPhp['version']}`{$secSuffix} (latest forge release built `{$forgeState['phpPatchVersion']}`).";
                }
            } elseif (
                $latestPhp['releaseDateYmd'] !== null
                && $latestPhp['releaseDateYmd'] > $forgeState['chronologicalDate']
            ) {
                $secSuffix = $latestPhp['isSecurity'] ? ' (security release)' : '';
                $reasons[] = "New PHP patch version `{$latestPhp['version']}`{$secSuffix} was released after the latest forge build date (`{$forgeState['releaseDate']}`).";
            }
        }

        if ($reasons === []) {
            return [
                'needsBuild' => false,
                'action' => 'up_to_date',
                'issueUrl' => null,
                'latestOpenEmrTag' => $latestOpenEmrTag,
                'latestPhpVersion' => $latestPhp['version'],
                'currentOpenEmrTag' => $forgeState['openemrTag'],
                'currentPhpVersion' => $forgeState['phpPatchVersion'],
                'reasons' => [],
            ];
        }

        $marker = self::buildMarker($latestOpenEmrTag, $latestPhp['version']);
        $title = "New upstream release available: OpenEMR {$latestOpenEmrTag} / PHP {$latestPhp['version']}";
        $body = $this->renderIssueBody(
            $forgeRepo,
            $latestOpenEmrTag,
            $latestPhp,
            $forgeState,
            $reasons,
            $marker,
        );

        if ($dryRun) {
            return [
                'needsBuild' => true,
                'action' => 'dry_run',
                'issueUrl' => null,
                'latestOpenEmrTag' => $latestOpenEmrTag,
                'latestPhpVersion' => $latestPhp['version'],
                'currentOpenEmrTag' => $forgeState['openemrTag'] ?? null,
                'currentPhpVersion' => $forgeState['phpPatchVersion'] ?? null,
                'reasons' => $reasons,
            ];
        }

        [$action, $issueUrl] = $this->upsertTrackingIssue($forgeRepo, $title, $body, $marker);

        return [
            'needsBuild' => true,
            'action' => $action,
            'issueUrl' => $issueUrl,
            'latestOpenEmrTag' => $latestOpenEmrTag,
            'latestPhpVersion' => $latestPhp['version'],
            'currentOpenEmrTag' => $forgeState['openemrTag'] ?? null,
            'currentPhpVersion' => $forgeState['phpPatchVersion'] ?? null,
            'reasons' => $reasons,
        ];
    }

    public static function buildMarker(string $openEmrTag, string $phpPatchVersion): string
    {
        return self::MARKER_PREFIX . "openemr={$openEmrTag};php={$phpPatchVersion} -->";
    }

    /**
     * @param array{
     *   line: string,
     *   version: string,
     *   releaseDateYmd: ?string,
     *   isSecurity: bool,
     *   newestSupportedLine: ?string
     * } $latestPhp
     * @param array{
     *   openemrTag: string,
     *   releaseDate: string,
     *   chronologicalDate: string,
     *   phpPatchVersion: ?string
     * }|null $forgeState
     * @param list<string> $reasons
     */
    private function renderIssueBody(
        string $forgeRepo,
        string $latestOpenEmrTag,
        array $latestPhp,
        ?array $forgeState,
        array $reasons,
        string $marker,
    ): string {
        $currentSummary = $forgeState === null
            ? 'None found'
            : sprintf(
                '`%s` (date `%s`, PHP `%s`)',
                $forgeState['openemrTag'],
                $forgeState['releaseDate'],
                $forgeState['phpPatchVersion'] ?? "{$latestPhp['line']}.x",
            );

        $lines = [
            $marker,
            '## Upstream Version Update Detected',
            '',
            'The monthly upstream version check detected newer upstream releases ready for static binary builds:',
            '',
        ];

        foreach ($reasons as $reason) {
            $lines[] = "- {$reason}";
        }

        if ($latestPhp['newestSupportedLine'] !== null) {
            $lines[] = "- *Note*: PHP `{$latestPhp['newestSupportedLine']}` is also available upstream (this forge currently tracks PHP `{$latestPhp['line']}` to match `openemr/openemr` `docker/binary`).";
        }

        $workflowUrl = "https://github.com/{$forgeRepo}/actions/workflows/build-and-release.yml";
        $lines = array_merge($lines, [
            '',
            '### Version Summary',
            '',
            "- **Latest Upstream OpenEMR**: `{$latestOpenEmrTag}`",
            "- **Latest Upstream PHP ({$latestPhp['line']} line)**: `{$latestPhp['version']}`" . ($latestPhp['isSecurity'] ? ' (**security release**)' : ''),
            "- **Latest Published Forge Build**: {$currentSummary}",
            '',
            '### How to Build & Publish All Platforms',
            '',
            "Run the parallel workflow manually from the [GitHub Actions tab]({$workflowUrl}) or via GitHub CLI:",
            '',
            '```bash',
            "gh workflow run build-and-release.yml --repo {$forgeRepo} \\",
            "  -f openemr_version={$latestOpenEmrTag} \\",
            "  -f php_version={$latestPhp['line']}",
            '```',
        ]);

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
                    ['body' => "Updated issue for newer upstream target: **{$title}**."],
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
                    'description' => 'Automated upstream OpenEMR or PHP version update notification',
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
