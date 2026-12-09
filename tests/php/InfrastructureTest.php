<?php

declare(strict_types=1);

namespace OpenEMR\StaticBinaryForge\Tests;

use InvalidArgumentException;
use OpenEMR\StaticBinaryForge\HttpResponse;
use OpenEMR\StaticBinaryForge\PharExtractor;
use OpenEMR\StaticBinaryForge\ProcessResult;
use OpenEMR\StaticBinaryForge\ProcOpenRunner;
use OpenEMR\StaticBinaryForge\StreamHttpClient;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class InfrastructureTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/forge-infra-test-' . uniqid('', true);
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        PharExtractor::removeDirectory($this->tempDir);
    }

    public function testFallbackPsr4AutoloaderLoadsOnlyMatchingClasses(): void
    {
        require dirname(__DIR__, 2) . '/src/autoload.php';

        $callbacks = spl_autoload_functions();
        $this->assertNotEmpty($callbacks);
        $forgeLoader = end($callbacks);
        $this->assertIsCallable($forgeLoader);

        $forgeLoader('Unrelated\\Namespace\\SomeClass');
        $forgeLoader('OpenEMR\\StaticBinaryForge\\NonExistentClassForAutoloadTest');

        $srcDir = dirname(__DIR__, 2) . '/src';
        $tempClassFile = $srcDir . '/TempAutoloadProbe.php';
        file_put_contents(
            $tempClassFile,
            "<?php\ndeclare(strict_types=1);\nnamespace OpenEMR\\StaticBinaryForge;\nfinal class TempAutoloadProbe {}\n",
        );

        try {
            $forgeLoader('OpenEMR\\StaticBinaryForge\\TempAutoloadProbe');
            $this->assertTrue(class_exists('OpenEMR\\StaticBinaryForge\\TempAutoloadProbe', false));
        } finally {
            @unlink($tempClassFile);
        }
    }

    public function testProcOpenRunnerExecutesCommandsAndRejectsEmptyArray(): void
    {
        $runner = new ProcOpenRunner();
        $ok = $runner->run(['/bin/sh', '-c', 'printf "hello"; printf "warn" >&2; exit 0']);
        $this->assertTrue($ok->isSuccess());
        $this->assertSame(0, $ok->exitCode);
        $this->assertSame('hello', $ok->stdout);
        $this->assertSame('warn', $ok->stderr);

        $fail = new ProcessResult(2, '', 'boom');
        $this->assertFalse($fail->isSuccess());

        $this->expectException(InvalidArgumentException::class);
        $runner->run([]);
    }

    public function testStreamHttpClientPerformsRequestsAndHandlesErrors(): void
    {
        $routerScript = $this->tempDir . '/http-server.php';
        file_put_contents(
            $routerScript,
            <<<'PHP'
<?php
$uri = $_SERVER['REQUEST_URI'] ?? '/';
if ($uri === '/status-201') {
    http_response_code(201);
}
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'ctype' => $_SERVER['CONTENT_TYPE'] ?? '',
    'custom' => $_SERVER['HTTP_X_CUSTOM'] ?? '',
    'body' => file_get_contents('php://input'),
]);
PHP,
        );

        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($sock, (string) $errstr);
        $addr = (string) stream_socket_get_name($sock, false);
        fclose($sock);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open([PHP_BINARY, '-S', $addr, $routerScript], $descriptors, $pipes);
        $this->assertIsResource($proc);

        try {
            $ready = false;
            for ($i = 0; $i < 30; $i++) {
                $probe = @fsockopen('127.0.0.1', (int) explode(':', $addr)[1]);
                if ($probe !== false) {
                    fclose($probe);
                    $ready = true;
                    break;
                }
                usleep(50000);
            }
            $this->assertTrue($ready, 'Local test HTTP server did not become ready');

            $client = new StreamHttpClient('test-secret-token', 5);
            $response = $client->request(
                'POST',
                "http://{$addr}/status-201",
                ['X-Custom' => 'yes'],
                '{"hello":"world"}',
            );

            $this->assertInstanceOf(HttpResponse::class, $response);
            $this->assertSame(201, $response->statusCode);
            $decoded = json_decode($response->body, true);
            $this->assertSame('POST', $decoded['method']);
            $this->assertSame('Bearer test-secret-token', $decoded['auth']);
            $this->assertSame('application/json', $decoded['ctype']);
            $this->assertSame('yes', $decoded['custom']);
            $this->assertSame('{"hello":"world"}', $decoded['body']);
        } finally {
            proc_terminate($proc);
            fclose($pipes[0]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }

        $this->assertSame(404, StreamHttpClient::parseStatusCode(['HTTP/1.1 302 Found', 'HTTP/1.1 404 Not Found']));

        $badClient = new StreamHttpClient(null, 1);
        $this->expectException(RuntimeException::class);
        $badClient->request('GET', 'http://127.0.0.1:1/unreachable');
    }
}
