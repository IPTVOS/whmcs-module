<?php
// Reads the module's zip without PHP's zip extension (WHMCS does not need
// it): the central directory, then each file, stored or deflated (zlib's
// gzinflate), its size and CRC-32 checked. No ZIP64, no encryption, no links:
// build.sh makes none of them, and an update that has them is refused.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Zip
{
    private const EOCD = "PK\x05\x06";
    private const CENTRAL = "PK\x01\x02";
    private const LOCAL = "PK\x03\x04";
    private const MAX_FILES = 2000;

    /**
     * The files of a zip: name → bytes (directories left out).
     *
     * @return array<string,string>
     * @throws \RuntimeException a zip that is broken or that this reader does not take
     */
    public static function read(string $zip, int $maxBytes = 50 << 20): array
    {
        $len = strlen($zip);
        $from = max(0, $len - 22 - 0xFFFF);
        $eocd = strrpos(substr($zip, $from), self::EOCD);
        if ($eocd === false) {
            throw new \RuntimeException('not a zip (no end of central directory)');
        }
        $eocd += $from;
        $e = self::unpack('vdisk/vcdisk/vhere/ventries/Vsize/Voffset', $zip, $eocd + 4, 16);
        if ($e['disk'] !== 0 || $e['cdisk'] !== 0 || $e['here'] !== $e['entries'] || $e['entries'] === 0xFFFF || $e['offset'] === 0xFFFFFFFF) {
            throw new \RuntimeException('a split or ZIP64 zip');
        }
        if ($e['entries'] > self::MAX_FILES) {
            throw new \RuntimeException('more than ' . self::MAX_FILES . ' files');
        }
        $files = [];
        $total = 0;
        $p = $e['offset'];
        for ($i = 0; $i < $e['entries']; $i++) {
            if (substr($zip, $p, 4) !== self::CENTRAL) {
                throw new \RuntimeException('broken central directory');
            }
            $c = self::unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/vxlen/vclen/vdisk/vint/Vext/Vlocal', $zip, $p + 4, 42);
            $name = substr($zip, $p + 46, $c['nlen']);
            $p += 46 + $c['nlen'] + $c['xlen'] + $c['clen'];
            if (($c['flags'] & 1) !== 0) {
                throw new \RuntimeException('encrypted: ' . $name);
            }
            if ((($c['ext'] >> 16) & 0xF000) === 0xA000) {
                throw new \RuntimeException('a link: ' . $name);
            }
            if (str_ends_with($name, '/')) {
                continue;
            }
            if (isset($files[$name])) {
                throw new \RuntimeException('twice: ' . $name);
            }
            $total += $c['size'];
            if ($total > $maxBytes) {
                throw new \RuntimeException('larger than ' . $maxBytes . ' bytes unpacked');
            }
            $files[$name] = self::file($zip, $c, $name);
        }
        return $files;
    }

    /** @param array<string,int> $c the central directory's entry */
    private static function file(string $zip, array $c, string $name): string
    {
        $at = $c['local'];
        if (substr($zip, $at, 4) !== self::LOCAL) {
            throw new \RuntimeException('broken local header: ' . $name);
        }
        $l = self::unpack('vnlen/vxlen', $zip, $at + 26, 4);
        $raw = substr($zip, $at + 30 + $l['nlen'] + $l['xlen'], $c['csize']);
        if (strlen($raw) !== $c['csize']) {
            throw new \RuntimeException('cut off: ' . $name);
        }
        $data = match ($c['method']) {
            0 => $raw,
            8 => @gzinflate($raw, max(1, $c['size'])),
            default => throw new \RuntimeException('compression ' . $c['method'] . ': ' . $name),
        };
        if (!is_string($data) || strlen($data) !== $c['size'] || (crc32($data) & 0xFFFFFFFF) !== $c['crc']) {
            throw new \RuntimeException('damaged: ' . $name);
        }
        return $data;
    }

    /** @return array<string,int> */
    private static function unpack(string $format, string $zip, int $at, int $len): array
    {
        if ($at < 0 || $at + $len > strlen($zip)) {
            throw new \RuntimeException('cut off');
        }
        $v = unpack($format, $zip, $at);
        if ($v === false) {
            throw new \RuntimeException('cut off');
        }
        $out = [];
        foreach ($v as $k => $n) {
            $out[(string) $k] = Value::int($n);
        }
        return $out;
    }
}
