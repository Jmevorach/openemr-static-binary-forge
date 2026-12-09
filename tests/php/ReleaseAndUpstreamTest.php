<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge\Tests;

use InvalidArgumentException;
use OpenEMR\StaticBinaryForge\HttpClientInterface;
use OpenEMR\StaticBinaryForge\HttpResponse;
use OpenEMR\StaticBinaryForge\PharExtractor;
use OpenEMR\StaticBinaryForge\ProcessResult;
use OpenEMR\StaticBinaryForge\ProcessRunnerInterface;
use OpenEMR\StaticBinaryForge\ReleaseNaming;
use OpenEMR\StaticBinaryForge\ReleaseNotesRenderer;
use OpenEMR\StaticBinaryForge\ReleasePublisher;
use OpenEMR\StaticBinaryForge\RepoPinInventory;
use OpenEMR\StaticBinaryForge\UpstreamVersionChecker;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ReleaseAndUpstreamTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/forge-release-test-' . uniqid('', true);
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        PharExtractor::removeDirectory($this->tempDir);
    }

    public function testReleaseNamingAndNotesMatchUpstreamOpenEmrContract(): void
    {
        $this->assertSame('v8_6_0', ReleaseNaming::normalizeOpenEmrTag('8_6_0'));
        $this->assertSame('8_6_0', ReleaseNaming::openEmrVersionWithoutV('v8_6_0'));
        $this->assertSame('8.6.0', ReleaseNaming::dottedOpenEmrVersion('v8_6_0'));
        $this->assertSame('8.5', ReleaseNaming::phpMajorMinor('8.5.13'));
        $this->assertSame('php85', ReleaseNaming::phpSelector('8.5'));
        $this->assertSame('20261209', ReleaseNaming::chronologicalDate('12092026'));

        $targets = ReleaseNaming::targets('15.1');
        $this->assertCount(4, $targets);

        $this->assertSame(
            'linux_amd64-php85-openemr-v8_6_0-amd64-12092026',
            ReleaseNaming::releaseTag($targets['linux_amd64'], '8.5', 'v8_6_0', '12092026'),
        );
        $this->assertSame(
            'freebsd15.1-php85-openemr-v8_6_0-amd64-12092026',
            ReleaseNaming::releaseTag($targets['freebsd'], '8.5', 'v8_6_0', '12092026'),
        );

        $linuxAssets = ReleaseNaming::expectedAssets($targets['linux_amd64'], 'v8_6_0');
        $this->assertContains('openemr.phar', $linuxAssets);
        $this->assertContains('openemr-v8_6_0.phar', $linuxAssets);

        $freebsdAssets = ReleaseNaming::expectedAssets($targets['freebsd'], 'v8_6_0');
        $this->assertContains('openemr-v8_6_0-freebsd-amd64.tar.gz', $freebsdAssets);

        $renderer = new ReleaseNotesRenderer();
        foreach ($targets as $target) {
            $notes = $renderer->render($target, 'v8_6_0', '8.5', '8.5.13', '12092026');
            $this->assertStringContainsString('PHP Patch Version: 8.5.13', $notes);
            $this->assertStringContainsString('File contents', $notes);
        }

        foreach ([
            static fn () => ReleaseNaming::normalizeOpenEmrTag('bad'),
            static fn () => ReleaseNaming::phpMajorMinor('8'),
            static fn () => ReleaseNaming::validateReleaseDate('99999999'),
            static fn () => ReleaseNaming::validateReleaseDate('02312026'),
            static fn () => ReleaseNaming::targets('bad'),
            static fn () => ReleaseNaming::target('windows'),
        ] as $invalidCall) {
            try {
                $invalidCall();
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testReleasePublisherValidatesAndPublishesNewAndExistingReleases(): void
    {
        $bundlesDir = $this->tempDir . '/bundles';
        $this->populateFakeBundles($bundlesDir, 'v8_6_0');

        // Dry run executes zero gh commands
        $recorded = [];
        $runner = $this->makeRunner(static function (array $cmd) use (&$recorded): ProcessResult {
            $recorded[] = $cmd;
            return new ProcessResult(0, '', '');
        });

        $publisher = new ReleasePublisher($runner);
        $dryResult = $publisher->publishAll(
            $bundlesDir,
            'v8_6_0',
            '8.5',
            '8.5.13',
            '15.1',
            '12092026',
            'Jmevorach/openemr-static-binary-forge',
            true,
        );
        $this->assertCount(4, $dryResult['tags']);
        $this->assertEmpty($recorded);

        // Live run: linux_amd64 already exists (view=0 -> upload+edit), others are new (view=1 -> create)
        $liveRunner = $this->makeRunner(static function (array $cmd): ProcessResult {
            if ($cmd[1] === 'release' && $cmd[2] === 'view') {
                return str_contains($cmd[3], 'linux_amd64')
                    ? new ProcessResult(0, 'exists', '')
                    : new ProcessResult(1, '', 'not found');
            }
            return new ProcessResult(0, 'ok', '');
        });
        $liveResult = (new ReleasePublisher($liveRunner))->publishAll(
            $bundlesDir,
            'v8_6_0',
            '8.5',
            '8.5.13',
            '15.1',
            '12092026',
        );
        $this->assertStringContainsString('Live Publication', $liveResult['summaryMarkdown']);

        // Failure branches: upload failure, edit failure, create failure, missing file failure
        foreach (['upload', 'edit', 'create'] as $failStep) {
            $failRunner = $this->makeRunner(static function (array $cmd) use ($failStep): ProcessResult {
                if ($cmd[2] === 'view') {
                    return $failStep === 'create'
                        ? new ProcessResult(1, '', 'missing')
                        : new ProcessResult(0, 'exists', '');
                }
                if ($cmd[2] === $failStep) {
                    return new ProcessResult(1, '', "{$failStep} boom");
                }
                return new ProcessResult(0, '', '');
            });

            try {
                (new ReleasePublisher($failRunner))->publishAll(
                    $bundlesDir,
                    'v8_6_0',
                    '8.5',
                    '8.5.13',
                    '15.1',
                    '12092026',
                );
                $this->fail("Expected failure on {$failStep}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('boom', $e->getMessage());
            }
        }

        unlink($bundlesDir . '/mac_os/openemr-v8_6_0.phar');
        $this->expectException(RuntimeException::class);
        $publisher->publishAll($bundlesDir, 'v8_6_0', '8.5', '8.5.13', '15.1', '12092026');
    }

    public function testUpstreamVersionCheckerHandlesAllComparisonAndIssueWorkflows(): void
    {
        $linuxAmd64Assets = array_map(
            static fn (string $n): array => ['name' => $n],
            ReleaseNaming::expectedAssets(ReleaseNaming::target('linux_amd64'), 'v8_4_1'),
        );
        $linuxArm64Assets = array_map(
            static fn (string $n): array => ['name' => $n],
            ReleaseNaming::expectedAssets(ReleaseNaming::target('linux_arm64'), 'v8_4_1'),
        );

        $forgeReleasesLegacy = [
            ['draft' => true, 'tag_name' => 'linux_amd64-php85-openemr-v9_0_0-amd64-12092026', 'assets' => []],
            ['draft' => false, 'tag_name' => 'mac_os-php85-openemr-v8_4_1-arm64-10212026', 'assets' => []],
            ['draft' => false, 'tag_name' => 'linux_amd64-php84-openemr-v8_4_1-amd64-10212026', 'assets' => []],
            ['draft' => false, 'tag_name' => 'linux_arm64-php85-openemr-v8_5_0-arm64-10272026', 'assets' => $linuxArm64Assets],
            ['draft' => false, 'tag_name' => 'linux_amd64-php85-openemr-v8_4_0-amd64-09132026', 'assets' => [['name' => 'incomplete']]],
            ['draft' => false, 'tag_name' => 'linux_arm64-php85-openemr-v8_4_0-arm64-09132026', 'assets' => $linuxArm64Assets],
            ['draft' => false, 'tag_name' => 'linux_amd64-php85-openemr-v8_3_0-amd64-08232026', 'assets' => array_map(static fn (string $n): array => ['name' => $n], ReleaseNaming::expectedAssets(ReleaseNaming::target('linux_amd64'), 'v8_3_0'))],
            ['draft' => false, 'tag_name' => 'linux_arm64-php85-openemr-v8_3_0-arm64-08232026', 'assets' => array_map(static fn (string $n): array => ['name' => $n], ReleaseNaming::expectedAssets(ReleaseNaming::target('linux_arm64'), 'v8_3_0'))],
            ['draft' => false, 'tag_name' => 'linux_amd64-php85-openemr-v8_4_1-amd64-10212026', 'assets' => $linuxAmd64Assets, 'body' => 'Legacy body'],
            ['draft' => false, 'tag_name' => 'linux_arm64-php85-openemr-v8_4_1-arm64-10212026', 'assets' => $linuxArm64Assets, 'body' => 'Legacy body'],
        ];

        $openEmrReleases = [
            ['draft' => true, 'tag_name' => 'v9_0_0'],
            ['prerelease' => true, 'tag_name' => 'v8_7_0-rc1'],
            ['tag_name' => 'not-semver'],
            ['tag_name' => 'v8_6_1'], // pretend missing tests/
            ['tag_name' => 'v8_6_0'],
        ];

        $phpPayload = [
            'version' => '8.5.13',
            'date' => '19 Nov 2026',
            'tags' => ['security'],
            'supported_versions' => ['8.4', '8.5', '8.6'],
        ];

        $openIssues = [];
        $http = $this->makeHttp(static function (string $method, string $url) use (
            &$openEmrReleases,
            &$phpPayload,
            &$forgeReleasesLegacy,
            &$openIssues,
        ): HttpResponse {
            if (str_contains($url, '/repos/openemr/openemr/releases')) {
                return new HttpResponse(200, (string) json_encode($openEmrReleases));
            }
            if (str_contains($url, '/contents/tests?ref=v8_6_1')) {
                return new HttpResponse(404, '{}');
            }
            if (str_contains($url, '/contents/tests?ref=')) {
                return new HttpResponse(200, '[]');
            }
            if (str_contains($url, 'php.net')) {
                return new HttpResponse(200, (string) json_encode($phpPayload));
            }
            if (str_contains($url, '/releases?per_page=100')) {
                return new HttpResponse(200, (string) json_encode($forgeReleasesLegacy));
            }
            if ($method === 'POST' && str_ends_with($url, '/labels')) {
                return new HttpResponse(422, '{"message":"already_exists"}');
            }
            if ($method === 'GET' && str_contains($url, '/issues?state=open')) {
                return new HttpResponse(200, (string) json_encode($openIssues));
            }
            if ($method === 'POST' && str_ends_with($url, '/issues')) {
                return new HttpResponse(201, '{"html_url":"https://github.com/o/r/issues/10"}');
            }
            if ($method === 'PATCH' && str_contains($url, '/issues/')) {
                return new HttpResponse(200, '{"html_url":"https://github.com/o/r/issues/9"}');
            }
            return new HttpResponse(201, '{}');
        });

        $checker = new UpstreamVersionChecker($http);

        // Explicit tag & exact PHP patch resolution
        $this->assertSame('v8_6_0', $checker->resolveOpenEmrTag('v8_6_0'));
        $exactPhp = $checker->resolvePhpRelease('8.5.12');
        $this->assertSame('8.5.12', $exactPhp['version']);

        // 1. Dry-run when legacy release needs OpenEMR, PHP patch, and PHP series update
        $dry = $checker->checkAndNotify('o/r', 'openemr/openemr', '8.5', true);
        $this->assertTrue($dry['needsBuild']);
        $this->assertSame('dry_run', $dry['action']);
        $this->assertCount(3, $dry['reasons']);

        // 2. Live run creates new issue
        $created = $checker->checkAndNotify('o/r', 'openemr/openemr', '8.5', false);
        $this->assertSame('created', $created['action']);
        $this->assertSame('https://github.com/o/r/issues/10', $created['issueUrl']);

        // 3. Deduplication: open issue with exact marker -> already_open
        $exactMarker = UpstreamVersionChecker::buildMarkerFromParts([
            'openemr=v8_6_0',
            'php=8.5.13',
            'phpline=8.6',
        ]);
        $openIssues = [
            ['number' => 5, 'body' => 'unrelated issue', 'html_url' => 'https://github.com/o/r/issues/5'],
            ['number' => 10, 'body' => $exactMarker . "\nBody", 'html_url' => 'https://github.com/o/r/issues/10'],
        ];
        $dup = $checker->checkAndNotify('o/r', 'openemr/openemr', '8.5', false);
        $this->assertSame('already_open', $dup['action']);

        // 4. Stale tracking issue gets updated + commented
        $openIssues = [
            ['number' => 9, 'body' => UpstreamVersionChecker::buildMarker('v8_5_0', '8.5.12'), 'html_url' => 'https://github.com/o/r/issues/9'],
        ];
        $updated = $checker->checkAndNotify('o/r', 'openemr/openemr', '8.5', false);
        $this->assertSame('updated', $updated['action']);

        // 5. Explicit PHP Patch Version in forge release body: test older PHP patch & up_to_date
        $phpPayload['supported_versions'] = ['8.4', '8.5'];
        $v860Amd = array_map(static fn (string $n): array => ['name' => $n], ReleaseNaming::expectedAssets(ReleaseNaming::target('linux_amd64'), 'v8_6_0'));
        $v860Arm = array_map(static fn (string $n): array => ['name' => $n], ReleaseNaming::expectedAssets(ReleaseNaming::target('linux_arm64'), 'v8_6_0'));
        $forgeReleasesLegacy = [
            ['draft' => false, 'tag_name' => 'linux_amd64-php85-openemr-v8_6_0-amd64-12012026', 'assets' => $v860Amd, 'body' => "PHP Patch Version: 8.5.12\n"],
            ['draft' => false, 'tag_name' => 'linux_arm64-php85-openemr-v8_6_0-arm64-12012026', 'assets' => $v860Arm, 'body' => "PHP Patch Version: 8.5.12\n"],
        ];
        $phpOnly = $checker->checkAndNotify('o/r', 'openemr/openemr', '8.5', true);
        $this->assertTrue($phpOnly['needsBuild']);
        $this->assertCount(1, $phpOnly['reasons']);

        $forgeReleasesLegacy[0]['body'] = "PHP Patch Version: 8.5.13\n";
        $forgeReleasesLegacy[1]['body'] = "PHP Patch Version: 8.5.13\n";
        $upToDate = $checker->checkAndNotify('o/r', 'openemr/openemr', '8.5', false);
        $this->assertFalse($upToDate['needsBuild']);
        $this->assertSame('up_to_date', $upToDate['action']);

        // 6. Empty forge releases & missing html_url in POST /issues -> needsBuild true
        $forgeReleasesLegacy = [];
        $openIssues = [];
        $checkerNoUrl = new UpstreamVersionChecker($this->makeHttp(static function (string $method, string $url) use ($openEmrReleases, $phpPayload): HttpResponse {
            if (str_contains($url, '/repos/openemr/openemr/releases')) {
                return new HttpResponse(200, (string) json_encode($openEmrReleases));
            }
            if (str_contains($url, '/contents/tests')) {
                return new HttpResponse(200, '[]');
            }
            if (str_contains($url, 'php.net')) {
                return new HttpResponse(200, (string) json_encode($phpPayload));
            }
            if (str_contains($url, '/releases?per_page=100') || str_contains($url, '/issues?state=open')) {
                return new HttpResponse(200, '[]');
            }
            return new HttpResponse(201, '{}');
        }));
        $emptyForge = $checkerNoUrl->checkAndNotify('o/r', 'openemr/openemr', '8.5', false);
        $this->assertTrue($emptyForge['needsBuild']);
        $this->assertSame('', $emptyForge['issueUrl']);
    }

    public function testRepoPinInventoryAndFullMonthlyToolchainReport(): void
    {
        $realRepoRoot = dirname(__DIR__, 2);
        $inventory = new RepoPinInventory();
        $realPins = $inventory->read($realRepoRoot);
        $this->assertSame('8.6', $realPins['phpLine']);
        $this->assertSame('15.1', $realPins['freebsdVersion']);
        $this->assertSame('3.0.0', $realPins['spcVersion']);
        $this->assertSame('26', $realPins['nodeMajor']);
        $this->assertSame('26.04', $realPins['ubuntuRelease']);
        $this->assertSame('trixie', $realPins['debianCodename']);
        $this->assertSame('v43', $realPins['kcovTag']);
        $this->assertSame('892c82d3ae3cbdc88d7949e0bab089f64313ed86', $realPins['imagickRef']);
        $this->assertSame('6.4.0RC3', $realPins['phpredisRef']);
        $this->assertSame('v4.7.2', $realPins['libtiffTag']);
        $this->assertArrayHasKey('actions/checkout', $realPins['githubActions']);

        // Missing file and unparseable regex error branches on RepoPinInventory
        try {
            $inventory->read($this->tempDir . '/missing-repo');
            $this->fail('Expected missing config file failure');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not found', $e->getMessage());
        }

        mkdir($this->tempDir . '/bad-repo/.github/workflows', 0755, true);
        mkdir($this->tempDir . '/bad-repo/config', 0755, true);
        mkdir($this->tempDir . '/bad-repo/linux_amd64', 0755, true);
        mkdir($this->tempDir . '/bad-repo/scripts/lib', 0755, true);
        file_put_contents($this->tempDir . '/bad-repo/.github/workflows/build-and-release.yml', 'invalid');
        file_put_contents($this->tempDir . '/bad-repo/.github/workflows/check-upstream-versions.yml', '');
        file_put_contents($this->tempDir . '/bad-repo/.github/workflows/ci.yml', '');
        file_put_contents($this->tempDir . '/bad-repo/config/Dockerfile.linux-builder', '');
        file_put_contents($this->tempDir . '/bad-repo/linux_amd64/Dockerfile', '');
        file_put_contents($this->tempDir . '/bad-repo/scripts/lib/common.sh', '');
        try {
            $inventory->read($this->tempDir . '/bad-repo');
            $this->fail('Expected parse failure');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Unable to parse', $e->getMessage());
        }

        // Test full pin & container check: case A where forge release is current, but ALL repo pins have updates
        $v860Amd = array_map(
            static fn (string $n): array => ['name' => $n],
            ReleaseNaming::expectedAssets(ReleaseNaming::target('linux_amd64'), 'v8_6_0'),
        );
        $v860Arm = array_map(
            static fn (string $n): array => ['name' => $n],
            ReleaseNaming::expectedAssets(ReleaseNaming::target('linux_arm64'), 'v8_6_0'),
        );

        $newerToolchainsHttp = $this->makeHttp(static function (string $method, string $url) use ($v860Amd, $v860Arm): HttpResponse {
            if (str_contains($url, '/repos/openemr/openemr/releases')) {
                return new HttpResponse(200, '[{"tag_name":"v8_6_0"}]');
            }
            if (str_contains($url, '/contents/tests')) {
                return new HttpResponse(200, '[]');
            }
            if (str_contains($url, 'php.net')) {
                return new HttpResponse(200, '{"version":"8.6.0","supported_versions":["8.5","8.6","8.7"]}');
            }
            if (str_contains($url, '/repos/o/r/releases')) {
                return new HttpResponse(200, (string) json_encode([
                    ['draft' => false, 'tag_name' => 'linux_amd64-php86-openemr-v8_6_0-amd64-12092026', 'assets' => $v860Amd, 'body' => "PHP Patch Version: 8.6.0\n"],
                    ['draft' => false, 'tag_name' => 'linux_arm64-php86-openemr-v8_6_0-arm64-12092026', 'assets' => $v860Arm, 'body' => "PHP Patch Version: 8.6.0\n"],
                ]));
            }
            if (str_contains($url, 'freebsd.org')) {
                return new HttpResponse(200, '<a href="15.1-RELEASE/">15.1-RELEASE</a><a href="15.2-RELEASE/">15.2-RELEASE</a>');
            }
            if (str_contains($url, 'static-php-cli/releases')) {
                return new HttpResponse(200, '[{"draft":true,"tag_name":"4.0.0"},{"prerelease":true,"tag_name":"3.2.0-rc1"},{"tag_name":"3.1.0"}]');
            }
            if (str_contains($url, 'nodejs.org')) {
                return new HttpResponse(200, '[{"version":"v29.0.0","lts":false},{"version":"bad","lts":"X"},{"version":"v28.1.0","lts":"Neon"}]');
            }
            if (str_contains($url, 'changelogs.ubuntu.com')) {
                return new HttpResponse(200, "Version: 26.04.1 LTS\nVersion: 28.04 LTS\n");
            }
            if (str_contains($url, 'deb.debian.org')) {
                return new HttpResponse(200, "Version: 14.0\nCodename: forky\n");
            }
            if (str_contains($url, 'SimonKagstrom/kcov/releases')) {
                return new HttpResponse(200, '[{"tag_name":"v44"}]');
            }
            if (str_contains($url, 'Imagick/imagick/releases')) {
                return new HttpResponse(200, '[{"tag_name":"3.8.2"}]');
            }
            if (str_contains($url, 'Imagick/imagick/commits/master')) {
                return new HttpResponse(200, '{"sha":"1111111111111111111111111111111111111111"}');
            }
            if (str_contains($url, 'phpredis/phpredis/releases')) {
                return new HttpResponse(200, '[{"prerelease":false,"tag_name":"6.4.0"}]');
            }
            if (str_contains($url, 'gitlab.com/api/v4/projects/libtiff')) {
                return new HttpResponse(200, '[{"name":"v4.7.3rc1"},{"name":"v4.7.3"}]');
            }
            return new HttpResponse(200, '[{"tag_name":"v99.0.0"}]');
        });

        $pinOnly = (new UpstreamVersionChecker($newerToolchainsHttp))->checkAndNotify(
            'o/r',
            'openemr/openemr',
            '8.6',
            true,
            $realRepoRoot,
        );
        $this->assertFalse($pinOnly['needsBuild']);
        $this->assertTrue($pinOnly['needsPinUpdate']);
        $this->assertTrue($pinOnly['needsAttention']);
        $this->assertStringContainsString('15.2', $pinOnly['reportMarkdown']);
        $this->assertStringContainsString('ubuntu:28.04', $pinOnly['reportMarkdown']);
        $this->assertStringContainsString('forky', $pinOnly['reportMarkdown']);
        $this->assertStringContainsString('3.8.2', $pinOnly['reportMarkdown']);
        $this->assertStringContainsString('v4.7.3', $pinOnly['reportMarkdown']);

        // Also cover Imagick commit-pin newer master SHA (when release is still 3.8.1) AND tag-pin mode
        $newerImagickMasterHttp = $this->makeHttp(static function (string $method, string $url) use ($newerToolchainsHttp): HttpResponse {
            if (str_contains($url, 'Imagick/imagick/releases')) {
                return new HttpResponse(200, '[{"tag_name":"3.8.1"}]');
            }
            return $newerToolchainsHttp->request($method, $url);
        });
        $masterRes = (new UpstreamVersionChecker($newerImagickMasterHttp))->checkAndNotify('o/r', 'openemr/openemr', '8.6', true, $realRepoRoot);
        $this->assertStringContainsString('master commit `1111111`', $masterRes['reportMarkdown']);

        // Tag-pinned imagickRef copy of repo config
        $tagPinnedRepo = $this->tempDir . '/tag-pinned-repo';
        mkdir($tagPinnedRepo . '/.github/workflows', 0755, true);
        mkdir($tagPinnedRepo . '/config', 0755, true);
        mkdir($tagPinnedRepo . '/linux_amd64', 0755, true);
        mkdir($tagPinnedRepo . '/scripts/lib', 0755, true);
        copy($realRepoRoot . '/.github/workflows/build-and-release.yml', $tagPinnedRepo . '/.github/workflows/build-and-release.yml');
        copy($realRepoRoot . '/.github/workflows/check-upstream-versions.yml', $tagPinnedRepo . '/.github/workflows/check-upstream-versions.yml');
        copy($realRepoRoot . '/.github/workflows/ci.yml', $tagPinnedRepo . '/.github/workflows/ci.yml');
        copy($realRepoRoot . '/config/Dockerfile.linux-builder', $tagPinnedRepo . '/config/Dockerfile.linux-builder');
        copy($realRepoRoot . '/linux_amd64/Dockerfile', $tagPinnedRepo . '/linux_amd64/Dockerfile');
        file_put_contents(
            $tagPinnedRepo . '/scripts/lib/common.sh',
            str_replace(
                '892c82d3ae3cbdc88d7949e0bab089f64313ed86',
                '3.8.1',
                (string) file_get_contents($realRepoRoot . '/scripts/lib/common.sh'),
            ),
        );
        $tagPinnedRes = (new UpstreamVersionChecker($newerToolchainsHttp))->checkAndNotify('o/r', 'openemr/openemr', '8.6', true, $tagPinnedRepo);
        $this->assertStringContainsString('repo pins `3.8.1`', $tagPinnedRes['reportMarkdown']);

        // Case B: both build AND pin updates -> combined issue title
        $bothHttp = $this->makeHttp(static function (string $method, string $url) use ($newerToolchainsHttp): HttpResponse {
            if (str_contains($url, '/repos/o/r/releases')) {
                return new HttpResponse(200, '[]');
            }
            return $newerToolchainsHttp->request($method, $url);
        });
        $both = (new UpstreamVersionChecker($bothHttp))->checkAndNotify('o/r', 'openemr/openemr', '8.6', true, $realRepoRoot);
        $this->assertTrue($both['needsBuild']);
        $this->assertTrue($both['needsPinUpdate']);

        // Debian Release file without optional Version: line falls back to 'stable'
        $noVerDebian = (new UpstreamVersionChecker(
            $this->makeHttp(static fn (): HttpResponse => new HttpResponse(200, "Codename: trixie\n")),
        ))->resolveLatestDebianStable();
        $this->assertSame('stable', $noVerDebian['version']);

        // Error branches on each new resolver
        $emptyTextChecker = new UpstreamVersionChecker(
            $this->makeHttp(static fn (): HttpResponse => new HttpResponse(200, 'nothing here')),
        );
        foreach ([
            static fn () => $emptyTextChecker->resolveLatestFreebsdRelease(),
            static fn () => $emptyTextChecker->resolveLatestUbuntuLts(),
            static fn () => $emptyTextChecker->resolveLatestDebianStable(),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected parse failure');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        $http500Checker = new UpstreamVersionChecker(
            $this->makeHttp(static fn (): HttpResponse => new HttpResponse(500, '')),
        );
        try {
            $http500Checker->resolveLatestFreebsdRelease();
            $this->fail('Expected HTTP 500 failure');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }

        $emptyJsonListChecker = new UpstreamVersionChecker(
            $this->makeHttp(static fn (): HttpResponse => new HttpResponse(200, '[]')),
        );
        foreach ([
            static fn () => $emptyJsonListChecker->resolveLatestGithubReleaseTag('a/b'),
            static fn () => $emptyJsonListChecker->resolveLatestNodeLts(),
            static fn () => $emptyJsonListChecker->resolveLatestGitlabStableTag('libtiff%2Flibtiff'),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected empty list failure');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        $badShaChecker = new UpstreamVersionChecker(
            $this->makeHttp(static fn (): HttpResponse => new HttpResponse(200, '{"sha":"not-a-sha"}')),
        );
        try {
            $badShaChecker->resolveGithubBranchHeadSha('Imagick/imagick', 'master');
            $this->fail('Expected invalid SHA failure');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testUpstreamVersionCheckerErrorBranches(): void
    {
        // Explicit tag lacking tests/
        $checkerMissingTests = new UpstreamVersionChecker(
            $this->makeHttp(static fn (): HttpResponse => new HttpResponse(404, '{}')),
        );
        try {
            $checkerMissingTests->resolveOpenEmrTag('v8_6_0');
            $this->fail('Expected missing tests/ failure');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lacks tests/', $e->getMessage());
        }

        // Empty OpenEMR releases list
        $checkerNoReleases = new UpstreamVersionChecker(
            $this->makeHttp(static fn (): HttpResponse => new HttpResponse(200, '[]')),
        );
        try {
            $checkerNoReleases->resolveOpenEmrTag('latest');
            $this->fail('Expected no valid tag failure');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No valid published OpenEMR release', $e->getMessage());
        }

        // Invalid php.net version payload
        $checkerBadPhp = new UpstreamVersionChecker(
            $this->makeHttp(static fn (): HttpResponse => new HttpResponse(200, '{"version":""}')),
        );
        try {
            $checkerBadPhp->resolvePhpRelease('8.5');
            $this->fail('Expected invalid php.net version');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('valid patch version', $e->getMessage());
        }

        // Non-2xx & malformed JSON responses in list and object fetchers
        foreach ([
            [new HttpResponse(500, ''), RuntimeException::class, static fn (UpstreamVersionChecker $c) => $c->resolveOpenEmrTag('latest')],
            [new HttpResponse(200, '{"not":"a list"}'), InvalidArgumentException::class, static fn (UpstreamVersionChecker $c) => $c->resolveOpenEmrTag('latest')],
            [new HttpResponse(503, ''), RuntimeException::class, static fn (UpstreamVersionChecker $c) => $c->resolvePhpRelease('8.5')],
            [new HttpResponse(200, '[1,2,3]'), InvalidArgumentException::class, static fn (UpstreamVersionChecker $c) => $c->resolvePhpRelease('8.5')],
        ] as [$resp, $expectedEx, $call]) {
            $c = new UpstreamVersionChecker($this->makeHttp(static fn (): HttpResponse => $resp));
            try {
                $call($c);
                $this->fail("Expected {$expectedEx}");
            } catch (\Throwable $e) {
                $this->assertInstanceOf($expectedEx, $e);
            }
        }

        // Label creation 500, issue PATCH 500, and issue POST 500
        foreach (['label', 'patch', 'create'] as $failStage) {
            $http = $this->makeHttp(static function (string $method, string $url) use ($failStage): HttpResponse {
                if (str_contains($url, '/repos/openemr/openemr/releases')) {
                    return new HttpResponse(200, '[{"tag_name":"v8_6_0"}]');
                }
                if (str_contains($url, '/contents/tests')) {
                    return new HttpResponse(200, '[]');
                }
                if (str_contains($url, 'php.net')) {
                    return new HttpResponse(200, '{"version":"8.5.13"}');
                }
                if (str_contains($url, '/releases?per_page=100')) {
                    return new HttpResponse(200, '[]');
                }
                if ($method === 'POST' && str_ends_with($url, '/labels')) {
                    return $failStage === 'label' ? new HttpResponse(500, '') : new HttpResponse(201, '{}');
                }
                if ($method === 'GET' && str_contains($url, '/issues?state=open')) {
                    return $failStage === 'patch'
                        ? new HttpResponse(200, '[{"number":1,"body":"<!-- forge-upstream-check:openemr=v8_4_1;php=8.5.12 -->","html_url":"u"}]')
                        : new HttpResponse(200, '[]');
                }
                return new HttpResponse(500, '');
            });

            try {
                (new UpstreamVersionChecker($http))->checkAndNotify('o/r', 'openemr/openemr', '8.5', false);
                $this->fail("Expected failure at {$failStage}");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function populateFakeBundles(string $root, string $openEmrTag): void
    {
        foreach (ReleaseNaming::targets('15.1') as $target) {
            $dir = $root . '/' . $target->id;
            mkdir($dir, 0755, true);
            foreach (ReleaseNaming::expectedAssets($target, $openEmrTag) as $asset) {
                file_put_contents($dir . '/' . $asset, 'binary-payload');
            }
        }
    }

    private function makeRunner(callable $handler): ProcessRunnerInterface
    {
        return new class ($handler) implements ProcessRunnerInterface {
            /** @var callable */
            private $handler;

            public function __construct(callable $handler)
            {
                $this->handler = $handler;
            }

            public function run(array $command, ?string $cwd = null, ?array $env = null): ProcessResult
            {
                return ($this->handler)($command, $cwd, $env);
            }
        };
    }

    private function makeHttp(callable $handler): HttpClientInterface
    {
        return new class ($handler) implements HttpClientInterface {
            /** @var callable */
            private $handler;

            public function __construct(callable $handler)
            {
                $this->handler = $handler;
            }

            public function request(string $method, string $url, array $headers = [], ?string $jsonBody = null): HttpResponse
            {
                return ($this->handler)($method, $url, $headers, $jsonBody);
            }
        };
    }
}
