<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\ReleaseKey;
use IptvOs\Whmcs\Signature;
use PHPUnit\Framework\TestCase;

/** lib/Signature.php: Ed25519 with sodium, else OpenSSL (PHP 8.4), else none. */
final class SignatureTest extends TestCase
{
    /** "hello" signed with TestKey (RFC 8032 Ed25519; sodium and OpenSSL give these bytes). */
    private const HELLO = 'NZoxWSDZVBw8wqHdGDnz5AvyM1ih2TpuvYMDwDEM61Al5nkiKrAWtNgixQAeeH4AwM6qasPG6AJIqUS9RxBPDA==';

    protected function tearDown(): void
    {
        Signature::$backend = null;
    }

    /** @return list<array{string}> the backends this PHP has */
    public static function backends(): array
    {
        $out = [];
        if (function_exists('sodium_crypto_sign_verify_detached')) {
            $out[] = ['sodium'];
        }
        if (defined('OPENSSL_KEYTYPE_ED25519')) {
            $out[] = ['openssl'];
        }
        return $out !== [] ? $out : [['']];
    }

    /** @dataProvider backends */
    public function testVerify(string $backend): void
    {
        if ($backend === '') {
            $this->markTestSkipped('this PHP has neither sodium nor OpenSSL with Ed25519');
        }
        Signature::$backend = $backend;
        $this->assertTrue(Signature::verify('hello', self::HELLO, TestKey::PUBLIC));
        $this->assertFalse(Signature::verify('hello!', self::HELLO, TestKey::PUBLIC), 'other bytes');
        $this->assertFalse(Signature::verify("hello\n", self::HELLO, TestKey::PUBLIC), 'not even a newline more');
        $this->assertFalse(Signature::verify('hello', self::HELLO, ReleaseKey::ED25519), 'another key');
        $bad = base64_decode(self::HELLO, true);
        $this->assertIsString($bad);
        $bad[10] = chr(ord($bad[10]) ^ 1);
        $this->assertFalse(Signature::verify('hello', base64_encode($bad), TestKey::PUBLIC), 'a changed signature');
        $this->assertTrue(Signature::verify('hello', TestKey::sign('hello'), TestKey::PUBLIC));
    }

    public function testMalformedIsFalse(): void
    {
        foreach (['', 'not base64!', base64_encode('short')] as $sig) {
            $this->assertFalse(Signature::verify('hello', $sig, TestKey::PUBLIC));
        }
        $this->assertFalse(Signature::verify('hello', self::HELLO, base64_encode('short key')));
    }

    public function testWithoutABackendNothingVerifies(): void
    {
        Signature::$backend = '';
        $this->assertSame('', Signature::backend());
        $this->assertFalse(Signature::verify('hello', self::HELLO, TestKey::PUBLIC));
    }

    public function testBackendOfThisPhp(): void
    {
        $expect = function_exists('sodium_crypto_sign_verify_detached') ? 'sodium' : (defined('OPENSSL_KEYTYPE_ED25519') ? 'openssl' : '');
        $this->assertSame($expect, Signature::backend());
    }

    public function testTheReleaseKeyIsAKey(): void
    {
        $raw = base64_decode(ReleaseKey::ED25519, true);
        $this->assertIsString($raw);
        $this->assertSame(32, strlen($raw));
    }
}
