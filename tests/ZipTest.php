<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Zip;
use PHPUnit\Framework\TestCase;

/** lib/Zip.php: the module's own zip reader. */
final class ZipTest extends TestCase
{
    public function testReadsDeflatedAndStored(): void
    {
        $files = ['a.txt' => str_repeat('hello ', 100), 'dir/b.bin' => random_bytes(300), 'empty' => ''];
        $this->assertSame($files, Zip::read(TestZip::make($files)));
        $this->assertSame($files, Zip::read(TestZip::make($files, ['method' => 0])));
    }

    /** The zip build.sh makes for the release (Python's zipfile) reads whole. */
    public function testReadsTheReleaseZip(): void
    {
        $dir = sys_get_temp_dir() . '/iptvos-zip-' . bin2hex(random_bytes(4));
        exec('bash ' . escapeshellarg(dirname(__DIR__) . '/build.sh') . ' ' . escapeshellarg($dir) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            $this->markTestSkipped('build.sh: ' . implode(' ', $out));
        }
        $zips = glob($dir . '/iptvos-whmcs-*.zip') ?: [];
        $this->assertCount(1, $zips);
        $files = Zip::read((string) file_get_contents($zips[0]));
        unlink($zips[0]);
        rmdir($dir);
        $this->assertSame((string) file_get_contents(dirname(__DIR__) . '/modules/servers/iptvos/lib/Zip.php'), $files['modules/servers/iptvos/lib/Zip.php']);
        $this->assertArrayHasKey('modules/addons/iptvos/hooks.php', $files);
        $this->assertArrayHasKey('modules/addons/iptvos/CHANGELOG.md', $files);
    }

    public function testDirectoriesAreLeftOut(): void
    {
        $this->assertSame(['d/f' => 'x'], Zip::read(TestZip::make(['d/' => '', 'd/f' => 'x'], ['method' => 0])));
    }

    /** @return array<string,array{string,string}> */
    public static function broken(): array
    {
        $ok = TestZip::make(['f' => 'data']);
        return [
            'no zip' => ['hello', 'not a zip'],
            'empty' => ['', 'not a zip'],
            'encrypted' => [TestZip::make(['f' => 'x'], ['flags' => 1]), 'encrypted: f'],
            'a link' => [TestZip::make(['l' => '/etc/passwd'], ['link' => 'l']), 'a link: l'],
            'bad crc' => [TestZip::make(['f' => 'data'], ['crc' => 1]), 'damaged: f'],
            'unknown method' => [TestZip::make(['f' => 'data'], ['method' => 12]), 'compression 12: f'],
            'zip64' => [substr($ok, 0, -22) . pack('VvvvvVVv', 0x06054b50, 0, 0, 0xFFFF, 0xFFFF, 0, 0, 0), 'a split or ZIP64 zip'],
            'cut off' => [substr($ok, 0, 20) . substr($ok, -22), 'broken central directory'],
        ];
    }

    /** @dataProvider broken */
    public function testRefuses(string $zip, string $error): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($error);
        Zip::read($zip);
    }

    public function testLimits(): void
    {
        try {
            Zip::read(TestZip::make(['a' => str_repeat('x', 600), 'b' => str_repeat('y', 600)]), 1000);
            $this->fail('no limit');
        } catch (\RuntimeException $e) {
            $this->assertSame('larger than 1000 bytes unpacked', $e->getMessage());
        }
        $this->expectExceptionMessage('twice: a');
        Zip::read(self::twice());
    }

    private static function twice(): string
    {
        // two entries with one name: the second replaces the first in the array, so make them by hand
        $one = TestZip::make(['a' => '1'], ['method' => 0]);
        $local = substr($one, 0, 30 + 1 + 1);
        $central = substr($one, 32, 46 + 1);
        $central2 = substr_replace($central, pack('V', 32), 42, 4);
        return $local . $local . $central . $central2 . pack('VvvvvVVv', 0x06054b50, 0, 0, 2, 2, strlen($central) * 2, 64, 0);
    }
}
