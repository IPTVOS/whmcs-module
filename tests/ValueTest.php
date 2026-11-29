<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Value;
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
