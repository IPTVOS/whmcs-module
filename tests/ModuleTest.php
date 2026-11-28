<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Module;
use IptvOs\Whmcs\Settings;
use PHPUnit\Framework\TestCase;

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
    }

    protected function tearDown(): void
    {
        Module::$transport = null;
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
        foreach (iptvos_AdminCustomButtonArray() + iptvos_ClientAreaCustomButtonArray() as $fn) {
            $this->assertTrue(function_exists('iptvos_' . $fn), $fn);
        }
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
}
