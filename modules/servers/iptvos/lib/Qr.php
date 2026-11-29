<?php
// QR codes as SVG for the client area (the M3U link, the MAG portal), with no
// library and no outside service: the customer's login never leaves WHMCS.
//
// A port of Project Nayuki's QR Code generator (MIT, Copyright (c) Project
// Nayuki), as in uqr (MIT), which the panel uses: byte mode, error correction
// M or better, the mask chosen by the penalty score. tests/QrTest.php checks
// it against uqr's output.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Qr
{
    // [ordinal, format bits] per level, as Nayuki (LOW = [0, 1] is never used: M or better)
    private const MEDIUM = [1, 0];
    private const QUARTILE = [2, 3];
    private const HIGH = [3, 2];

    private const ECC_CODEWORDS_PER_BLOCK = [
        [-1, 7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28, 28, 28, 30, 30, 26, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28],
        [-1, 13, 22, 18, 26, 18, 24, 18, 22, 20, 24, 28, 26, 24, 20, 30, 24, 28, 28, 26, 30, 28, 30, 30, 30, 30, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        [-1, 17, 28, 22, 16, 22, 28, 26, 26, 24, 28, 24, 28, 22, 24, 24, 30, 28, 28, 26, 28, 30, 24, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
    ];
    private const NUM_ERROR_CORRECTION_BLOCKS = [
        [-1, 1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8, 8, 9, 9, 10, 12, 12, 12, 13, 14, 15, 16, 17, 18, 19, 19, 20, 21, 22, 24, 25],
        [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49],
        [-1, 1, 1, 2, 2, 4, 4, 6, 6, 8, 8, 8, 10, 12, 16, 12, 17, 16, 18, 21, 20, 23, 23, 25, 27, 29, 34, 34, 35, 38, 40, 43, 45, 48, 51, 53, 56, 59, 62, 65, 68],
        [-1, 1, 1, 2, 4, 4, 4, 5, 6, 8, 8, 11, 11, 16, 16, 18, 16, 19, 21, 25, 25, 25, 34, 30, 32, 35, 37, 40, 42, 45, 48, 51, 54, 57, 60, 63, 66, 70, 74, 77, 81],
    ];

    /** @var array<int,array<int,bool>> [y][x] */
    private array $modules = [];
    /** @var array<int,array<int,bool>> [y][x] */
    private array $isFunction = [];
    private int $size;

    /**
     * The modules (true = dark) of text's QR code, without a border: [y][x].
     *
     * @return array<int,array<int,bool>>
     */
    public static function matrix(string $text): array
    {
        $bytes = array_values(array_map(static fn (mixed $b): int => Value::int($b), unpack('C*', $text) ?: []));
        $ecl = self::MEDIUM;
        $version = 1;
        for (;; $version++) {
            $ccbits = $version < 10 ? 8 : 16;
            $used = count($bytes) >= (1 << $ccbits) ? PHP_INT_MAX : 4 + $ccbits + 8 * count($bytes);
            if ($used <= self::numDataCodewords($version, $ecl) * 8) {
                break;
            }
            if ($version >= 40) {
                throw new \LengthException('too long for a QR code');
            }
        }
        foreach ([self::QUARTILE, self::HIGH] as $better) {
            if ($used <= self::numDataCodewords($version, $better) * 8) {
                $ecl = $better;
            }
        }

        $bits = [];
        self::appendBits(4, 4, $bits); // byte mode
        self::appendBits(count($bytes), $ccbits, $bits);
        foreach ($bytes as $b) {
            self::appendBits($b, 8, $bits);
        }
        $capacity = self::numDataCodewords($version, $ecl) * 8;
        self::appendBits(0, min(4, $capacity - count($bits)), $bits);
        self::appendBits(0, (8 - count($bits) % 8) % 8, $bits);
        for ($pad = 0xEC; count($bits) < $capacity; $pad ^= 0xEC ^ 0x11) {
            self::appendBits($pad, 8, $bits);
        }
        $data = array_fill(0, intdiv(count($bits), 8), 0);
        foreach ($bits as $i => $b) {
            $data[$i >> 3] |= $b << (7 - ($i & 7));
        }

        $qr = new self($version, $ecl, array_values($data));
        return $qr->modules;
    }

    /** An SVG of text's QR code with a quiet zone of four modules. */
    public static function svg(string $text, int $pixels = 200): string
    {
        $m = self::matrix($text);
        $n = count($m) + 8;
        $d = '';
        foreach ($m as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $d .= 'M' . ($x + 4) . ',' . ($y + 4) . 'h1v1h-1z';
                }
            }
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $n . ' ' . $n . '" width="' . $pixels . '" height="' . $pixels
            . '" shape-rendering="crispEdges" role="img"><rect width="' . $n . '" height="' . $n . '" fill="#fff"/><path fill="#000" d="' . $d . '"/></svg>';
    }

    /**
     * @param array{int,int} $ecl
     * @param list<int> $data
     */
    private function __construct(private int $version, private array $ecl, array $data)
    {
        $this->size = $version * 4 + 17;
        $row = array_fill(0, $this->size, false);
        $this->modules = array_fill(0, $this->size, $row);
        $this->isFunction = array_fill(0, $this->size, $row);
        $this->drawFunctionPatterns();
        $this->drawCodewords($this->addEccAndInterleave($data));
        $best = 0;
        $min = PHP_INT_MAX;
        for ($i = 0; $i < 8; $i++) {
            $this->applyMask($i);
            $this->drawFormatBits($i);
            $p = $this->penaltyScore();
            if ($p < $min) {
                $best = $i;
                $min = $p;
            }
            $this->applyMask($i);
        }
        $this->applyMask($best);
        $this->drawFormatBits($best);
    }

    private function drawFunctionPatterns(): void
    {
        for ($i = 0; $i < $this->size; $i++) {
            $this->setFunction(6, $i, $i % 2 === 0);
            $this->setFunction($i, 6, $i % 2 === 0);
        }
        $this->drawFinder(3, 3);
        $this->drawFinder($this->size - 4, 3);
        $this->drawFinder(3, $this->size - 4);
        $pos = $this->alignmentPositions();
        $n = count($pos);
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                if (!($i === 0 && $j === 0 || $i === 0 && $j === $n - 1 || $i === $n - 1 && $j === 0)) {
                    $this->drawAlignment($pos[$i], $pos[$j]);
                }
            }
        }
        $this->drawFormatBits(0);
        $this->drawVersion();
    }

    private function drawFormatBits(int $mask): void
    {
        $data = $this->ecl[1] << 3 | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = ($data << 10 | $rem) ^ 0x5412;
        for ($i = 0; $i <= 5; $i++) {
            $this->setFunction(8, $i, self::bit($bits, $i));
        }
        $this->setFunction(8, 7, self::bit($bits, 6));
        $this->setFunction(8, 8, self::bit($bits, 7));
        $this->setFunction(7, 8, self::bit($bits, 8));
        for ($i = 9; $i < 15; $i++) {
            $this->setFunction(14 - $i, 8, self::bit($bits, $i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->setFunction($this->size - 1 - $i, 8, self::bit($bits, $i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->setFunction(8, $this->size - 15 + $i, self::bit($bits, $i));
        }
        $this->setFunction(8, $this->size - 8, true);
    }

    private function drawVersion(): void
    {
        if ($this->version < 7) {
            return;
        }
        $rem = $this->version;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        }
        $bits = $this->version << 12 | $rem;
        for ($i = 0; $i < 18; $i++) {
            $c = self::bit($bits, $i);
            $a = $this->size - 11 + $i % 3;
            $b = intdiv($i, 3);
            $this->setFunction($a, $b, $c);
            $this->setFunction($b, $a, $c);
        }
    }

    private function drawFinder(int $x, int $y): void
    {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $dist = max(abs($dx), abs($dy));
                $xx = $x + $dx;
                $yy = $y + $dy;
                if ($xx >= 0 && $xx < $this->size && $yy >= 0 && $yy < $this->size) {
                    $this->setFunction($xx, $yy, $dist !== 2 && $dist !== 4);
                }
            }
        }
    }

    private function drawAlignment(int $x, int $y): void
    {
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $this->setFunction($x + $dx, $y + $dy, max(abs($dx), abs($dy)) !== 1);
            }
        }
    }

    private function setFunction(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->isFunction[$y][$x] = true;
    }

    /**
     * @param list<int> $data
     * @return list<int>
     */
    private function addEccAndInterleave(array $data): array
    {
        $ver = $this->version;
        $numBlocks = self::NUM_ERROR_CORRECTION_BLOCKS[$this->ecl[0]][$ver];
        $blockEccLen = self::ECC_CODEWORDS_PER_BLOCK[$this->ecl[0]][$ver];
        $raw = intdiv(self::numRawDataModules($ver), 8);
        $numShort = $numBlocks - $raw % $numBlocks;
        $shortLen = intdiv($raw, $numBlocks);
        $div = self::rsDivisor($blockEccLen);
        $blocks = [];
        for ($i = 0, $k = 0; $i < $numBlocks; $i++) {
            $dat = array_slice($data, $k, $shortLen - $blockEccLen + ($i < $numShort ? 0 : 1));
            $k += count($dat);
            $ecc = self::rsRemainder($dat, $div);
            if ($i < $numShort) {
                $dat[] = 0;
            }
            $blocks[] = array_merge($dat, $ecc);
        }
        $out = [];
        $len = count($blocks[0]);
        for ($i = 0; $i < $len; $i++) {
            foreach ($blocks as $j => $block) {
                if ($i !== $shortLen - $blockEccLen || $j >= $numShort) {
                    $out[] = $block[$i];
                }
            }
        }
        return $out;
    }

    /** @param list<int> $data */
    private function drawCodewords(array $data): void
    {
        $i = 0;
        $total = count($data) * 8;
        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $this->size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $this->size - 1 - $vert : $vert;
                    if (!$this->isFunction[$y][$x] && $i < $total) {
                        $this->modules[$y][$x] = self::bit($data[$i >> 3], 7 - ($i & 7));
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    7 => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                    default => throw new \LogicException('no QR mask ' . $mask),
                };
                if (!$this->isFunction[$y][$x] && $invert) {
                    $this->modules[$y][$x] = !$this->modules[$y][$x];
                }
            }
        }
    }

    private function penaltyScore(): int
    {
        $result = 0;
        $n = $this->size;
        for ($pass = 0; $pass < 2; $pass++) { // rows, then columns
            for ($a = 0; $a < $n; $a++) {
                $runColor = false;
                $run = 0;
                $hist = [0, 0, 0, 0, 0, 0, 0];
                for ($b = 0; $b < $n; $b++) {
                    $c = $pass === 0 ? $this->modules[$a][$b] : $this->modules[$b][$a];
                    if ($c === $runColor) {
                        $run++;
                        if ($run === 5) {
                            $result += 3;
                        } elseif ($run > 5) {
                            $result++;
                        }
                    } else {
                        $this->addHistory($run, $hist);
                        if (!$runColor) {
                            $result += self::countPatterns($hist) * 40;
                        }
                        $runColor = $c;
                        $run = 1;
                    }
                }
                if ($runColor) {
                    $this->addHistory($run, $hist);
                    $run = 0;
                }
                $this->addHistory($run + $n, $hist);
                $result += self::countPatterns($hist) * 40;
            }
        }
        for ($y = 0; $y < $n - 1; $y++) {
            for ($x = 0; $x < $n - 1; $x++) {
                $c = $this->modules[$y][$x];
                if ($c === $this->modules[$y][$x + 1] && $c === $this->modules[$y + 1][$x] && $c === $this->modules[$y + 1][$x + 1]) {
                    $result += 3;
                }
            }
        }
        $dark = 0;
        foreach ($this->modules as $row) {
            foreach ($row as $c) {
                $dark += $c ? 1 : 0;
            }
        }
        $total = $n * $n;
        $k = (int) ceil(abs($dark * 20 - $total * 10) / $total) - 1;
        return $result + $k * 10;
    }

    /** @param list<int> $hist */
    private function addHistory(int $run, array &$hist): void
    {
        if ($hist[0] === 0) {
            $run += $this->size;
        }
        array_pop($hist);
        array_unshift($hist, $run);
    }

    /** @param list<int> $h */
    private static function countPatterns(array $h): int
    {
        $n = $h[1];
        $core = $n > 0 && $h[2] === $n && $h[3] === $n * 3 && $h[4] === $n && $h[5] === $n;
        return ($core && $h[0] >= $n * 4 && $h[6] >= $n ? 1 : 0) + ($core && $h[6] >= $n * 4 && $h[0] >= $n ? 1 : 0);
    }

    /** @return list<int> */
    private function alignmentPositions(): array
    {
        if ($this->version === 1) {
            return [];
        }
        $num = intdiv($this->version, 7) + 2;
        $step = $this->version === 32 ? 26 : (int) ceil(($this->version * 4 + 4) / ($num * 2 - 2)) * 2;
        $result = [6];
        for ($pos = $this->size - 7; count($result) < $num; $pos -= $step) {
            array_splice($result, 1, 0, [$pos]);
        }
        return $result;
    }

    private static function numRawDataModules(int $ver): int
    {
        $result = (16 * $ver + 128) * $ver + 64;
        if ($ver >= 2) {
            $num = intdiv($ver, 7) + 2;
            $result -= (25 * $num - 10) * $num - 55;
            if ($ver >= 7) {
                $result -= 36;
            }
        }
        return $result;
    }

    /** @param array{int,int} $ecl */
    private static function numDataCodewords(int $ver, array $ecl): int
    {
        return intdiv(self::numRawDataModules($ver), 8)
            - self::ECC_CODEWORDS_PER_BLOCK[$ecl[0]][$ver] * self::NUM_ERROR_CORRECTION_BLOCKS[$ecl[0]][$ver];
    }

    /** @return list<int> */
    private static function rsDivisor(int $degree): array
    {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = self::rsMultiply($result[$j], $root);
                if ($j + 1 < $degree) {
                    $result[$j] ^= $result[$j + 1];
                }
            }
            $root = self::rsMultiply($root, 0x02);
        }
        return array_values($result);
    }

    /**
     * @param list<int> $data
     * @param list<int> $divisor
     * @return list<int>
     */
    private static function rsRemainder(array $data, array $divisor): array
    {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $i => $coef) {
                $result[$i] ^= self::rsMultiply($coef, $factor);
            }
        }
        return array_values($result);
    }

    private static function rsMultiply(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z;
    }

    /** @param list<int> $bits */
    private static function appendBits(int $val, int $len, array &$bits): void
    {
        for ($i = $len - 1; $i >= 0; $i--) {
            $bits[] = ($val >> $i) & 1;
        }
    }

    private static function bit(int $x, int $i): bool
    {
        return (($x >> $i) & 1) !== 0;
    }
}
