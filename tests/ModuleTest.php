<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Activity;
use IptvOs\Whmcs\DbActivityLog;
use IptvOs\Whmcs\Migrations;
use IptvOs\Whmcs\Module;
use IptvOs\Whmcs\Settings;
use IptvOs\Whmcs\Updates;
use IptvOs\Whmcs\Whmcs;
use PHPUnit\Framework\TestCase;
use WHMCS\Config\Setting;
use WHMCS\Database\Capsule;

/** iptvos.php as WHMCS calls it, with its $params. */
final class ModuleTest extends TestCase
{
    private FakePanel $panel;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
        Module::$transport = $this->panel;
        $GLOBALS['iptvos_test_log'] = [];
        $GLOBALS['iptvos_test_localapi'] = [];
        $GLOBALS['iptvos_test_localapi_answer'] = ['result' => 'success'];
        Capsule::reset();
        DbActivityLog::forget();
        Whmcs::$version = '9.0.1-release.1';
    }

    protected function tearDown(): void
    {
        Module::$transport = null;
        Whmcs::$version = null;
        Setting::$values = [];
        $_SESSION = [];
        $_POST = [];
        unset($_SERVER['REQUEST_METHOD']);
    }

    /** @return array<string,mixed> */
    private function params(array $over = []): array
    {
        return array_merge([
            'serviceid' => 501, 'username' => 'demo1234', 'password' => 'Pass#1234',
            'serverhostname' => 'panel.example.com', 'serversecure' => 'on', 'serverport' => '',
            'serveraccesshash' => 'ipk_modulekey_abcdef', 'serverpassword' => '', 'serverusername' => '',
            'configoption1' => '7', 'configoption2' => '0', 'configoption3' => '0', 'configoption4' => '0',
            'configoption5' => '12', 'configoption6' => 'line', 'configoption7' => 'whmcs', 'configoption8' => '',
            'configoptions' => [], 'customfields' => [], 'clientsdetails' => ['email' => 'jane@example.com'],
            'model' => new FakeModel('Annually'),
        ], $over);
    }

    public function testMetaDataAndConfigOptions(): void
    {
        $this->assertSame('IPTV OS', iptvos_MetaData()['DisplayName']);
        $opts = iptvos_ConfigOptions();
        $this->assertSame(array_keys(Settings::OPTIONS), array_keys($opts), 'configoption1…N are read in this order');
        $this->assertSame('iptvos_Packages', $opts['package']['Loader']);
        $this->assertTrue(function_exists($opts['package']['Loader']));
        $this->assertTrue(function_exists($opts['package_monthly']['Loader']));
        foreach (iptvos_AdminCustomButtonArray() + iptvos_ClientAreaAllowedFunctions() as $fn) {
            $this->assertTrue(function_exists('iptvos_' . $fn), $fn);
        }
    }

    public function testNewProductsTakeTheManagersDefaults(): void
    {
        $opts = iptvos_ConfigOptions();
        $this->assertSame(['line', 'whmcs'], [$opts['kind']['Default'], $opts['username_style']['Default']]);
        Capsule::$tables['tbladdonmodules'] = [
            ['module' => 'iptvos', 'setting' => 'mgr_line_kind', 'value' => 'mag'],
            ['module' => 'iptvos', 'setting' => 'mgr_username_style', 'value' => 'random'],
        ];
        $opts = iptvos_ConfigOptions();
        $this->assertSame(['mag', 'random'], [$opts['kind']['Default'], $opts['username_style']['Default']]);
    }

    public function testThePackageListIsKept(): void
    {
        $this->panel->on('GET /packages', 200, ['packages' => [['id' => 7, 'name' => 'Basic 30', 'duration_days' => 30, 'max_connections' => 1, 'credits' => 1, 'is_trial' => false, 'enabled' => true]]]);
        iptvos_Packages($this->params());
        iptvos_Packages($this->params());
        $this->assertCount(2, $this->panel->requests, 'without the addon: asked every time, nothing kept');
        $this->assertArrayNotHasKey('tbladdonmodules', Capsule::$tables);
        $this->panel->requests = [];
        Capsule::$tables['tbladdonmodules'] = [['module' => 'iptvos', 'setting' => 'version', 'value' => '1.0.0']];
        $first = iptvos_Packages($this->params());
        $this->assertSame(['7'], array_map('strval', array_keys($first)));
        $this->assertSame($first, iptvos_Packages($this->params()), 'kept ten minutes by default');
        $this->assertCount(1, $this->panel->requests);
        $this->assertNotSame($first, iptvos_PackagesOrNone($this->params()), 'with "none" it is its own list');
        $this->assertCount(2, $this->panel->requests);
        Capsule::$tables['tbladdonmodules'][] = ['module' => 'iptvos', 'setting' => 'mgr_package_cache', 'value' => '0'];
        iptvos_Packages($this->params());
        $this->assertCount(3, $this->panel->requests, '0 = ask every time');
    }

    public function testCreateAccount(): void
    {
        $this->panel->on('POST /lines', 201, line(42));
        $p = $this->params();
        $this->assertSame('success', iptvos_CreateAccount($p));
        $r = $this->panel->requests[0];
        $this->assertSame('https://panel.example.com/api/v1/lines', $r['url']);
        $this->assertSame('Bearer ipk_modulekey_abcdef', $r['headers']['Authorization']);
        $this->assertSame(12, $r['body']['package_id'], 'the annual package of an annual service');
        $this->assertSame('42', $p['model']->serviceProperties->get('Line ID'));
        // WHMCS' password has a "#", which the panel refuses: a new one went to the panel and to WHMCS
        $this->assertSame('UpdateClientProduct', $GLOBALS['iptvos_test_localapi'][0][0]);
        $this->assertSame($r['body']['password'], $GLOBALS['iptvos_test_localapi'][0][1]['servicepassword']);
        $log = $GLOBALS['iptvos_test_log'][0];
        $this->assertSame(['iptvos', 'create'], [$log[0], $log[1]]);
        $this->assertStringNotContainsString($r['body']['password'], $log[2]);
        $this->assertStringNotContainsString('ipk_modulekey_abcdef', $log[2] . $log[3]);
        $this->assertContains('ipk_modulekey_abcdef', $log[5]);
    }

    public function testKeyFromThePasswordField(): void
    {
        $this->panel->on('GET /ping', 200, ['api_version' => 1, 'scopes' => ['lines:read', 'lines:write', 'packages:read']]);
        $r = iptvos_TestConnection($this->params(['serveraccesshash' => '', 'serverpassword' => 'ipk_inpassword']));
        $this->assertTrue($r['success']);
        $this->assertSame('Bearer ipk_inpassword', $this->panel->requests[0]['headers']['Authorization']);
    }

    public function testMacFromConfigurableOption(): void
    {
        $this->panel->on('POST /lines', 201, line(43, ['kind' => 'mag']));
        iptvos_CreateAccount($this->params(['configoption6' => 'mag', 'configoptions' => ['MAC address' => '00:1A:79:00:00:01']]));
        $this->assertSame('00:1A:79:00:00:01', $this->panel->requests[0]['body']['mac']);
    }

    public function testLoaderError(): void
    {
        $this->panel->fail('GET /packages', 'scope_missing', 'The key lacks packages:read.', 403);
        $this->expectExceptionMessage('IPTV OS: The key lacks packages:read. [scope_missing]');
        iptvos_Packages($this->params());
    }

    public function testClientArea(): void
    {
        $p = $this->params();
        $p['model']->serviceProperties->save(['Line ID' => '42']);
        $this->panel->on('GET /lines/42', 200, line(42))->on('GET /lines/42/access', 200, ['kind' => 'line', 'server' => 'https://tv.example.com', 'password' => 'x', 'm3u_plus' => 'https://tv.example.com/get.php']);
        $r = iptvos_ClientArea($p);
        $this->assertSame('templates/overview.tpl', $r['tabOverviewModuleOutputTemplate']);
        $this->assertTrue(is_file(__DIR__ . '/../modules/servers/iptvos/' . $r['tabOverviewModuleOutputTemplate']));
        $this->assertSame(501, $r['templateVariables']['serviceid']);
        $this->assertSame('https://tv.example.com', $r['templateVariables']['server']);
    }

    public function testTestConnectionRefusesWhmcsBelow9(): void
    {
        Whmcs::$version = '8.13.6-release.1';
        $r = iptvos_TestConnection($this->params());
        $this->assertFalse($r['success']);
        $this->assertSame('The IPTV OS module needs WHMCS 9.0 or newer; this is WHMCS 8.13.6-release.1.', $r['error']);
        $this->assertSame([], $this->panel->requests, 'the panel is not asked');
    }

    public function testTestConnectionInTheAdminsLanguage(): void
    {
        Setting::$values['Language'] = 'german';
        $this->panel->on('GET /ping', 200, ['api_version' => 1, 'scopes' => ['lines:read']]);
        $r = iptvos_TestConnection($this->params());
        $this->assertSame('Dem API-Key fehlen die Berechtigungen lines:write, packages:read. Legen Sie im Panel einen Key mit der Vorlage „WHMCS / Provisioning“ an (Konto › API-Keys).', $r['error']);
    }

    /** With the addon's table, every module function leaves its activity. */
    public function testActivity(): void
    {
        (new Migrations(Capsule::schema()))->install();
        $_SESSION['adminid'] = 1;
        $this->panel->on('POST /lines', 201, line(42))
            ->fail('POST /lines/42/renew', 'insufficient_credits', 'Not enough credits.', 402);
        $p = $this->params(['serverid' => 3]);
        $this->assertSame('success', iptvos_CreateAccount($p));
        $this->assertSame('Not enough credits. [insufficient_credits]', iptvos_Renew($p));
        $rows = Capsule::$tables[Activity::TABLE];
        $this->assertCount(2, $rows);
        $this->assertSame(['create', 501, 3, 1, 'success', ''], [$rows[0]['action'], $rows[0]['service_id'], $rows[0]['server_id'], $rows[0]['admin_id'], $rows[0]['result'], $rows[0]['error_code']]);
        $this->assertStringStartsWith('whmcs:501:create:', (string) $rows[0]['idempotency_key']);
        $this->assertSame(['renew', 'error', 'insufficient_credits'], [$rows[1]['action'], $rows[1]['result'], $rows[1]['error_code']]);
        $this->assertStringStartsWith('whmcs:501:renew:', (string) $rows[1]['idempotency_key']);
    }

    public function testWithoutTheAddonNothingIsRecorded(): void
    {
        $this->panel->on('POST /lines/42/suspend', 200, line(42, ['status' => 'suspended']));
        $p = $this->params();
        $p['model']->serviceProperties->save(['Line ID' => '42']);
        $this->assertSame('success', iptvos_SuspendAccount($p));
        $this->assertArrayNotHasKey(Activity::TABLE, Capsule::$tables);
    }

    public function testEveryLifecycleFunction(): void
    {
        $p = $this->params();
        $p['model']->serviceProperties->save(['Line ID' => '42']);
        foreach (['suspend', 'unsuspend', 'renew', 'change-package', 'password'] as $a) {
            $this->panel->on('POST /lines/42/' . $a, 200, line(42));
        }
        $this->panel->on('DELETE /lines/42', 200, ['deleted' => true])->on('GET /lines/42', 200, line(42));
        $p['password'] = 'Pass1234';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['token'] = $GLOBALS['iptvos_test_token'];
        foreach (['iptvos_UnsuspendAccount', 'iptvos_ChangePackage', 'iptvos_ChangePassword', 'iptvos_SyncFromPanel', 'iptvos_ResetPassword', 'iptvos_TerminateAccount'] as $fn) {
            $this->assertSame('success', $fn($p), $fn);
        }
    }

    public function testResetPasswordOnlyFromTheForm(): void
    {
        $p = $this->params();
        $p['model']->serviceProperties->save(['Line ID' => '42']);
        $this->panel->on('POST /lines/42/password', 200, line(42));
        $_SERVER['REQUEST_METHOD'] = 'GET'; // WHMCS' button link, or a page elsewhere opening it
        $_POST = [];
        $this->assertStringContainsString('Reset password', iptvos_ResetPassword($p));
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['token'] = 'not-the-session-token';
        $this->assertStringContainsString('Reset password', iptvos_ResetPassword($p));
        $this->assertSame([], $this->panel->writes(), 'no new password');
        $_POST['token'] = $GLOBALS['iptvos_test_token'];
        $this->assertSame('success', iptvos_ResetPassword($p));
        $this->assertCount(1, $this->panel->writes());
    }

    public function testClientAreaInTheClientsLanguage(): void
    {
        $p = $this->params(['clientsdetails' => ['email' => 'jane@example.com', 'language' => 'turkish']]);
        $this->panel->on('GET /lines', 200, ['lines' => []]);
        $r = iptvos_ClientArea($p);
        $this->assertSame('Hat henüz kurulmadı.', $r['templateVariables']['error']);
        $this->assertSame('TV erişiminiz', $r['templateVariables']['lang']['title']);
    }

    public function testLabelsInTheAdminsLanguage(): void
    {
        $_SESSION['adminlang'] = 'spanish';
        $this->assertSame(['Sincronizar desde el panel' => 'SyncFromPanel'], iptvos_AdminCustomButtonArray());
        $opts = iptvos_ConfigOptions();
        $this->assertSame('Paquete (mensual)', $opts['package_monthly']['FriendlyName']);
        $this->assertSame('Caja MAG', $opts['kind']['Options']['mag']);
        $_SESSION = ['Language' => 'french'];
        $this->assertSame(['Réinitialiser le mot de passe' => 'ResetPassword'], iptvos_ClientAreaAllowedFunctions());
        $this->assertFalse(function_exists('iptvos_ClientAreaCustomButtonArray'), 'no GET link for Reset password');
    }

    public function testTestConnectionRecordsTheModuleUpdate(): void
    {
        $this->panel->on('GET /ping', 200, ['api_version' => 1, 'scopes' => ['lines:read', 'lines:write', 'packages:read'], 'whmcs_module' => UpdatesTest::module('9.0.0')]);
        $this->assertTrue(iptvos_TestConnection($this->params(['serverid' => 3]))['success']);
        $this->assertSame('9.0.0', (new Updates())->available()?->release->version);
    }

    public function testTestConnectionUpdateYourPanelFirst(): void
    {
        $this->panel->on('GET /ping', 200, ['api_version' => 0, 'scopes' => []]);
        $r = iptvos_TestConnection($this->params(['serverid' => 3]));
        $this->assertFalse($r['success']);
        $this->assertSame('Update your panel first: it speaks API v0, this module needs v1. Or use the module the panel offers (Account › API keys › WHMCS module).', $r['error']);
    }

    public function testAFailedTestConnectionCarriesTheUpdateNote(): void
    {
        $this->panel->on('GET /ping', 200, ['api_version' => 1, 'scopes' => ['lines:read', 'lines:write'], 'whmcs_module' => UpdatesTest::module('9.0.0')]);
        $r = iptvos_TestConnection($this->params(['serverid' => 3]));
        $this->assertFalse($r['success']);
        $this->assertStringStartsWith('The API key lacks the scopes packages:read.', $r['error']);
        $this->assertStringEndsWith(' – IPTV OS module 9.0.0 is available (you have ' . Module::VERSION . '). What\'s new', $r['error'], 'the note as plain text');
    }

    public function testAdminTabWithTheModuleUpdate(): void
    {
        $p = $this->params(['serverid' => 3]);
        $p['model']->serviceProperties->save(['Line ID' => '42']);
        $this->panel->on('GET /lines/42', 200, line(42))->on('GET /ping', 200, ['api_version' => 1, 'whmcs_module' => UpdatesTest::module('9.0.0')]);
        $f = iptvos_AdminServicesTabFields($p);
        $this->assertStringContainsString('IPTV OS module 9.0.0 is available', $f['Module update'] ?? '');
        $this->assertStringContainsString('href="addonmodules.php?module=iptvos"', $f['Module update'] ?? '');
        $this->assertSame('v1', $f['Panel API']);
        // a panel below the module's lowest API version
        $this->panel = new FakePanel();
        Module::$transport = $this->panel->on('GET /lines/42', 200, line(42))->on('GET /ping', 200, ['api_version' => 0]);
        Setting::$values = [];
        $f = iptvos_AdminServicesTabFields($p);
        $this->assertStringContainsString('Update your panel first', $f['Panel API']);
        $this->assertArrayNotHasKey('Module update', $f);
    }

    public function testAdminTab(): void
    {
        $p = $this->params();
        $this->assertSame(['Panel line' => 'None yet. &quot;Sync from panel&quot; finds a line whose external_ref is 501.'], iptvos_AdminServicesTabFields($p));
    }
}
