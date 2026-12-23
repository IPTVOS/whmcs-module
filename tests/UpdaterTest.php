<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Available;
use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\ModuleRelease;
use IptvOs\Whmcs\Signature;
use IptvOs\Whmcs\UpdateError;
use IptvOs\Whmcs\Updater;
use PHPUnit\Framework\TestCase;

/** lib/Updater.php: check, install with a backup, roll back, on a modules folder in a temporary directory. */
final class UpdaterTest extends TestCase
{
    private ModuleTree $tree;

    protected function setUp(): void
    {
        if (!TestKey::canSign()) {
            $this->markTestSkipped('this PHP cannot make Ed25519 signatures (neither sodium nor OpenSSL with Ed25519)');
        }
        $this->tree = new ModuleTree('1.0.0');
    }

    protected function tearDown(): void
    {
        Signature::$backend = null;
        if (isset($this->tree)) {
            $this->tree->remove();
        }
    }

    private function updater(): Updater
    {
        return new Updater($this->tree->modules, TestKey::PUBLIC, static fn (): int => 1_800_000_000);
    }

    private function refused(string $key, ModuleRelease $r, string $zip, string $installed = '1.0.0'): UpdateError
    {
        try {
            $this->updater()->install($r, $zip, 1, $installed);
        } catch (UpdateError $e) {
            $this->assertSame($key, $e->key, $e->text(Lang::get('en')));
            $this->assertSame("<?php // server 1.0.0\n", $this->tree->read('servers/iptvos/iptvos.php'), 'the module is unchanged');
            $this->assertFalse($this->tree->exists('servers/' . Updater::BACKUP));
            return $e;
        }
        $this->fail('installed: ' . $key . ' expected');
    }

    public function testInstallAndRollBack(): void
    {
        [$r, $zip] = ModuleTree::release('1.1.0');
        $u = $this->updater();
        $this->assertNull($u->backup());
        $u->install($r, $zip, 7, '1.0.0');
        $this->assertSame("<?php // server 1.1.0\n", $this->tree->read('servers/iptvos/iptvos.php'));
        $this->assertSame("<?php // hooks 1.1.0\n", $this->tree->read('addons/iptvos/hooks.php'));
        $this->assertSame("<?php // server 1.0.0\n", $this->tree->read('servers/' . Updater::BACKUP . '/iptvos.php'));
        $this->assertSame("<?php // addon 1.0.0\n", $this->tree->read('addons/' . Updater::BACKUP . '/iptvos.php'));
        $this->assertFalse($this->tree->exists('servers/' . Updater::STAGE));
        $this->assertFalse($this->tree->exists('addons/' . Updater::STAGE));
        $this->assertSame(['from' => '1.0.0', 'to' => '1.1.0', 'at' => 1_800_000_000, 'admin' => 7, 'migrated' => false], $u->backup());
        $u->markMigrated();
        $this->assertTrue($u->backup()['migrated'] ?? false);

        $this->assertSame('1.0.0', $u->rollback());
        $this->assertSame("<?php // server 1.0.0\n", $this->tree->read('servers/iptvos/iptvos.php'));
        $this->assertSame("<?php // addon 1.0.0\n", $this->tree->read('addons/iptvos/iptvos.php'));
        $this->assertSame("<?php // hooks 1.0.0\n", $this->tree->read('addons/iptvos/hooks.php'));
        $this->assertNull($u->backup());
        foreach (['servers', 'addons'] as $root) {
            $this->assertFalse($this->tree->exists($root . '/' . Updater::OLD));
            $this->assertFalse($this->tree->exists($root . '/' . Updater::BACKUP));
        }
        $this->assertFalse($this->tree->exists('servers/' . Updater::MANIFEST));
        $this->expectExceptionObject(new UpdateError('update.no_backup'));
        $u->rollback();
    }

    public function testASecondUpdateKeepsOnlyTheNewestBackup(): void
    {
        [$r1, $zip1] = ModuleTree::release('1.1.0');
        [$r2, $zip2] = ModuleTree::release('1.2.0');
        $u = $this->updater();
        $u->install($r1, $zip1, 1, '1.0.0');
        $u->install($r2, $zip2, 1, '1.1.0');
        $this->assertSame("<?php // server 1.2.0\n", $this->tree->read('servers/iptvos/iptvos.php'));
        $this->assertSame('1.1.0', $u->backup()['from'] ?? null);
        $this->assertFalse($this->tree->exists('servers/' . Updater::OLD));
        $this->assertSame('1.1.0', $u->rollback());
    }

    public function testChecks(): void
    {
        [$r, $zip] = ModuleTree::release('1.1.0');
        $this->refused('update.bad_hash', $r, $zip . 'x');
        $this->refused('update.not_newer', $r, $zip, '1.1.0');
        $this->refused('update.not_newer', $r, $zip, '1.2.0');

        // ping's hash must be the signed one too
        $this->refused('update.bad_hash', new ModuleRelease($r->version, $r->file, $r->size, str_repeat('0', 64), [], 1, $r->sums, $r->signature), $zip);
        // a checksum list that does not list the file
        $other = str_repeat('1', 64) . "  iptvos-whmcs-9.9.9.zip\n";
        $this->refused('update.not_listed', new ModuleRelease($r->version, $r->file, $r->size, $r->sha256, [], 1, $other, TestKey::sign($other)), $zip);
        // the signature of other bytes, or another key's
        $this->refused('update.bad_signature', new ModuleRelease($r->version, $r->file, $r->size, $r->sha256, [], 1, $r->sums, TestKey::sign($r->sums . ' ')), $zip);
        $e = null;
        try {
            (new Updater($this->tree->modules))->install($r, $zip, 1, '1.0.0'); // the real release key
        } catch (UpdateError $e) {
        }
        $this->assertSame('update.bad_signature', $e?->key);
        [$unsigned, $uzip] = ModuleTree::release('1.1.0', null, false);
        $this->refused('update.unsigned', $unsigned, $uzip);
        Signature::$backend = '';
        $this->refused('update.no_crypto', $r, $zip);
    }

    /** @return array<string,array{array<string,string>,string}> */
    public static function badZips(): array
    {
        $ok = ModuleTree::files('1.1.0');
        $missing = $ok;
        unset($missing['modules/addons/iptvos/iptvos.php']);
        return [
            'outside the module folders' => [$ok + ['modules/servers/other/x.php' => 'x'], 'update.bad_zip'],
            'up a folder' => [$ok + ['modules/servers/iptvos/../../x.php' => 'x'], 'update.bad_zip'],
            'a backslash' => [$ok + ['modules/servers/iptvos/a\\b.php' => 'x'], 'update.bad_zip'],
            'the WHMCS root' => [$ok + ['configuration.php' => 'x'], 'update.bad_zip'],
            'a module missing' => [$missing, 'update.bad_zip'],
            'another version inside' => [ModuleTree::files('1.2.0'), 'update.wrong_version'],
        ];
    }

    /**
     * @dataProvider badZips
     * @param array<string,string> $files
     */
    public function testRefusesZips(array $files, string $key): void
    {
        [$r, $zip] = ModuleTree::release('1.1.0', $files);
        $this->refused($key, $r, $zip);
    }

    public function testANotAZipIsRefused(): void
    {
        $zip = 'not a zip';
        $file = 'iptvos-whmcs-1.1.0.zip';
        $sums = hash('sha256', $zip) . '  ' . $file . "\n";
        $e = $this->refused('update.bad_zip', new ModuleRelease('1.1.0', $file, 9, hash('sha256', $zip), [], 1, $sums, TestKey::sign($sums)), $zip);
        $this->assertStringContainsString('not a zip', $e->text(Lang::get('en')));
    }

    public function testAFailedSwapPutsEverythingBack(): void
    {
        [$r, $zip] = ModuleTree::release('1.1.0');
        // the addon's backup name is taken by a file: its rename fails after the server module's
        file_put_contents($this->tree->modules . '/addons/' . Updater::BACKUP, 'in the way');
        $e = $this->refused('update.move_failed', $r, $zip);
        $this->assertSame(['from' => 'modules/addons/iptvos', 'to' => 'modules/addons/.iptvos-backup'], $e->vars);
        $this->assertSame("<?php // addon 1.0.0\n", $this->tree->read('addons/iptvos/iptvos.php'));
        $this->assertFalse($this->tree->exists('servers/' . Updater::STAGE));
        $this->assertFalse($this->tree->exists('addons/' . Updater::STAGE));
    }

    public function testWithoutTheManifestTheOldVersionGoesBack(): void
    {
        [$r1, $zip1] = ModuleTree::release('1.1.0');
        [$r2, $zip2] = ModuleTree::release('1.2.0');
        $u = $this->updater();
        $u->install($r1, $zip1, 1, '1.0.0');
        // the manifest cannot be written: the new version would not know its backup
        unlink($this->tree->modules . '/servers/' . Updater::MANIFEST);
        mkdir($this->tree->modules . '/servers/' . Updater::MANIFEST);
        try {
            $u->install($r2, $zip2, 1, '1.1.0');
            $this->fail('installed');
        } catch (UpdateError $e) {
            $this->assertSame(['update.write_failed', 'modules/servers/' . Updater::MANIFEST], [$e->key, $e->vars['path'] ?? null]);
        }
        $this->assertSame("<?php // server 1.1.0\n", $this->tree->read('servers/iptvos/iptvos.php'), 'the version before is back');
        $this->assertSame("<?php // addon 1.1.0\n", $this->tree->read('addons/iptvos/iptvos.php'));
        $this->assertSame("<?php // server 1.0.0\n", $this->tree->read('servers/' . Updater::BACKUP . '/iptvos.php'), 'and its backup');
        foreach (['servers', 'addons'] as $root) {
            $this->assertFalse($this->tree->exists($root . '/' . Updater::STAGE));
            $this->assertFalse($this->tree->exists($root . '/' . Updater::OLD));
        }
    }

    public function testAManifestThatCannotBeMarkedMigrated(): void
    {
        [$r, $zip] = ModuleTree::release('1.1.0');
        $u = $this->updater();
        $u->install($r, $zip, 1, '1.0.0');
        $manifest = $this->tree->modules . '/servers/' . Updater::MANIFEST;
        chmod($manifest, 0444);
        if (is_writable($manifest)) {
            chmod($manifest, 0644);
            $this->markTestSkipped('running as root: every file is writable');
        }
        try {
            $u->markMigrated();
            $this->fail('marked');
        } catch (UpdateError $e) {
            $this->assertSame('update.write_failed', $e->key);
        } finally {
            chmod($manifest, 0644);
        }
        $this->assertFalse($u->backup()['migrated'] ?? true);
    }

    public function testAStuckSwapSaysWhatToRename(): void
    {
        $e = new UpdateError('update.stuck', ['undo' => 'modules/servers/.iptvos-backup → modules/servers/iptvos'],
            new UpdateError('update.move_failed', ['from' => 'modules/addons/iptvos', 'to' => 'modules/addons/.iptvos-backup']));
        $this->assertSame('The module\'s folders are half moved: PHP could not rename modules/addons/iptvos to modules/addons/.iptvos-backup, and putting back what was renamed failed too. '
            . 'Rename modules/servers/.iptvos-backup → modules/servers/iptvos by hand; WHMCS may not load the module until then.', $e->text(Lang::get('en')));
    }

    public function testAFailedUpdateKeepsTheEarlierBackup(): void
    {
        [$r1, $zip1] = ModuleTree::release('1.1.0');
        [$r2, $zip2] = ModuleTree::release('1.2.0');
        $u = $this->updater();
        $u->install($r1, $zip1, 1, '1.0.0');
        // a file where the addon's stage goes: the stage cannot be written
        file_put_contents($this->tree->modules . '/addons/' . Updater::STAGE, 'in the way');
        try {
            $u->install($r2, $zip2, 1, '1.1.0');
            $this->fail('installed');
        } catch (UpdateError $e) {
            $this->assertSame('update.write_failed', $e->key);
        }
        $this->assertSame("<?php // server 1.1.0\n", $this->tree->read('servers/iptvos/iptvos.php'));
        $this->assertSame('1.0.0', $u->backup()['from'] ?? null, 'the backup of the update before is still there');
        $this->assertFalse($this->tree->exists('servers/' . Updater::STAGE), 'no stage is left');
    }

    public function testBlockers(): void
    {
        [$r] = ModuleTree::release('1.1.0');
        $u = $this->updater();
        $keys = static fn (array $b): array => array_map(static fn (UpdateError $e): string => $e->key, $b);
        $this->assertSame([], $u->blockers(new Available(1, $r, 1), true));
        $this->assertSame(['update.need_full_admin'], $keys($u->blockers(new Available(1, $r, 1), false)));
        $panelFirst = new ModuleRelease('1.1.0', $r->file, $r->size, $r->sha256, [], 3, $r->sums, $r->signature);
        $this->assertSame(['update.panel_first'], $keys($u->blockers(new Available(1, $panelFirst, 1), true)));
        $this->assertSame(['update.unsigned'], $keys($u->blockers(new Available(1, new ModuleRelease('1.1.0', $r->file, 1, $r->sha256), 1), true)));
        Signature::$backend = '';
        $this->assertSame(['update.no_crypto'], $keys($u->blockers(new Available(1, $r, 1), true)));
        Signature::$backend = null;

        chmod($this->tree->modules . '/servers/iptvos/lib', 0555);
        if (is_writable($this->tree->modules . '/servers/iptvos/lib')) {
            $this->markTestSkipped('running as root: every folder is writable');
        }
        $b = $u->blockers(new Available(1, $r, 1), true);
        $this->assertSame(['update.not_writable'], $keys($b));
        $this->assertSame('PHP cannot write to modules/servers/iptvos/lib', $b[0]->text(Lang::get('en')));
        chmod($this->tree->modules . '/servers/iptvos/lib', 0755);
    }

    public function testAMissingModuleFolder(): void
    {
        $this->tree->remove();
        mkdir($this->tree->modules . '/servers/iptvos', 0755, true);
        mkdir($this->tree->modules . '/addons', 0755, true);
        $this->assertSame(['modules/addons/iptvos (missing)'], $this->updater()->notWritable());
        $this->assertNull($this->updater()->backup());
    }

    public function testRemovesOnlyItsOwnFolders(): void
    {
        // a module folder named like the backup's parent is never deleted: only stage, backup and old are
        [$r, $zip] = ModuleTree::release('1.1.0');
        mkdir($this->tree->modules . '/servers/keep', 0755);
        file_put_contents($this->tree->modules . '/servers/keep/x', 'x');
        $this->updater()->install($r, $zip, 1, '1.0.0');
        $this->updater()->rollback();
        $this->assertTrue($this->tree->exists('servers/keep/x'));
    }

    public function testForWhmcs(): void
    {
        $u = Updater::forWhmcs();
        // lib/ is in modules/servers/iptvos: the modules folder is three up
        $this->assertSame([], array_filter($u->notWritable(), static fn (string $p): bool => str_contains($p, 'missing')));
    }
}
