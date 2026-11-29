<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\CurlTransport;
use IptvOs\Whmcs\TransportError;
use PHPUnit\Framework\TestCase;

/** The cURL transport against PHP's built-in server (tests/fixtures/echo-server.php). */
final class HttpTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static string $base = '';

    public static function setUpBeforeClass(): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        if ($sock === false) {
            self::markTestSkipped('no local port');
        }
        $name = (string) stream_socket_get_name($sock, false);
        fclose($sock);
        self::$base = 'http://' . $name;
        $proc = proc_open([PHP_BINARY, '-n', '-S', $name, __DIR__ . '/fixtures/echo-server.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) {
            self::fail('php -S did not start');
        }
        self::$server = $proc;
        for ($i = 0; $i < 100; $i++) {
            $c = @fsockopen('127.0.0.1', (int) substr($name, strrpos($name, ':') + 1));
            if ($c !== false) {
                fclose($c);
                return;
            }
            usleep(50000);
        }
        self::fail('php -S did not listen on ' . $name);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    public function testPostWithHeadersAndBody(): void
    {
        $res = (new CurlTransport())->send('POST', self::$base . '/api/v1/lines?x=1', [
            'Authorization' => 'Bearer ipk_k', 'Idempotency-Key' => 'whmcs:1:create:2', 'Content-Type' => 'application/json',
        ], '{"a":1}', 5);
        $this->assertSame(200, $res->status);
        $this->assertSame('true', $res->headers['idempotent-replayed'], 'header names in lower case');
        $got = json_decode($res->body, true);
        $this->assertSame(['POST', '/api/v1/lines', 'x=1', 'Bearer ipk_k', 'whmcs:1:create:2', '{"a":1}'], array_values($got));
    }

    public function testDeleteWithoutBodyAndAnError(): void
    {
        $res = (new CurlTransport())->send('DELETE', self::$base . '/missing', [], null, 5);
        $this->assertSame(404, $res->status);
        $this->assertSame('DELETE', json_decode($res->body, true)['method']);
    }

    public function testRedirectsAreNotFollowed(): void
    {
        $res = (new CurlTransport())->send('GET', self::$base . '/redirect', [], null, 5);
        $this->assertSame(302, $res->status);
    }

    public function testTimeout(): void
    {
        $this->expectException(TransportError::class);
        (new CurlTransport())->send('GET', self::$base . '/slow', [], null, 1);
    }

    public function testNoServer(): void
    {
        $this->expectException(TransportError::class);
        (new CurlTransport())->send('GET', 'http://127.0.0.1:1/', [], null, 2);
    }
}
