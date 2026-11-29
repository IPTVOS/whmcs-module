<?php
// Ed25519 signatures (the release key's, ReleaseKey): with PHP's sodium, else
// with OpenSSL where PHP has Ed25519 keys (PHP 8.4). Without either the
// module cannot check an update and does not update itself by one click.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Signature
{
    /** An Ed25519 public key as SubjectPublicKeyInfo (DER) is this prefix and the 32 bytes. */
    private const SPKI_PREFIX = '302a300506032b6570032100';

    /** null = what PHP has; the tests put "sodium", "openssl" or "" here. */
    public static ?string $backend = null;

    /** "sodium", "openssl" or "" (none). */
    public static function backend(): string
    {
        if (self::$backend !== null) {
            return self::$backend;
        }
        if (function_exists('sodium_crypto_sign_verify_detached')) {
            return 'sodium';
        }
        if (defined('OPENSSL_KEYTYPE_ED25519') && function_exists('openssl_verify')) {
            return 'openssl';
        }
        return '';
    }

    /**
     * Whether $signature (base64) is the signature of exactly $message's bytes
     * with $publicKey (base64, raw 32 bytes). Anything malformed is false.
     */
    public static function verify(string $message, string $signature, string $publicKey): bool
    {
        $sig = base64_decode(trim($signature), true);
        $key = base64_decode(trim($publicKey), true);
        if ($sig === false || $key === false || strlen($sig) !== 64 || strlen($key) !== 32) {
            return false;
        }
        switch (self::backend()) {
            case 'sodium':
                try {
                    return sodium_crypto_sign_verify_detached($sig, $message, $key);
                } catch (\Throwable) {
                    return false;
                }
            case 'openssl':
                $pem = "-----BEGIN PUBLIC KEY-----\n"
                    . chunk_split(base64_encode((string) hex2bin(self::SPKI_PREFIX) . $key), 64, "\n")
                    . "-----END PUBLIC KEY-----\n";
                $pub = openssl_pkey_get_public($pem);
                return $pub !== false && openssl_verify($message, $sig, $pub, 0) === 1;
            default:
                return false;
        }
    }
}
