<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge\Tests;

use FilesystemIterator;
use InvalidArgumentException;
use OpenEMR\StaticBinaryForge\DevRouter;
use OpenEMR\StaticBinaryForge\PharBuilder;
use OpenEMR\StaticBinaryForge\PharExtractor;
use OpenEMR\StaticBinaryForge\RouterDecision;
use OpenEMR\StaticBinaryForge\TolerantDirectoryIterator;
use PHPUnit\Framework\TestCase;
use RecursiveIteratorIterator;
use RuntimeException;

final class PharAndRouterTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/forge-phar-test-' . uniqid('', true);
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $lockedDir = $this->tempDir . '/unreadable-sub';
        if (is_dir($lockedDir)) {
            @chmod($lockedDir, 0755);
        }
        PharExtractor::removeDirectory($this->tempDir);
    }

    public function testTolerantDirectoryIteratorSkipsSymlinksAndUnreadableDirs(): void
    {
        $root = $this->tempDir . '/iter';
        mkdir($root . '/readable', 0755, true);
        file_put_contents($root . '/readable/file.txt', 'ok');

        $externalDir = $this->tempDir . '/external';
        mkdir($externalDir, 0755, true);
        file_put_contents($externalDir . '/secret.txt', 'no');
        symlink($externalDir, $root . '/linked-dir');

        $locked = $this->tempDir . '/unreadable-sub';
        mkdir($locked, 0755, true);
        mkdir($root . '/locked-holder', 0755, true);
        $innerLocked = $root . '/locked-holder/noaccess';
        mkdir($innerLocked, 0755, true);
        file_put_contents($innerLocked . '/hidden.txt', 'hidden');
        chmod($innerLocked, 0000);

        try {
            $iter = new TolerantDirectoryIterator(
                $root,
                FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS,
            );
            $files = [];
            foreach (new RecursiveIteratorIterator($iter) as $item) {
                if ($item->isFile() && !is_link($item->getPathname())) {
                    $files[] = $item->getFilename();
                }
            }

            if (posix_geteuid() !== 0) {
                $this->assertSame(['file.txt'], $files);
            }
            $inner = new TolerantDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
            while ($inner->valid()) {
                if ($inner->getFilename() === 'linked-dir') {
                    $this->assertFalse($inner->hasChildren(true));
                }
                $inner->next();
            }
        } finally {
            chmod($innerLocked, 0755);
        }
    }

    public function testPharBuilderAndExtractorRoundTripOpenEmrLayout(): void
    {
        $stageDir = $this->tempDir . '/stage';
        $this->populateValidOpenEmrTree($stageDir, '8', '6', '0', '');
        mkdir($stageDir . '/node_modules/pkg', 0755, true);
        file_put_contents($stageDir . '/node_modules/pkg/ignored.js', 'ignored');
        symlink($stageDir . '/version.php', $stageDir . '/symlinked.php');

        $pharPath = $this->tempDir . '/nested/out/openemr-v8_6_0.phar';
        $builder = new PharBuilder();

        $count = $builder->build($stageDir, $pharPath, 'v8_6_0');
        $this->assertSame(5, $count);
        $this->assertFileExists($pharPath);

        // Rebuild over existing PHAR to cover unlink branch
        $countSecond = $builder->build($stageDir, $pharPath, 'v8_6_0');
        $this->assertSame(5, $countSecond);

        $verified = $builder->verify($pharPath, 'v8_6_0');
        $this->assertSame('v8_6_0', $verified['tag']);
        $this->assertSame(5, $verified['fileCount']);

        $extractor = new PharExtractor();
        $extractDir = $this->tempDir . '/extracted';
        mkdir($extractDir . '/stale-subdir', 0755, true);
        file_put_contents($extractDir . '/stale-subdir/old.txt', 'old');
        symlink($stageDir . '/version.php', $extractDir . '/old-link');

        $extractedCount = $extractor->extract($pharPath, $extractDir, true);
        $this->assertSame(5, $extractedCount);
        $this->assertFileDoesNotExist($extractDir . '/stale-subdir/old.txt');
        $this->assertFileExists($extractDir . '/oauth2/authorize.php');

        // Also test 4-part realpatch version parsing
        $fourPart = PharBuilder::parseVersionPhpTag(
            "<?php \$v_major = '8'; \$v_minor = '0'; \$v_patch = '0'; \$v_realpatch = '3';",
        );
        $this->assertSame('v8_0_0_3', $fourPart);

        PharExtractor::removeDirectory($this->tempDir . '/does-not-exist');
    }

    public function testPharBuilderAndExtractorValidationFailures(): void
    {
        $builder = new PharBuilder();

        try {
            $builder->build($this->tempDir . '/missing', $this->tempDir . '/a.phar');
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('does not exist', $e->getMessage());
        }

        try {
            $builder->build($this->tempDir, $this->tempDir . '/not-a-phar.zip');
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('.phar', $e->getMessage());
        }

        $emptyDir = $this->tempDir . '/empty';
        mkdir($emptyDir, 0755, true);
        try {
            $builder->build($emptyDir, $this->tempDir . '/empty.phar');
            $this->fail('Expected RuntimeException for empty source');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('No readable files', $e->getMessage());
        }

        $incompleteDir = $this->tempDir . '/incomplete';
        mkdir($incompleteDir, 0755, true);
        file_put_contents($incompleteDir . '/version.php', "<?php \$v_major='8';\$v_minor='6';\$v_patch='0';");
        try {
            $builder->build($incompleteDir, $this->tempDir . '/inc.phar');
            $this->fail('Expected RuntimeException for missing required file');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('missing before PHAR creation', $e->getMessage());
        }

        $mismatchDir = $this->tempDir . '/mismatch';
        $this->populateValidOpenEmrTree($mismatchDir, '7', '0', '4', '');
        try {
            $builder->build($mismatchDir, $this->tempDir . '/mismatch.phar', 'v8_6_0');
            $this->fail('Expected version mismatch on build');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('expected v8_6_0, found v7_0_4', $e->getMessage());
        }

        try {
            PharBuilder::parseVersionPhpTag('<?php echo "no vars";');
            $this->fail('Expected parse failure');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Unable to parse', $e->getMessage());
        }

        try {
            $builder->verify($this->tempDir . '/missing.phar');
            $this->fail('Expected missing PHAR failure');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('does not exist', $e->getMessage());
        }

        $minimalPhar = $this->tempDir . '/minimal.phar';
        $builder->build($incompleteDir, $minimalPhar, null, false);
        try {
            $builder->verify($minimalPhar);
            $this->fail('Expected missing entry on verify');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('missing entry', $e->getMessage());
        }

        $valid704Phar = $this->tempDir . '/v704.phar';
        $builder->build($mismatchDir, $valid704Phar, 'v7_0_4');
        try {
            $builder->verify($valid704Phar, 'v8_6_0');
            $this->fail('Expected mismatch on verify');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('PHAR OpenEMR version mismatch', $e->getMessage());
        }

        try {
            (new PharExtractor())->extract($this->tempDir . '/nope.phar', $this->tempDir . '/out');
            $this->fail('Expected missing PHAR error');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('does not exist', $e->getMessage());
        }
    }

    public function testDevRouterAndFreebsdRouterWrapperCoverAllBranches(): void
    {
        $webRoot = $this->tempDir . '/web';
        mkdir($webRoot . '/public/themes', 0755, true);
        mkdir($webRoot . '/portal', 0755, true);
        mkdir($webRoot . '/interface/main', 0755, true);

        file_put_contents($webRoot . '/public/themes/style.css', 'body {}');
        file_put_contents($webRoot . '/portal/index.php', '<?php echo "PORTAL_INDEX";');
        file_put_contents($webRoot . '/interface/main/main.php', '<?php echo "MAIN_ENTRY";');

        $outsideFile = $this->tempDir . '/outside.php';
        file_put_contents($outsideFile, '<?php echo "OUTSIDE";');
        symlink($outsideFile, $webRoot . '/escape.php');

        putenv('OPENEMR_WEB_ROOT');
        $this->assertSame('/custom/root', DevRouter::resolveWebRoot('/custom/root/', '/fallback'));
        $this->assertSame('/fallback', DevRouter::resolveWebRoot(null, '/fallback/'));

        $this->assertSame(
            RouterDecision::ACTION_NOT_FOUND,
            DevRouter::resolve($this->tempDir . '/no-such-root', '/')->action,
        );
        $this->assertSame(
            RouterDecision::ACTION_NOT_FOUND,
            DevRouter::resolve($webRoot, '/../outside.php')->action,
        );
        $this->assertSame(
            RouterDecision::ACTION_NOT_FOUND,
            DevRouter::resolve($webRoot, '/escape.php')->action,
        );
        $this->assertSame(
            RouterDecision::ACTION_SERVE_STATIC,
            DevRouter::resolve($webRoot, '/public/themes/style.css?v=1')->action,
        );
        $this->assertSame(
            RouterDecision::ACTION_INCLUDE_PHP,
            DevRouter::resolve($webRoot, '/portal')->action,
        );
        $this->assertSame(
            RouterDecision::ACTION_INCLUDE_PHP,
            DevRouter::resolve($webRoot, '')->action,
        );

        $origCwd = (string) getcwd();
        try {
            // Static asset returns false
            $server = ['REQUEST_URI' => '/public/themes/style.css'];
            $this->assertFalse(DevRouter::dispatch($webRoot, $server));

            // 404 with custom status emitter
            $capturedStatus = 0;
            $server = ['REQUEST_URI' => '/missing-page'];
            ob_start();
            $handled404 = DevRouter::dispatch(
                $webRoot,
                $server,
                static function (int $code) use (&$capturedStatus): void {
                    $capturedStatus = $code;
                },
            );
            $out404 = (string) ob_get_clean();
            $this->assertTrue($handled404);
            $this->assertSame(404, $capturedStatus);
            $this->assertSame('404 Not Found', $out404);

            // 404 with default http_response_code
            $server = ['REQUEST_URI' => '/still-missing'];
            ob_start();
            DevRouter::dispatch($webRoot, $server);
            ob_end_clean();

            // Direct PHP file dispatch + freebsd/router.php wrapper
            putenv("OPENEMR_WEB_ROOT={$webRoot}");
            $_SERVER['REQUEST_URI'] = '/portal/index.php';
            ob_start();
            $routerRet = require dirname(__DIR__, 2) . '/freebsd/router.php';
            $routerOut = (string) ob_get_clean();
            $this->assertTrue($routerRet);
            $this->assertSame('PORTAL_INDEX', $routerOut);
        } finally {
            chdir($origCwd);
            putenv('OPENEMR_WEB_ROOT');
        }
    }

    private function populateValidOpenEmrTree(
        string $dir,
        string $major,
        string $minor,
        string $patch,
        string $realPatch,
    ): void {
        mkdir($dir . '/vendor', 0755, true);
        mkdir($dir . '/oauth2', 0755, true);
        mkdir($dir . '/public/themes', 0755, true);
        mkdir($dir . '/interface/main', 0755, true);

        file_put_contents(
            $dir . '/version.php',
            "<?php\n\$v_major = '{$major}';\n\$v_minor = '{$minor}';\n\$v_patch = '{$patch}';\n\$v_realpatch = '{$realPatch}';\n",
        );
        file_put_contents($dir . '/vendor/autoload.php', "<?php\n");
        file_put_contents($dir . '/oauth2/authorize.php', "<?php\n");
        file_put_contents($dir . '/public/themes/style_light.css', "body {}\n");
        file_put_contents($dir . '/interface/main/main_screen.php', "<?php\n");
    }
}
