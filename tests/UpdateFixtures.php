<?php
// What the update tests need: a release key of their own (a fixed seed, so
// sodium and OpenSSL sign alike), zips made here, and a WHMCS modules folder
// in a temporary directory.

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\ModuleRelease;

/** The tests' release key. Its signatures need sodium or OpenSSL with Ed25519 (PHP 8.4). */
final class TestKey
{
    private const SEED = "\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07";
    /** The public key of SEED (the same from sodium and from OpenSSL). */
    public const PUBLIC = '6kpsY+KcUgq+9VB7Ey7F+ZVHdq6+vnuSQh7qaRRG0iw=';

    public static function canSign(): bool
    {
        return function_exists('sodium_crypto_sign_detached') || defined('OPENSSL_KEYTYPE_ED25519');
    }

    /** base64 */
    public static function sign(string $message): string
    {
        if (function_exists('sodium_crypto_sign_detached')) {
            return base64_encode(sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(self::SEED))));
        }
        $pem = "-----BEGIN PRIVATE KEY-----\n" . base64_encode((string) hex2bin('302e020100300506032b657004220420') . self::SEED) . "\n-----END PRIVATE KEY-----\n";
        $key = openssl_pkey_get_private($pem);
        if ($key === false || !openssl_sign($message, $sig, $key, 0) || !is_string($sig)) {
            throw new \RuntimeException('cannot sign');
        }
        return base64_encode($sig);
    }
}

/** Writes zips as build.sh does (deflated), and broken ones. */
final class TestZip
{
    /**
     * @param array<string,string> $files name → bytes
     * @param array{method?:int,flags?:int,link?:string,crc?:int} $opts for every file
     */
    public static function make(array $files, array $opts = []): string
    {
        $local = '';
        $central = '';
        $n = 0;
        foreach ($files as $name => $data) {
            $method = $opts['method'] ?? 8;
            $packed = $method === 8 ? (string) gzdeflate($data) : $data;
            $crc = $opts['crc'] ?? crc32($data);
            $flags = $opts['flags'] ?? 0;
            $ext = isset($opts['link']) && $opts['link'] === $name ? (0o120777 << 16) : (0o100644 << 16);
            $offset = strlen($local);
            $local .= pack('VvvvvvVVVvv', 0x04034b50, 20, $flags, $method, 0, 0x5821, $crc, strlen($packed), strlen($data), strlen($name), 0) . $name . $packed;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 0x0314, 20, $flags, $method, 0, 0x5821, $crc, strlen($packed), strlen($data), strlen($name), 0, 0, 0, 0, $ext, $offset) . $name;
            $n++;
        }
        return $local . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($central), strlen($local), 0);
    }
}

/** A WHMCS modules folder with both modules of a version, in a temporary directory. */
final class ModuleTree
{
    public readonly string $modules;

    public function __construct(string $version = '1.0.0')
    {
        $this->modules = sys_get_temp_dir() . '/iptvos-modules-' . bin2hex(random_bytes(6));
        foreach (self::files($version) as $name => $bytes) {
            $path = $this->modules . '/' . substr($name, strlen('modules/'));
            @mkdir(dirname($path), 0755, true);
            file_put_contents($path, $bytes);
        }
    }

    /**
     * The files of a module zip of $version.
     *
     * @return array<string,string>
     */
    public static function files(string $version, string $marker = ''): array
    {
        return [
            'modules/servers/iptvos/iptvos.php' => "<?php // server {$version}{$marker}\n",
            'modules/servers/iptvos/lib/autoload.php' => "<?php // autoload {$version}\n",
            'modules/servers/iptvos/lib/Service.php' => "<?php\nfinal class Module { public const VERSION = '{$version}'; }\n",
            'modules/servers/iptvos/lang/en.php' => "<?php return [];\n",
            'modules/addons/iptvos/iptvos.php' => "<?php // addon {$version}\n",
            'modules/addons/iptvos/hooks.php' => "<?php // hooks {$version}\n",
        ];
    }

    /**
     * The zip of $version and its release as ping would tell it, signed with TestKey.
     *
     * @param array<string,string>|null $files
     * @return array{ModuleRelease,string}
     */
    public static function release(string $version = '1.1.0', ?array $files = null, bool $signed = true): array
    {
        $zip = TestZip::make($files ?? self::files($version));
        $file = 'iptvos-whmcs-' . $version . '.zip';
        $sha = hash('sha256', $zip);
        $sums = $sha . '  ' . $file . "\n";
        $r = new ModuleRelease($version, $file, strlen($zip), $sha, ['Faster sync.', 'New <b>widget</b>.'], 1, $signed ? $sums : null, $signed ? TestKey::sign($sums) : null);
        return [$r, $zip];
    }

    public function read(string $path): string
    {
        return (string) @file_get_contents($this->modules . '/' . $path);
    }

    public function exists(string $path): bool
    {
        return file_exists($this->modules . '/' . $path);
    }

    public function remove(): void
    {
        if (!is_dir($this->modules)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->modules, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            @chmod($item->getPathname(), 0755);
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->modules);
    }
}
