<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

final class CliApplication
{
    /** @var resource */
    private $stdout;

    /** @var resource */
    private $stderr;

    /**
     * @param resource|null $stdout
     * @param resource|null $stderr
     */
    public function __construct(
        private readonly HttpClientInterface $httpClient = new StreamHttpClient(),
        private readonly ProcessRunnerInterface $processRunner = new ProcOpenRunner(),
        $stdout = null,
        $stderr = null,
    ) {
        $this->stdout = $stdout ?? STDOUT;
        $this->stderr = $stderr ?? STDERR;
    }

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        $args = array_values($argv);
        array_shift($args);

        $command = $args[0] ?? 'help';

        try {
            $options = self::parseOptions(array_slice($args, 1));
            return match ($command) {
                'help', '--help', '-h' => $this->handleHelp(),
                'build-phar' => $this->handleBuildPhar($options),
                'verify-phar' => $this->handleVerifyPhar($options),
                'extract-phar' => $this->handleExtractPhar($options),
                'resolve-versions' => $this->handleResolveVersions($options),
                'render-release-notes' => $this->handleRenderReleaseNotes($options),
                'publish-releases' => $this->handlePublishReleases($options),
                'update-readme-links' => $this->handleUpdateReadmeLinks($options),
                'check-upstream-updates' => $this->handleCheckUpstreamUpdates($options),
                'assert-coverage' => $this->handleAssertCoverage($options),
                default => throw new InvalidArgumentException("Unknown forge command: {$command}"),
            };
        } catch (Throwable $e) {
            fwrite($this->stderr, "ERROR: {$e->getMessage()}\n");
            return 1;
        }
    }

    /**
     * @param list<string> $tokens
     * @return array<string, string|bool>
     */
    public static function parseOptions(array $tokens): array
    {
        $parsed = [];
        $count = count($tokens);
        $i = 0;

        while ($i < $count) {
            $token = $tokens[$i];
            if (!str_starts_with($token, '--')) {
                throw new InvalidArgumentException("Unexpected positional argument: {$token}");
            }

            $withoutDashes = substr($token, 2);
            $eqPos = strpos($withoutDashes, '=');
            if ($eqPos !== false) {
                $key = substr($withoutDashes, 0, $eqPos);
                $val = substr($withoutDashes, $eqPos + 1);
                $parsed[$key] = $val;
                $i++;
                continue;
            }

            $next = $tokens[$i + 1] ?? null;
            if ($next !== null && !str_starts_with($next, '--')) {
                $parsed[$withoutDashes] = $next;
                $i += 2;
                continue;
            }

            $parsed[$withoutDashes] = true;
            $i++;
        }

        return $parsed;
    }

    private function handleHelp(): int
    {
        $help = <<<'HELP'
OpenEMR Static Binary Forge CLI

Commands:
  build-phar               --source <dir> --output <file.phar> [--tag <vX_Y_Z>] [--skip-openemr-checks]
  verify-phar              --phar <file.phar> [--tag <vX_Y_Z>]
  extract-phar             --phar <file.phar> --output <dir> [--keep-existing]
  resolve-versions         [--openemr <tag|latest>] [--php <ver>] [--freebsd <ver>] [--date <MMDDYYYY>] [--openemr-repo <repo>] [--github-output <file>]
  render-release-notes     --target <id> --openemr <vX_Y_Z> --php-line <8.6> --php-patch <8.6.Z> [--freebsd <15.1>] --date <MMDDYYYY> [--repo <owner/repo>]
  publish-releases         --artifacts-dir <dir> --openemr <vX_Y_Z> --php-line <8.6> --php-patch <8.6.Z> [--freebsd <15.1>] --date <MMDDYYYY> [--repo <owner/repo>] [--dry-run] [--summary-file <path>]
  update-readme-links      --repo-root <dir> --openemr <vX_Y_Z> --php-line <8.6> --php-patch <8.6.Z> [--freebsd <15.1>] --date <MMDDYYYY> [--repo <owner/repo>]
  check-upstream-updates   [--php-line <8.6>] [--repo <owner/repo>] [--openemr-repo <owner/repo>] [--repo-root <dir>] [--summary-file <path>] [--dry-run] [--github-output <file>]
  assert-coverage          --repo-root <dir> --php-clover <xml> --bash-cobertura <xml>
HELP;
        fwrite($this->stdout, $help . "\n");
        return 0;
    }

    /**
     * @param array<string, string|bool> $options
     */
    private function handleBuildPhar(array $options): int
    {
        $source = self::requireString($options, 'source');
        $output = self::requireString($options, 'output');
        $tag = self::optionalString($options, 'tag');
        $skipChecks = ($options['skip-openemr-checks'] ?? false) === true;

        $count = (new PharBuilder())->build($source, $output, $tag, !$skipChecks);
        fwrite($this->stdout, "PHAR created: {$output} ({$count} files)\n");
        return 0;
    }

    /**
     * @param array<string, string|bool> $options
     */
    private function handleVerifyPhar(array $options): int
    {
        $pharPath = self::requireString($options, 'phar');
        $tag = self::optionalString($options, 'tag');

        $info = (new PharBuilder())->verify($pharPath, $tag);
        fwrite($this->stdout, "PHAR verified: OpenEMR {$info['tag']} ({$info['fileCount']} files)\n");
        return 0;
    }

    /**
     * @param array<string, string|bool> $options
     */
    private function handleExtractPhar(array $options): int
    {
        $pharPath = self::requireString($options, 'phar');
        $outputDir = self::requireString($options, 'output');
        $keepExisting = ($options['keep-existing'] ?? false) === true;

        $count = (new PharExtractor())->extract($pharPath, $outputDir, !$keepExisting);
        fwrite($this->stdout, "Extracted {$count} files to {$outputDir}\n");
        return 0;
    }

    /**
     * @param array<string, string|bool> $options
     */
    private function handleResolveVersions(array $options): int
    {
        $openEmrInput = self::optionalString($options, 'openemr') ?? 'latest';
        $phpInput = self::optionalString($options, 'php') ?? '8.6';
        $freebsdInput = self::optionalString($options, 'freebsd') ?? '15.1';
        $openEmrRepo = self::optionalString($options, 'openemr-repo') ?? 'openemr/openemr';
        $dateInput = self::optionalString($options, 'date');
        $releaseDate = ($dateInput !== null && $dateInput !== '')
            ? ReleaseNaming::validateReleaseDate($dateInput)
            : (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('mdY');

        $checker = new UpstreamVersionChecker($this->httpClient);
        $openEmrTag = $checker->resolveOpenEmrTag($openEmrInput, $openEmrRepo);
        $phpInfo = $checker->resolvePhpRelease($phpInput);
        ReleaseNaming::targets($freebsdInput);

        $resolved = [
            'openemr_tag' => $openEmrTag,
            'openemr_version_no_v' => ReleaseNaming::openEmrVersionWithoutV($openEmrTag),
            'php_line' => $phpInfo['line'],
            'php_patch_version' => $phpInfo['version'],
            'php_selector' => ReleaseNaming::phpSelector($phpInfo['line']),
            'freebsd_version' => $freebsdInput,
            'release_date' => $releaseDate,
        ];

        $ghOutput = self::optionalString($options, 'github-output');
        if ($ghOutput !== null && $ghOutput !== '') {
            $lines = [];
            foreach ($resolved as $k => $v) {
                $lines[] = "{$k}={$v}";
            }
            file_put_contents($ghOutput, implode("\n", $lines) . "\n", FILE_APPEND);
        }

        fwrite($this->stdout, json_encode($resolved, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        return 0;
    }

    /**
     * @param array<string, string|bool> $options
     */
    private function handleRenderReleaseNotes(array $options): int
    {
        $targetId = self::requireString($options, 'target');
        $openEmrTag = self::requireString($options, 'openemr');
        $phpLine = self::requireString($options, 'php-line');
        $phpPatch = self::requireString($options, 'php-patch');
        $freebsdVersion = self::optionalString($options, 'freebsd') ?? '15.1';
        $releaseDate = self::requireString($options, 'date');
        $repo = self::optionalString($options, 'repo') ?? ReleaseNotesRenderer::DEFAULT_REPO;

        $target = ReleaseNaming::target($targetId, $freebsdVersion);
        $notes = (new ReleaseNotesRenderer())->render(
            $target,
            $openEmrTag,
            $phpLine,
            $phpPatch,
            $releaseDate,
            $repo,
        );

        fwrite($this->stdout, $notes);
        return 0;
    }

    /**
     * @param array<string, string|bool> $options
     */
    private function handlePublishReleases(array $options): int
    {
        $artifactsDir = self::requireString($options, 'artifacts-dir');
        $openEmrTag = self::requireString($options, 'openemr');
        $phpLine = self::requireString($options, 'php-line');
        $phpPatch = self::requireString($options, 'php-patch');
        $freebsdVersion = self::optionalString($options, 'freebsd') ?? '15.1';
        $releaseDate = self::requireString($options, 'date');
        $repo = self::optionalString($options, 'repo') ?? ReleaseNotesRenderer::DEFAULT_REPO;
        $dryRun = ($options['dry-run'] ?? false) === true;

        $publisher = new ReleasePublisher($this->processRunner);
        $result = $publisher->publishAll(
            $artifactsDir,
            $openEmrTag,
            $phpLine,
            $phpPatch,
            $freebsdVersion,
            $releaseDate,
            $repo,
            $dryRun,
        );

        $summaryFile = self::optionalString($options, 'summary-file');
        if ($summaryFile !== null && $summaryFile !== '') {
            file_put_contents($summaryFile, $result['summaryMarkdown'], FILE_APPEND);
        }

        fwrite($this->stdout, $result['summaryMarkdown']);
        return 0;
    }

    /**
     * @param array<string, string|bool> $options
     */
    private function handleUpdateReadmeLinks(array $options): int
    {
        $repoRoot = self::requireString($options, 'repo-root');
        $openEmrTag = self::requireString($options, 'openemr');
        $phpLine = self::requireString($options, 'php-line');
        $phpPatch = self::requireString($options, 'php-patch');
        $freebsdVersion = self::optionalString($options, 'freebsd') ?? '15.1';
        $releaseDate = self::requireString($options, 'date');
        $repo = self::optionalString($options, 'repo') ?? ReleaseNotesRenderer::DEFAULT_REPO;

        $modified = (new ReadmeUpdater())->updateAll(
            $repoRoot,
            $openEmrTag,
            $phpLine,
            $phpPatch,
            $freebsdVersion,
            $releaseDate,
            $repo,
        );

        fwrite(
            $this->stdout,
            json_encode(['modified' => $modified], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n",
        );
        return 0;
    }

    /**
     * @param array<string, string|bool> $options
     */
    private function handleCheckUpstreamUpdates(array $options): int
    {
        $phpLine = self::optionalString($options, 'php-line') ?? '8.6';
        $forgeRepo = self::optionalString($options, 'repo') ?? ReleaseNotesRenderer::DEFAULT_REPO;
        $openEmrRepo = self::optionalString($options, 'openemr-repo') ?? 'openemr/openemr';
        $repoRoot = self::optionalString($options, 'repo-root');
        $dryRun = ($options['dry-run'] ?? false) === true;

        $checker = new UpstreamVersionChecker($this->httpClient);
        $outcome = $checker->checkAndNotify($forgeRepo, $openEmrRepo, $phpLine, $dryRun, $repoRoot);

        $summaryFile = self::optionalString($options, 'summary-file');
        if ($summaryFile !== null && $summaryFile !== '') {
            file_put_contents($summaryFile, $outcome['reportMarkdown'], FILE_APPEND);
        }

        $ghOutput = self::optionalString($options, 'github-output');
        if ($ghOutput !== null && $ghOutput !== '') {
            $lines = [
                'needs_build=' . ($outcome['needsBuild'] ? 'true' : 'false'),
                'needs_pin_update=' . ($outcome['needsPinUpdate'] ? 'true' : 'false'),
                'needs_attention=' . ($outcome['needsAttention'] ? 'true' : 'false'),
                "action={$outcome['action']}",
                "latest_openemr_tag={$outcome['latestOpenEmrTag']}",
                "latest_php_version={$outcome['latestPhpVersion']}",
                'issue_url=' . ($outcome['issueUrl'] ?? ''),
            ];
            file_put_contents($ghOutput, implode("\n", $lines) . "\n", FILE_APPEND);
        }

        fwrite($this->stdout, json_encode($outcome, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        return 0;
    }

    /**
     * @param array<string, string|bool> $options
     */
    private function handleAssertCoverage(array $options): int
    {
        $repoRoot = self::requireString($options, 'repo-root');
        $phpClover = self::requireString($options, 'php-clover');
        $bashCobertura = self::requireString($options, 'bash-cobertura');

        $expectedPhp = self::discoverTrackedFiles($repoRoot, '.php');
        $expectedBash = self::discoverTrackedFiles($repoRoot, '.sh');

        $report = (new CoverageGate())->verify(
            $repoRoot,
            $phpClover,
            $bashCobertura,
            $expectedPhp,
            $expectedBash,
        );

        fwrite(
            $this->stdout,
            sprintf(
                "Coverage summary: PHP %d/%d lines (100%% required), Bash %d/%d lines (100%% required)\n",
                $report['phpCoveredLines'],
                $report['phpTotalLines'],
                $report['bashCoveredLines'],
                $report['bashTotalLines'],
            ),
        );

        if ($report['failures'] !== []) {
            foreach ($report['failures'] as $failure) {
                fwrite($this->stderr, "COVERAGE FAILURE: {$failure}\n");
            }
            return 1;
        }

        fwrite($this->stdout, "100.0% PHP and Bash coverage verified.\n");
        return 0;
    }

    /**
     * @return list<string>
     */
    public static function discoverTrackedFiles(string $repoRoot, string $extension): array
    {
        $normalizedRoot = rtrim((string) (realpath($repoRoot) ?: $repoRoot), '/');
        if (is_dir($normalizedRoot . '/.git') || is_file($normalizedRoot . '/.git')) {
            $gitResult = (new ProcOpenRunner())->run(['git', '-C', $normalizedRoot, 'ls-files']);
            if ($gitResult->isSuccess()) {
                $results = [];
                foreach (explode("\n", trim($gitResult->stdout)) as $line) {
                    if (
                        $line !== ''
                        && str_ends_with($line, $extension)
                        && !str_starts_with($line, 'tests/')
                        && !str_starts_with($line, 'vendor/')
                        && !str_starts_with($line, 'build/')
                    ) {
                        $results[] = $line;
                    }
                }
                sort($results);
                return $results;
            }
        }

        $excludedTopDirs = [
            'tests' => true,
            'vendor' => true,
            'build' => true,
            '.git' => true,
        ];

        $results = [];
        $dirIterator = new \RecursiveDirectoryIterator(
            $normalizedRoot,
            \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS,
        );
        $filter = new \RecursiveCallbackFilterIterator(
            $dirIterator,
            static function ($current) use ($normalizedRoot, $excludedTopDirs): bool {
                $name = $current->getFilename();
                if (str_starts_with($name, '.spc-workdir') || $name === 'openemr-phar' || $name === 'openemr-source') {
                    return false;
                }
                if ($current->getPath() === $normalizedRoot && isset($excludedTopDirs[$name])) {
                    return false;
                }
                return true;
            },
        );
        $iterator = new \RecursiveIteratorIterator($filter);
        $prefixLen = strlen($normalizedRoot) + 1;

        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), $extension)) {
                $results[] = substr($file->getPathname(), $prefixLen);
            }
        }

        sort($results);
        return $results;
    }

    /**
     * @param array<string, string|bool> $options
     */
    private static function requireString(array $options, string $key): string
    {
        $val = $options[$key] ?? null;
        if (!is_string($val) || $val === '') {
            throw new InvalidArgumentException("Missing required option --{$key}");
        }
        return $val;
    }

    /**
     * @param array<string, string|bool> $options
     */
    private static function optionalString(array $options, string $key): ?string
    {
        $val = $options[$key] ?? null;
        return is_string($val) ? $val : null;
    }
}
