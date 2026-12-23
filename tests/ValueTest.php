<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Value;
use IptvOs\Whmcs\Credits;
use PHPUnit\Framework\TestCase;

final class ValueTest extends TestCase
{
    public function testStr(): void
    {
        $stringable = new class () {
            public function __toString(): string
            {
                return 'obj';
            }
        };
        $this->assertSame(['a', '5', '1.5', '1', '', 'obj', '', 'd'], [
            Value::str('a'), Value::str(5), Value::str(1.5), Value::str(true), Value::str(false), Value::str($stringable),
            Value::str([]), Value::str(null, 'd'),
        ]);
    }

    public function testInt(): void
    {
        $this->assertSame([5, 1, 12, 1, 0, 7], [
            Value::int(5), Value::int(1.9), Value::int(' 12 '), Value::int(true), Value::int('x'), Value::int(null, 7),
        ]);
    }

    /** Credits: one decimal place, never truncated (API 2: 2.5; API 1: whole numbers). */
    public function testCredits(): void
    {
        $this->assertSame([2.5, 3.0, 0.5, 12.5, 1.0, 0.0, 0.0, 7.5, 0.3, 0.0], [
            Credits::of(2.5), Credits::of(3), Credits::of('0.5'), Credits::of(' 12.5 '), Credits::of(true), Credits::of('x'), Credits::of(null),
            Credits::of(null, 7.5), Credits::of(0.25), Credits::of(-0.04),
        ]);
        $this->assertSame(0.0, Credits::of(INF), 'no number');
        $this->assertSame('0', Credits::plain(-0.04), 'no "-0"');
    }

    public function testCreditsTyped(): void
    {
        $this->assertSame([2.5, 2.5, 3.0, 3.0, 2.5, -1.5, 0.0], [
            Credits::parse('2.5'), Credits::parse('2,5'), Credits::parse('3'), Credits::parse(' 3.0 '), Credits::parse('2.50'), Credits::parse('-1.5'), Credits::parse('0'),
        ]);
        foreach (['2.55', '2.', '.5', '', 'x', '1e3', '2.5.1', '12345678901'] as $bad) {
            $this->assertNull(Credits::parse($bad), $bad . ': more than one decimal place or no number, refused as the panel does');
        }
    }

    public function testCreditsShown(): void
    {
        $this->assertSame(['2.5', '3', '1234.5', '0.1', '-0.5'], [Credits::plain(2.5), Credits::plain(3), Credits::plain(1234.5), Credits::plain('0.1'), Credits::plain(-0.5)]);
        $this->assertSame(['1,240.5', '1,240', '0.5', '0'], [Credits::format(1240.5), Credits::format(1240), Credits::format(0.5), Credits::format(null)]);
        $this->assertSame([9.99, 99.5, 0.0, 4.0], [Credits::price(2.5, 3.996), Credits::price('24.9', 3.996), Credits::price(null, 5.0), Credits::price(10, 0.4)]);
    }

    public function testBool(): void
    {
        foreach ([true, 1, '1', 'on', 'Yes', 'true'] as $v) {
            $this->assertTrue(Value::bool($v), var_export($v, true));
        }
        foreach ([false, 0, '0', '', 'off', null, 2] as $v) {
            $this->assertFalse(Value::bool($v), var_export($v, true));
        }
    }

    public function testCollections(): void
    {
        $this->assertSame(['0' => 'a', 'k' => 1], Value::map(['a', 'k' => 1]));
        $this->assertSame([], Value::map('x'));
        $this->assertSame([['id' => 1]], Value::maps([['id' => 1], 'x', 2]));
        $this->assertSame([], Value::maps(null));
        $this->assertSame(['a', '2', '1.5'], Value::strings(['a', 2, 1.5, [], null]));
        $this->assertSame([], Value::strings('a'));
    }
}
