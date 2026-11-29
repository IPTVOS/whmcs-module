<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Activity;
use IptvOs\Whmcs\DbActivityLog;
use IptvOs\Whmcs\Module;
use IptvOs\Whmcs\Whmcs;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/** modules/addons/iptvos (IPTV OS Manager) as WHMCS calls it. */
final class AddonTest extends TestCase
{
    protected function setUp(): void
    {
        Capsule::reset();
        DbActivityLog::forget();
        Whmcs::$version = '9.1.2';
    }

    protected function tearDown(): void
    {
        Whmcs::$version = null;
    }

    public function testConfig(): void
    {
        $c = iptvos_config();
        $this->assertSame('IPTV OS Manager', $c['name']);
        $this->assertSame(Module::VERSION, $c['version'], 'one version for both modules');
        $this->assertSame([], $c['fields']);
    }

    public function testActivateMakesTheTables(): void
    {
        $r = iptvos_activate();
        $this->assertSame('success', $r['status'], $r['description']);
        $this->assertTrue(Capsule::schema()->hasTable(Activity::TABLE));
        $this->assertSame('success', iptvos_activate()['status'], 'again: nothing to do');
        $this->assertSame(4, Capsule::schema()->creates, 'the activity, the mismatches, the import, the panels');
    }

    public function testActivateRefusesWhmcsBelow9(): void
    {
        Whmcs::$version = '8.13.6-release.1';
        $r = iptvos_activate();
        $this->assertSame('error', $r['status']);
        $this->assertSame('The IPTV OS module needs WHMCS 9.0 or newer; this is WHMCS 8.13.6-release.1.', $r['description']);
        $this->assertFalse(Capsule::schema()->hasTable(Activity::TABLE), 'nothing made');
    }

    public function testActivateReportsADatabaseError(): void
    {
        Capsule::$fail = new \RuntimeException('Access denied for user');
        $r = iptvos_activate();
        $this->assertSame(['status' => 'error', 'description' => 'IPTV OS Manager could not make its tables: Access denied for user'], $r);
    }

    public function testDeactivateKeepsTheTables(): void
    {
        iptvos_activate();
        $this->assertSame('success', iptvos_deactivate()['status']);
        $this->assertTrue(Capsule::schema()->hasTable(Activity::TABLE));
    }

    public function testUpgradeFromAnOlderVersion(): void
    {
        iptvos_upgrade(['version' => '0.9.0']);
        $this->assertTrue(Capsule::schema()->hasTable(Activity::TABLE));
        iptvos_upgrade(['version' => Module::VERSION]);
        $this->assertSame(4, Capsule::schema()->creates);
    }

    public function testOutput(): void
    {
        World::make();
        Capsule::$tables[Activity::TABLE][] = ['id' => 1, 'created_at' => '2026-11-29 08:00:00', 'action' => 'create', 'result' => 'success'];
        ob_start();
        iptvos_output(['modulelink' => 'addonmodules.php?module=iptvos']);
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('Panels reachable', $html, 'the dashboard');
        $this->assertStringNotContainsString('alert-danger', $html);
        $this->assertStringNotContainsString('<td>' . Module::VERSION . '</td>', $html, 'the status table is on the settings page');

        $_GET = ['page' => 'settings'];
        ob_start();
        iptvos_output(['modulelink' => 'addonmodules.php?module=iptvos']);
        $html = (string) ob_get_clean();
        $_GET = [];
        $this->assertStringContainsString('<td>' . Module::VERSION . '</td>', $html);
        $this->assertStringContainsString('9.1.2 – supported', $html);
        $this->assertStringContainsString('ready (1 entries)', $html);

        Whmcs::$version = '8.13.0';
        ob_start();
        iptvos_output([]);
        $this->assertStringContainsString('<div class="alert alert-danger">The IPTV OS module needs WHMCS 9.0 or newer; this is WHMCS 8.13.0.</div>', (string) ob_get_clean());
        Capsule::$schema = new \Illuminate\Database\Schema\Builder();
        $html = iptvos_addon_status(\IptvOs\Whmcs\Lang::get('de'));
        $this->assertStringContainsString('alert-danger', $html);
        $this->assertStringContainsString('fehlt: Addon deaktivieren und wieder aktivieren', $html);
        World::done();
    }

    public function testSendIsOnlyForRedirectsAndDownloads(): void
    {
        $this->assertFalse(iptvos_addon_send(new \IptvOs\Whmcs\Page('<p>x</p>')));
    }

    /**
     * WHMCS calls the addon's iptvos_<name> and the server module's
     * iptvos_<Name>; PHP ignores the case of function names, so loading both
     * (bootstrap.php) already proves none clash. This keeps the addon's
     * names its own: lower case, and none the server module may grow.
     */
    public function testFunctionNames(): void
    {
        $addon = self::functions(__DIR__ . '/../modules/addons/iptvos/iptvos.php');
        $server = self::functions(__DIR__ . '/../modules/servers/iptvos/iptvos.php');
        $this->assertSame(['iptvos_config', 'iptvos_activate', 'iptvos_deactivate', 'iptvos_upgrade', 'iptvos_output'], array_values(array_filter($addon, static fn (string $f): bool => !str_starts_with($f, 'iptvos_addon_'))));
        $this->assertSame([], array_values(array_intersect(array_map('strtolower', $addon), array_map('strtolower', $server))));
        // a server module may define ClientArea; an addon's clientarea would be the same function
        $this->assertNotContains('iptvos_clientarea', $addon);
    }

    /** @return list<string> */
    private static function functions(string $file): array
    {
        preg_match_all('/^function (\w+)\(/m', (string) file_get_contents($file), $m);
        return $m[1];
    }
}
