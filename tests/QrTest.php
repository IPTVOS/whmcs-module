<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Qr;
use PHPUnit\Framework\TestCase;

final class QrTest extends TestCase
{
    /**
     * fixtures/qr-uqr.json: uqr's codes (byte mode, M with boost, no border)
     * of URLs up to version 21, made with core/ui's uqr 0.1.3.
     */
    public function testSameAsUqr(): void
    {
        $cases = json_decode((string) file_get_contents(__DIR__ . '/fixtures/qr-uqr.json'), true);
        $this->assertNotEmpty($cases);
        foreach ($cases as $c) {
            $rows = array_map(static fn (array $r): string => implode('', array_map(static fn (bool $b): string => $b ? '1' : '0', $r)), Qr::matrix($c['text']));
            $this->assertSame($c['rows'], $rows, 'version ' . $c['version']);
            $this->assertSame($c['version'] * 4 + 17, count($rows));
        }
    }

    public function testSvg(): void
    {
        $svg = Qr::svg('https://tv.example.com', 120);
        $this->assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 33 33" width="120"', $svg);
        $this->assertStringContainsString('M4,4h1v1h-1z', $svg, 'the finder pattern starts at the quiet zone');
    }

    public function testTooLong(): void
    {
        $this->expectException(\LengthException::class);
        Qr::matrix(str_repeat('x', 3000));
    }
}
