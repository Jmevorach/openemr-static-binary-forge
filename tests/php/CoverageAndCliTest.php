<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge\Tests;

use InvalidArgumentException;
use OpenEMR\StaticBinaryForge\CliApplication;
use OpenEMR\StaticBinaryForge\CoverageGate;
use OpenEMR\StaticBinaryForge\HttpClientInterface;
use OpenEMR\StaticBinaryForge\HttpResponse;
use OpenEMR\StaticBinaryForge\PharExtractor;
use OpenEMR\StaticBinaryForge\ProcessResult;
use OpenEMR\StaticBinaryForge\ProcessRunnerInterface;
use OpenEMR\StaticBinaryForge\ReadmeUpdater;
use OpenEMR\StaticBinaryForge\ReleaseNaming;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CoverageAndCliTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/forge-cli-test-' . uniqid('', true);
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        PharExtractor::removeDirectory($this->tempDir);
    }

    public function testCoverageGateHandlesPassFailuresInterfacesAndPathVariants(): void
    {
        $repo = $this->tempDir . '/my-repo';
        mkdir($repo . '/src', 0755, true);
        mkdir($repo . '/scripts', 0755, true);

        file_put_contents($repo . '/src/SampleInterface.php', "<?php\ninterface SampleInterface {}\n");
        file_put_contents($repo . '/src/Covered.php', "<?php\nfinal class Covered {}\n");
        file_put_contents($repo . '/src/Uncovered.php', "<?php\nfinal class Uncovered {}\n");
        file_put_contents($repo . '/scripts/ok.sh', "#!/usr/bin/env bash\necho ok\n");
        file_put_contents($repo . '/scripts/miss.sh', "#!/usr/bin/env bash\necho miss\n");

        $clover = $this->tempDir . '/clover.xml';
        file_put_contents(
            $clover,
            <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<coverage>
  <project>
    <file name=""/>
    <file name="{$repo}/src/Covered.php">
      <line num="1" type="method" count="0"/>
      <line num="3" type="stmt" count="2"/>
    </file>
    <file name="/other/container/my-repo/src/Uncovered.php">
      <line num="4" type="stmt" count="0"/>
    </file>
    <file name="orphan/path.php">
      <line num="1" type="stmt" count="1"/>
    </file>
  </project>
</coverage>
XML,
        );

        $cobertura = $this->tempDir . '/cobertura.xml';
        file_put_contents(
            $cobertura,
            <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<coverage>
  <sources>
    <source>{$repo}</source>
  </sources>
  <packages>
    <package>
      <classes>
        <class filename=""/>
        <class filename="scripts/ok.sh">
          <lines>
            <line number="2" hits="1"/>
          </lines>
        </class>
        <class filename="relative-not-in-source/miss-alt.sh">
          <lines>
            <line number="2" hits="1"/>
          </lines>
        </class>
        <class filename="scripts/miss.sh">
          <lines>
            <line number="2" hits="0"/>
          </lines>
        </class>
      </classes>
    </package>
  </packages>
</coverage>
XML,
        );

        $gate = new CoverageGate();

        // 100% pass case
        $passReport = $gate->verify(
            $repo,
            $clover,
            $cobertura,
            ['src/SampleInterface.php', 'src/Covered.php'],
            ['scripts/ok.sh'],
        );
        $this->assertSame([], $passReport['failures']);

        // Cobertura resolution when <sources> is empty (uses repoRoot fallback)
        $coberturaNoSources = $this->tempDir . '/cobertura-nosrc.xml';
        file_put_contents(
            $coberturaNoSources,
            <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<coverage>
  <packages><package><classes>
    <class filename="scripts/ok.sh"><lines><line number="2" hits="1"/></lines></class>
  </classes></package></packages>
</coverage>
XML,
        );
        $passNoSrc = $gate->verify($repo, $clover, $coberturaNoSources, ['src/Covered.php'], ['scripts/ok.sh']);
        $this->assertSame([], $passNoSrc['failures']);

        // Failure diagnostics for missing files and uncovered lines
        $failReport = $gate->verify(
            $repo,
            $clover,
            $cobertura,
            ['src/Covered.php', 'src/Uncovered.php', 'src/MissingFile.php'],
            ['scripts/ok.sh', 'scripts/miss.sh', 'scripts/not-run.sh'],
        );
        $this->assertCount(4, $failReport['failures']);

        try {
            $gate->parseClover($this->tempDir . '/no-file.xml', $repo);
            $this->fail('Expected missing XML error');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $badXml = $this->tempDir . '/bad.xml';
        file_put_contents($badXml, '<unclosed>');
        $this->expectException(RuntimeException::class);
        $gate->parseClover($badXml, $repo);
    }

    public function testCliApplicationAndBinForgeEntrypointCoverAllSubcommands(): void
    {
        $http = new class implements HttpClientInterface {
            public function request(string $method, string $url, array $headers = [], ?string $jsonBody = null): HttpResponse
            {
                if (str_contains($url, '/repos/openemr/openemr/releases')) {
                    return new HttpResponse(200, '[{"tag_name":"v8_6_0"}]');
                }
                if (str_contains($url, '/contents/tests')) {
                    return new HttpResponse(200, '[]');
                }
                if (str_contains($url, 'php.net')) {
                    return new HttpResponse(200, '{"version":"8.5.13","date":"19 Nov 2026","tags":["security"]}');
                }
                return new HttpResponse(200, '[]');
            }
        };
        $runner = new class implements ProcessRunnerInterface {
            public function run(array $command, ?string $cwd = null, ?array $env = null): ProcessResult
            {
                return new ProcessResult(0, '', '');
            }
        };

        $out = fopen('php://memory', 'wb+');
        $err = fopen('php://memory', 'wb+');
        $this->assertIsResource($out);
        $this->assertIsResource($err);

        $app = new CliApplication($http, $runner, $out, $err);

        // help
        $this->assertSame(0, $app->run(['forge.php', '--help']));

        // build-phar, verify-phar, extract-phar
        $stage = $this->tempDir . '/stage';
        mkdir($stage . '/vendor', 0755, true);
        mkdir($stage . '/oauth2', 0755, true);
        mkdir($stage . '/public/themes', 0755, true);
        mkdir($stage . '/interface/main', 0755, true);
        file_put_contents($stage . '/version.php', "<?php \$v_major='8';\$v_minor='6';\$v_patch='0';");
        file_put_contents($stage . '/vendor/autoload.php', '<?php');
        file_put_contents($stage . '/oauth2/authorize.php', '<?php');
        file_put_contents($stage . '/public/themes/style_light.css', 'body{}');
        file_put_contents($stage . '/interface/main/main_screen.php', '<?php');

        $phar = $this->tempDir . '/app.phar';
        $this->assertSame(0, $app->run(['forge.php', 'build-phar', "--source={$stage}", '--output', $phar, '--tag', 'v8_6_0']));
        $this->assertSame(0, $app->run(['forge.php', 'verify-phar', '--phar', $phar, '--tag', 'v8_6_0']));
        $this->assertSame(0, $app->run(['forge.php', 'extract-phar', '--phar', $phar, '--output', $this->tempDir . '/ext', '--keep-existing']));

        // resolve-versions (default UTC date + explicit date + github-output)
        $ghOut = $this->tempDir . '/gh-output.txt';
        $this->assertSame(0, $app->run(['forge.php', 'resolve-versions', '--github-output', $ghOut]));
        $this->assertSame(0, $app->run(['forge.php', 'resolve-versions', '--date=12092026']));
        $this->assertStringContainsString('openemr_tag=v8_6_0', (string) file_get_contents($ghOut));

        // render-release-notes
        $this->assertSame(0, $app->run([
            'forge.php',
            'render-release-notes',
            '--target',
            'linux_amd64',
            '--openemr',
            'v8_6_0',
            '--php-line',
            '8.5',
            '--php-patch',
            '8.5.13',
            '--date',
            '12092026',
        ]));

        // publish-releases (dry-run + summary-file)
        $bundles = $this->tempDir . '/bundles';
        foreach (ReleaseNaming::targets('15.1') as $t) {
            mkdir($bundles . '/' . $t->id, 0755, true);
            foreach (ReleaseNaming::expectedAssets($t, 'v8_6_0') as $a) {
                file_put_contents($bundles . '/' . $t->id . '/' . $a, 'x');
            }
        }
        $summaryFile = $this->tempDir . '/summary.md';
        $this->assertSame(0, $app->run([
            'forge.php',
            'publish-releases',
            '--artifacts-dir',
            $bundles,
            '--openemr',
            'v8_6_0',
            '--php-line',
            '8.5',
            '--php-patch',
            '8.5.13',
            '--date',
            '12092026',
            '--summary-file',
            $summaryFile,
            '--dry-run',
        ]));
        $this->assertFileExists($summaryFile);

        // update-readme-links (first run modifies, second run is idempotent; missing dir throws)
        $docRepo = $this->tempDir . '/doc-repo';
        foreach (['', '/mac_os', '/linux_amd64', '/linux_arm64', '/freebsd'] as $sub) {
            mkdir($docRepo . $sub, 0755, true);
        }
        file_put_contents(
            $docRepo . '/README.md',
            "- **macOS**: [old](https://x)\n- **Linux amd64**: [old](https://x)\n- **Linux arm64**: [old](https://x)\n- **FreeBSD**: [old](https://x)\n",
        );
        foreach (['mac_os', 'linux_amd64', 'linux_arm64', 'freebsd'] as $sub) {
            file_put_contents(
                $docRepo . "/{$sub}/README.md",
                "[releases page](https://github.com/o/r/releases/tag/old)\n**Latest Release**: [old](https://x)\n./build-freebsd.sh v8_4_1 15.0 8.5\n",
            );
        }
        $this->assertSame(0, $app->run([
            'forge.php',
            'update-readme-links',
            '--repo-root',
            $docRepo,
            '--openemr',
            'v8_6_0',
            '--php-line',
            '8.6',
            '--php-patch',
            '8.6.0',
            '--date',
            '12092026',
        ]));
        $secondModified = (new ReadmeUpdater())->updateAll($docRepo, 'v8_6_0', '8.6', '8.6.0', '15.1', '12092026');
        $this->assertSame([], $secondModified);
        $this->assertSame(1, $app->run([
            'forge.php',
            'update-readme-links',
            '--repo-root',
            $this->tempDir . '/missing-doc-repo',
            '--openemr',
            'v8_6_0',
            '--php-line',
            '8.6',
            '--php-patch',
            '8.6.0',
            '--date',
            '12092026',
        ]));

        // check-upstream-updates (dry-run + summary-file + github-output)
        $ghCheckOut = $this->tempDir . '/gh-check.txt';
        $checkSummary = $this->tempDir . '/check-summary.md';
        $this->assertSame(0, $app->run([
            'forge.php',
            'check-upstream-updates',
            '--dry-run',
            '--summary-file',
            $checkSummary,
            '--github-output',
            $ghCheckOut,
        ]));
        $this->assertStringContainsString('needs_build=true', (string) file_get_contents($ghCheckOut));
        $this->assertFileExists($checkSummary);

        // assert-coverage (non-git temp repo pass & fail + git repo discovery)
        $fakeRepo = $this->tempDir . '/non-git-repo';
        mkdir($fakeRepo . '/src', 0755, true);
        mkdir($fakeRepo . '/scripts', 0755, true);
        mkdir($fakeRepo . '/vendor', 0755, true);
        mkdir($fakeRepo . '/.spc-workdir', 0755, true);
        file_put_contents($fakeRepo . '/src/One.php', "<?php\n\$x = 1;\n");
        file_put_contents($fakeRepo . '/scripts/one.sh', "#!/usr/bin/env bash\necho 1\n");
        file_put_contents($fakeRepo . '/vendor/ignored.php', "<?php\n");
        file_put_contents($fakeRepo . '/.spc-workdir/ignored.sh', "#!/usr/bin/env bash\n");

        $cloverOk = $this->tempDir . '/c-ok.xml';
        file_put_contents(
            $cloverOk,
            "<?xml version=\"1.0\"?><coverage><file name=\"{$fakeRepo}/src/One.php\"><line num=\"2\" type=\"stmt\" count=\"1\"/></file></coverage>",
        );
        $cobOk = $this->tempDir . '/b-ok.xml';
        file_put_contents(
            $cobOk,
            "<?xml version=\"1.0\"?><coverage><sources><source>{$fakeRepo}</source></sources><class filename=\"scripts/one.sh\"><lines><line number=\"2\" hits=\"1\"/></lines></class></coverage>",
        );
        $this->assertSame(0, $app->run([
            'forge.php',
            'assert-coverage',
            '--repo-root',
            $fakeRepo,
            '--php-clover',
            $cloverOk,
            '--bash-cobertura',
            $cobOk,
        ]));

        $cobFail = $this->tempDir . '/b-fail.xml';
        file_put_contents($cobFail, '<?xml version="1.0"?><coverage/>');
        $this->assertSame(1, $app->run([
            'forge.php',
            'assert-coverage',
            '--repo-root',
            $fakeRepo,
            '--php-clover',
            $cloverOk,
            '--bash-cobertura',
            $cobFail,
        ]));

        // Git-backed discoverTrackedFiles
        $gitFiles = CliApplication::discoverTrackedFiles(dirname(__DIR__, 2), '.sh');
        $this->assertNotEmpty($gitFiles);

        // Error branches: unknown command, missing required option, unexpected positional option
        $this->assertSame(1, $app->run(['forge.php', 'unknown-cmd']));
        $this->assertSame(1, $app->run(['forge.php', 'verify-phar']));
        $this->assertSame(1, $app->run(['forge.php', 'verify-phar', 'positional-bad']));

        // bin/forge.php entrypoint closure with both GH_TOKEN unset and set
        putenv('GH_TOKEN');
        putenv('GITHUB_TOKEN=fallback-token');
        $entrypoint = require dirname(__DIR__, 2) . '/bin/forge.php';
        $this->assertIsCallable($entrypoint);
        ob_start();
        $code = $entrypoint(['bin/forge.php', '--help']);
        ob_end_clean();
        $this->assertSame(0, $code);
        putenv('GITHUB_TOKEN');
    }
}
