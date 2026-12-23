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
        $_SESSION = [];
        Whmcs::$version = null;
    }

    public function testConfig(): void
    {
        $c = iptvos_config();
        $this->assertSame('IPTV OS Manager', $c['name']);
        $this->assertSame(Module::VERSION, $c['version'], 'one version for both modules');
        $this->assertSame(['client_accent', 'client_powered', 'update_email'], array_keys($c['fields']), 'the client area\'s look, the update e-mail');
        $this->assertSame('yesno', $c['fields']['client_powered']['Type']);
        $this->assertSame('', $c['fields']['client_powered']['Default'], '"Powered by IPTV OS" is off by default');
        $this->assertSame('yesno', $c['fields']['update_email']['Type']);
    }

    public function testActivateMakesTheTables(): void
    {
        $r = iptvos_activate();
        $this->assertSame('success', $r['status'], $r['description']);
        $this->assertTrue(Capsule::schema()->hasTable(Activity::TABLE));
        $this->assertSame('success', iptvos_activate()['status'], 'again: nothing to do');
        $this->assertSame(4, Capsule::schema()->creates, 'the activity, the mismatches, the import, the panels');
    }

    public function testActivatePutsTheAddonInTheAddonsMenu(): void
    {
        Capsule::$tables['tbladmins'] = [['id' => 1, 'roleid' => 1]];
        $_SESSION['adminid'] = 1;
        try {
            $this->assertSame('success', iptvos_activate()['status']);
            $this->assertSame('a:1:{i:1;a:1:{s:6:"iptvos";s:15:"IPTV OS Manager";}}', \WHMCS\Config\Setting::$values['AddonModulesPerms'], 'Addons › IPTV OS Manager for the Full Administrator');
            $this->assertSame('1', Capsule::table('tbladdonmodules')->where('module', 'iptvos')->where('setting', 'access')->value('value'));

            // an admin adds Support Operator; an upgrade keeps it
            Capsule::$tables['tbladdonmodules'][0]['value'] = '1,3';
            \WHMCS\Config\Setting::$values['AddonModulesPerms'] = serialize([1 => ['iptvos' => 'IPTV OS Manager'], 3 => ['iptvos' => 'IPTV OS Manager']]);
            iptvos_upgrade(['version' => '1.0.0']);
            $this->assertSame('1,3', Capsule::$tables['tbladdonmodules'][0]['value']);

            // 1.0.0 activated without saving the Access Control: the upgrade fills the menu
            Capsule::$tables['tbladdonmodules'][0]['value'] = '';
            \WHMCS\Config\Setting::$values['AddonModulesPerms'] = 'a:0:{}';
            iptvos_upgrade(['version' => '1.0.0']);
            $this->assertSame('1', Capsule::$tables['tbladdonmodules'][0]['value']);
            $this->assertStringContainsString('"iptvos"', \WHMCS\Config\Setting::$values['AddonModulesPerms']);
        } finally {
            \WHMCS\Config\Setting::$values = [];
        }
    }

    public function testSidebar(): void
    {
        World::make();
        $_SESSION['adminid'] = 1;
        $_GET = ['page' => 'settings'];
        $html = iptvos_sidebar(['modulelink' => 'addonmodules.php?module=iptvos']);
        foreach (['<div class="sidebar-header"><i class="fas fa-tv"></i> IPTV OS Manager</div>', 'page=dashboard">', 'page=reconcile">', 'page=import">', 'page=activity">',
            '<li class="active"><a href="addonmodules.php?module=iptvos&amp;page=settings" style="font-weight:700"><i class="fas fa-fw fa-cog"></i> Settings</a></li>', 'page=setup"><i class="fas fa-fw fa-magic"></i> Run the setup',
            'update=status"><i class="fas fa-fw fa-cloud-download-alt"></i> Updates', 'href="https://docs.iptv-os.com/api-and-whmcs" target="_blank"'] as $want) {
            $this->assertStringContainsString($want, $html, $want);
        }
        $_GET = ['module' => 'iptvos', 'update' => 'status'];
        $this->assertStringContainsString('<li class="active"><a href="addonmodules.php?module=iptvos&amp;update=status" style="font-weight:700">', iptvos_sidebar([]));
        $_GET = ['module' => 'iptvos'];
        $this->assertStringContainsString('<li class="active"><a href="addonmodules.php?module=iptvos&amp;page=dashboard" style="font-weight:700">', iptvos_sidebar([]));
        Capsule::$tables['tblservers'] = [];
        $this->assertStringContainsString('<li class="active"><a href="addonmodules.php?module=iptvos&amp;page=setup" style="font-weight:700">', iptvos_sidebar([]), 'no server yet: the wizard is the page');
        $_GET = [];
        World::done();
    }

    public function testUpdatesPage(): void
    {
        World::make();
        $_REQUEST = ['update' => 'status'];
        try {
            ob_start();
            iptvos_output(['modulelink' => 'addonmodules.php?module=iptvos']);
            $html = (string) ob_get_clean();
        } finally {
            $_REQUEST = [];
            \WHMCS\Config\Setting::$values = [];
        }
        $this->assertStringContainsString('<h2>Updates</h2>', $html);
        $this->assertStringContainsString('<td>' . Module::VERSION . '</td>', $html, 'the status with the version');
        $this->assertStringNotContainsString('is available', $html);
        World::done();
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
        $this->assertStringContainsString('Panels reachable', $html, 'World has servers: the dashboard, not the setup wizard');
        $this->assertStringContainsString('href="addonmodules.php?module=iptvos&amp;page=setup"', $html, 'the wizard stays one click away');
        $this->assertStringNotContainsString('alert-danger', $html);
        $this->assertStringContainsString('<td>' . Module::VERSION . '</td>', $html, 'the status table below every page');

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
        $this->assertStringContainsString('<td>0.9.0</td>', iptvos_addon_status(\IptvOs\Whmcs\Lang::get('en'), null, '0.9.0'), 'after a roll-back: the version on disk');
        $this->assertStringContainsString('fehlt: Addon deaktivieren und wieder aktivieren', $html);
        World::done();
    }

    public function testSendIsOnlyForRedirectsAndDownloads(): void
    {
        $this->assertFalse(iptvos_addon_send(new \IptvOs\Whmcs\Page('<p>x</p>')));
        $this->assertFalse(iptvos_addon_send(new \IptvOs\Whmcs\Page(redirect: 'javascript:alert(1)')), 'no javascript: link, not even in the fallback');
    }

    public function testOutputWithAnUpdate(): void
    {
        iptvos_activate();
        Capsule::$tables['tblservers'] = [['id' => 3, 'name' => 'Main', 'type' => 'iptvos', 'disabled' => 0, 'hostname' => 'panel.example.com', 'secure' => 'on', 'port' => '', 'accesshash' => 'ipk_k', 'password' => '']];
        $panel = (new FakePanel())->on('GET /ping', 200, ['api_version' => 1, 'whmcs_module' => UpdatesTest::module('9.0.0')]);
        Module::$transport = $panel;
        try {
            ob_start();
            iptvos_output(['modulelink' => 'addonmodules.php?module=iptvos']);
            $html = (string) ob_get_clean();
        } finally {
            Module::$transport = null;
            \WHMCS\Config\Setting::$values = [];
        }
        $this->assertStringContainsString('IPTV OS module 9.0.0 is available (you have ' . Module::VERSION . ').', $html);
        $this->assertStringContainsString('Update by hand', $html, 'no admin logged in: by hand');
        $this->assertStringContainsString('<td>' . Module::VERSION . '</td>', $html, 'and the status below');
    }

    public function testHooks(): void
    {
        $hooks = $GLOBALS['iptvos_test_hooks'];
        $this->assertCount(1, $hooks['AdminHomeWidgets'] ?? []);
        $this->assertCount(1, $hooks['DailyCronJob'] ?? []);
        $widget = $hooks['AdminHomeWidgets'][0]();
        $this->assertInstanceOf(\WHMCS\Module\AbstractWidget::class, $widget);
        $this->assertSame('IPTV OS', $widget->title());
        $this->assertStringContainsString('may not see IPTV OS Manager', $widget->generateOutput($widget->getData()), 'no admin logged in');
        Capsule::$tables['tbladmins'] = [['id' => 1, 'roleid' => 1]];
        $_SESSION['adminid'] = 1;
        $html = $widget->generateOutput($widget->getData());
        $this->assertStringContainsString('No WHMCS server uses the IPTV OS module yet.', $html, 'no server in WHMCS');
        $this->assertStringNotContainsString('is available', $html);

        // the daily cron: asks the panel, and e-mails once when the addon's setting is on
        Capsule::$tables['tblservers'] = [['id' => 3, 'name' => 'Main', 'type' => 'iptvos', 'disabled' => 0, 'hostname' => 'panel.example.com', 'secure' => 'on', 'port' => '', 'accesshash' => 'ipk_k', 'password' => '']];
        Capsule::$tables['tbladdonmodules'] = [['module' => 'iptvos', 'setting' => 'update_email', 'value' => '']];
        Module::$transport = (new FakePanel())->on('GET /ping', 200, ['api_version' => 1, 'whmcs_module' => UpdatesTest::module('9.0.0')]);
        $GLOBALS['iptvos_test_localapi'] = [];
        $GLOBALS['iptvos_test_localapi_answer'] = ['result' => 'success'];
        try {
            $hooks['DailyCronJob'][0]();
            $this->assertSame([], $GLOBALS['iptvos_test_localapi'], 'the setting is off');
            Capsule::$tables['tbladdonmodules'][0]['value'] = 'on';
            $hooks['DailyCronJob'][0]();
            $hooks['DailyCronJob'][0]();
            $this->assertSame(['SendAdminEmail'], array_column($GLOBALS['iptvos_test_localapi'], 0), 'one e-mail per version');
            $this->assertStringContainsString('9.0.0 is available', $widget->generateOutput($widget->getData()));
            Capsule::$fail = new \RuntimeException('down');
            $hooks['DailyCronJob'][0](); // a failing database does not stop the cron
        } finally {
            Module::$transport = null;
            \WHMCS\Config\Setting::$values = [];
        }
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
        $this->assertSame(['iptvos_config', 'iptvos_activate', 'iptvos_deactivate', 'iptvos_upgrade', 'iptvos_output', 'iptvos_sidebar'], array_values(array_filter($addon, static fn (string $f): bool => !str_starts_with($f, 'iptvos_addon_'))));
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
