<?php

/**
 * This file is licensed under MIT License.
 *
 * Copyright (c) 2026-present WebFiori Framework.
 *
 * For more information on the license, please visit:
 * https://github.com/WebFiori/ai/blob/main/LICENSE
 */
namespace WebFiori\Tests\Ai;

use PHPUnit\Framework\TestCase;
use WebFiori\Ai\Exception\HttpErrorResponseException;
use WebFiori\Ai\Http\CurlHttpClient;
use WebFiori\Ai\Http\HttpRequest;

/**
 * Unit tests for the CurlHttpClient class.
 *
 * @author Ibrahim
 */
class CurlHttpClientTest extends TestCase {
    /**
     * Base URL of the local test server, or '' when it could not be started.
     */
    private static string $base = '';
    /**
     * Folder of the server's router script.
     */
    private static string $dir = '';
    /**
     * The `php -S` process.
     *
     * @var resource|null
     */
    private static $process = null;

    public static function setUpBeforeClass(): void {
        if (!function_exists('curl_init') || !function_exists('proc_open')) {
            return;
        }

        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($probe === false) {
            return;
        }

        $port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        self::$dir = sys_get_temp_dir().'/webfiori-ai-curl-stream-'.bin2hex(random_bytes(4));
        mkdir(self::$dir);
        file_put_contents(self::$dir.'/router.php', <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/ping') {
    echo 'pong';
    return;
}
if ($path === '/stream-ok') {
    header('Content-Type: text/event-stream');
    echo "data: one\n\n";
    flush();
    echo "data: two\n\n";
    return;
}
if ($path === '/stream-error') {
    http_response_code(400);
    header('Content-Type: application/json');
    header('Retry-After: 9');
    echo '{"error":{"message":"`temperature` is deprecated for this model."}}';
    return;
}
if ($path === '/stream-error-large') {
    http_response_code(503);
    for ($i = 0; $i < 20; $i++) {
        echo str_repeat('x', 10000);
        flush();
    }
    return;
}
http_response_code(404);
echo 'not found';
PHP);

        self::$process = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, self::$dir.'/router.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);

        if (!is_resource(self::$process)) {
            self::$process = null;

            return;
        }

        // Wait for a real answer: a bare TCP connect can succeed before the
        // server listens, so only a known response proves it is ready.
        for ($i = 0; $i < 50; $i++) {
            $ch = curl_init('http://127.0.0.1:'.$port.'/ping');
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT_MS, 500);
            $answer = curl_exec($ch);
            unset($ch);

            if ($answer === 'pong') {
                self::$base = 'http://127.0.0.1:'.$port;

                return;
            }

            usleep(100000);
        }

        self::tearDownAfterClass();
    }

    public static function tearDownAfterClass(): void {
        if (is_resource(self::$process)) {
            proc_terminate(self::$process);
            proc_close(self::$process);
            self::$process = null;
        }

        if (self::$dir !== '' && is_dir(self::$dir)) {
            @unlink(self::$dir.'/router.php');
            @rmdir(self::$dir);
        }
    }

    /**
     * Issue #231: an error status must not be streamed as data.
     */
    public function testStreamingErrorStatusIsThrownWithTheWholeResponse(): void {
        $this->requireServer();
        $chunks = [];

        try {
            (new CurlHttpClient())->sendStreaming(new HttpRequest('POST', self::$base.'/stream-error', [], '{}'), function (string $chunk) use (&$chunks): void {
                $chunks[] = $chunk;
            });
            $this->fail('expected HttpErrorResponseException');
        } catch (HttpErrorResponseException $e) {
            $this->assertSame([], $chunks, 'the error body must not reach the stream callback');
            $this->assertSame(400, $e->getResponse()->getStatusCode());
            $this->assertSame(400, $e->getCode());
            $this->assertSame('{"error":{"message":"`temperature` is deprecated for this model."}}', $e->getResponse()->getBody());
            $this->assertSame('9', $e->getResponse()->getHeader('Retry-After'));
        }
    }

    public function testALargeErrorBodyIsKeptWhole(): void {
        $this->requireServer();

        try {
            (new CurlHttpClient())->sendStreaming(new HttpRequest('POST', self::$base.'/stream-error-large', [], '{}'), function (): void {
            });
            $this->fail('expected HttpErrorResponseException');
        } catch (HttpErrorResponseException $e) {
            $this->assertSame(503, $e->getResponse()->getStatusCode());
            $this->assertSame(200000, strlen($e->getResponse()->getBody()), 'every piece of the body is kept');
            $this->assertSame(str_repeat('x', 200000), $e->getResponse()->getBody());
        }
    }

    public function testSuccessfulStreamingStillDeliversEveryChunk(): void {
        $this->requireServer();
        $data = '';

        (new CurlHttpClient())->sendStreaming(new HttpRequest('POST', self::$base.'/stream-ok', [], '{}'), function (string $chunk) use (&$data): void {
            $data .= $chunk;
        });

        $this->assertSame("data: one\n\ndata: two\n\n", $data);
    }

    private function requireServer(): void {
        if (self::$base === '') {
            $this->markTestSkipped('The local test server could not be started.');
        }

    }

    /**
     * @test
     */
    public function testConnectTimeoutSetter() {
        $client = new CurlHttpClient();
        $client->setConnectTimeout(30);

        $this->assertEquals(30, $client->getConnectTimeout());
    }

    /**
     * @test
     */
    public function testDefaultConfiguration() {
        $client = new CurlHttpClient();

        $this->assertEquals(120, $client->getTimeout());
        $this->assertEquals(10, $client->getConnectTimeout());
        $this->assertTrue($client->getVerifySsl());
    }

    /**
     * @test
     */
    public function testCustomConfiguration() {
        $client = new CurlHttpClient(60, 5, false);

        $this->assertEquals(60, $client->getTimeout());
        $this->assertEquals(5, $client->getConnectTimeout());
        $this->assertFalse($client->getVerifySsl());
    }

    /**
     * @test
     */
    public function testMethodChaining() {
        $client = new CurlHttpClient();
        $result = $client->setTimeout(60)->setConnectTimeout(5)->setVerifySsl(false);

        $this->assertSame($client, $result);
        $this->assertEquals(60, $client->getTimeout());
        $this->assertEquals(5, $client->getConnectTimeout());
        $this->assertFalse($client->getVerifySsl());
    }

    /**
     * @test
     */
    public function testTimeoutSetter() {
        $client = new CurlHttpClient();
        $client->setTimeout(60);

        $this->assertEquals(60, $client->getTimeout());
    }

    /**
     * @test
     */
    public function testVerifySslSetter() {
        $client = new CurlHttpClient();
        $client->setVerifySsl(false);

        $this->assertFalse($client->getVerifySsl());
    }

    /**
     * @test
     */
    public function testConnectionReuseDefaultDisabled() {
        $client = new CurlHttpClient();
        $this->assertFalse($client->isConnectionReuseEnabled());
    }

    /**
     * @test
     */
    public function testEnableConnectionReuse() {
        $client = new CurlHttpClient();
        $result = $client->enableConnectionReuse(true);

        $this->assertSame($client, $result);
        $this->assertTrue($client->isConnectionReuseEnabled());
    }

    /**
     * @test
     */
    public function testDisableConnectionReuse() {
        $client = new CurlHttpClient();
        $client->enableConnectionReuse(true);
        $client->enableConnectionReuse(false);

        $this->assertFalse($client->isConnectionReuseEnabled());
    }

    /**
     * @test
     */
    public function testCloseConnection() {
        $client = new CurlHttpClient();
        $client->enableConnectionReuse(true);
        // Should not throw even with no active connection
        $client->closeConnection();
        $this->assertTrue($client->isConnectionReuseEnabled());
    }
}
