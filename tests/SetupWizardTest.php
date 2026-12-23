<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Client;
use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\SetupPage;
use IptvOs\Whmcs\SetupWhmcs;
use IptvOs\Whmcs\SetupWizard;
use PHPUnit\Framework\TestCase;
use WHMCS\Config\Setting;
use WHMCS\Database\Capsule;

/** The setup wizard of IPTV OS Manager, step by step, against WHMCS' tables in memory and a scripted panel. */
final class SetupWizardTest extends TestCase
{
    private const KEY = 'ipk_live_0123456789abcdef';
    private const LINK = 'addonmodules.php?module=iptvos';

    private FakePanel $panel;
    /** @var list<array{string,string}> base, key of every client the wizard made */
    private array $clients = [];
    private int $nextPid = 11;

    protected function setUp(): void
    {
        Capsule::reset();
        Setting::$values = ['SystemURL' => 'https://billing.example.com/'];
        $_SESSION = [];
        $GLOBALS['iptvos_test_localapi'] = [];
        $GLOBALS['iptvos_test_activity'] = [];
        $GLOBALS['iptvos_test_localapi_answers'] = [
            'EncryptPassword' => [['result' => 'success', 'password' => 'ENCRYPTED==']],
            'DecryptPassword' => [['result' => 'success', 'password' => self::KEY]],
        ];
        Capsule::$tables['tbladmins'] = [['id' => 1, 'roleid' => 1], ['id' => 2, 'roleid' => 2]];
        Capsule::$tables['tblcurrencies'] = [['id' => 1, 'code' => 'EUR', 'default' => 1]];
        $this->panel = new FakePanel();
        $this->clients = [];
        $this->nextPid = 11;
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        Setting::$values = [];
        $GLOBALS['iptvos_test_localapi_answers'] = [];
    }

    private function wizard(int $admin = 1): SetupWizard
    {
        return new SetupWizard(self::LINK, $admin, Lang::get('en'), function (string $base, string $key): Client {
            $this->clients[] = [$base, $key];
            return new Client($base, $key, $this->panel, null, 30, 0, static function (int $s): void {
            });
        });
    }

    private function get(string $step, int $admin = 1): string
    {
        $p = $this->wizard($admin)->handle(['page' => 'setup', 'step' => $step], []);
        $this->assertSame('', $p->redirect);
        return $p->html;
    }

    /** @param array<string,mixed> $post */
    private function post(string $step, string $do, array $post = [], int $admin = 1): SetupPage
    {
        return $this->wizard($admin)->handle(['page' => 'setup', 'step' => $step], ['iptvos_csrf' => SetupWizard::token(), 'do' => $do] + $post, 'POST');
    }

    /** @return array{string,string} the flash a redirect left: tone, text */
    private function flash(): array
    {
        $f = $_SESSION['iptvos_setup_flash'] ?? ['', ''];
        unset($_SESSION['iptvos_setup_flash']);
        return [(string) $f[0], (string) $f[1]];
    }

    /** @param array<string,mixed> $over */
    private function ping(array $over = []): array
    {
        return array_merge([
            'api_version' => 1, 'panel_version' => '1.1.0', 'account_id' => 7, 'username' => 'example-reseller', 'role' => 'reseller',
            'credits' => 1240, 'scopes' => ['lines:read', 'lines:write', 'packages:read', 'credits:read'], 'key_name' => 'WHMCS',
            'whmcs_module' => null, 'client_ip' => '203.0.113.24', 'allowed_ips' => ['203.0.113.24'],
        ], $over);
    }

    /** @return list<array<string,mixed>> */
    private static function packages(): array
    {
        return [
            ['id' => 1, 'name' => 'Basic · 1 month', 'duration_days' => 30, 'trial_hours' => null, 'max_connections' => 1, 'credits' => 10, 'is_trial' => false, 'enabled' => true],
            ['id' => 2, 'name' => 'Family · 12 months', 'duration_days' => 365, 'trial_hours' => null, 'max_connections' => 3, 'credits' => 180, 'is_trial' => false, 'enabled' => true],
            ['id' => 3, 'name' => 'Trial · 24 hours', 'duration_days' => 1, 'trial_hours' => 24, 'max_connections' => 1, 'credits' => 0, 'is_trial' => true, 'enabled' => true],
            ['id' => 4, 'name' => 'Event · 45 days', 'duration_days' => 45, 'trial_hours' => null, 'max_connections' => 0, 'credits' => 20, 'is_trial' => false, 'enabled' => true],
            ['id' => 5, 'name' => 'Old', 'duration_days' => 30, 'trial_hours' => null, 'max_connections' => 1, 'credits' => 5, 'is_trial' => false, 'enabled' => false],
        ];
    }

    /** @return list<array<string,mixed>> the AddProduct calls since the last look */
    private function addProducts(): array
    {
        $out = [];
        foreach ($GLOBALS['iptvos_test_localapi'] as [$cmd, $values]) {
            if ($cmd === 'AddProduct') {
                $out[] = $values;
            }
        }
        $GLOBALS['iptvos_test_localapi'] = [];
        return $out;
    }

    /** What WHMCS' AddProduct would have written: the rows of the calls (their pid from the answers). */
    private function materialize(array $calls): void
    {
        foreach ($calls as $c) {
            $row = ['id' => $this->nextPid++, 'gid' => $c['gid'], 'name' => $c['name'], 'hidden' => 1, 'servertype' => 'iptvos', 'servergroup' => $c['servergroupid'], 'welcomeemail' => 0];
            for ($i = 1; $i <= 8; $i++) {
                $row['configoption' . $i] = $c['configoption' . $i];
            }
            Capsule::$tables['tblproducts'][] = $row;
        }
    }

    private function answerAddProduct(int $n): void
    {
        $answers = [];
        for ($i = 0; $i < $n; $i++) {
            $answers[] = ['result' => 'success', 'pid' => $this->nextPid + $i];
        }
        $GLOBALS['iptvos_test_localapi_answers']['AddProduct'] = $answers;
    }

    private function connected(array $ping = []): void
    {
        $this->panel->on('GET /ping', 200, $this->ping($ping));
        $this->post('connect', 'connect', ['url' => 'panel.example.com', 'key' => self::KEY]);
        $this->flash();
    }

    private function withServer(): void
    {
        $this->connected();
        $this->post('server', 'server');
        $this->flash();
    }

    // ---- guards -------------------------------------------------------------------

    public function testFirstVisitShowsStepOne(): void
    {
        $this->assertTrue(SetupWizard::needed(), 'no IPTV OS server yet: the addon page opens the wizard');
        $html = $this->get('products');
        $this->assertStringContainsString('Connect your panel', $html, 'later steps need a connection first');
        $this->assertStringContainsString('aria-current="step">Connect', $html);
        $this->assertStringContainsString('name="iptvos_csrf" value="' . $_SESSION['iptvos_csrf'] . '"', $html);
        $this->assertStringContainsString('name="token" value="tok3n"', $html, 'WHMCS\' own token as well');
    }

    public function testAPostNeedsTheTokenAndAFullAdministrator(): void
    {
        $this->panel->on('GET /ping', 200, $this->ping());
        $p = $this->wizard()->handle(['step' => 'connect'], ['do' => 'connect', 'url' => 'panel.example.com', 'key' => self::KEY, 'iptvos_csrf' => 'forged'], 'POST');
        $this->assertSame(self::LINK . '&page=setup&step=connect', $p->redirect);
        $this->assertSame(['danger', 'The form has expired. Please try again.'], $this->flash());
        $p = $this->post('connect', 'connect', ['url' => 'panel.example.com', 'key' => self::KEY], 2);
        $this->assertSame(['danger', 'Only a Full Administrator can run the setup.'], $this->flash());
        $this->assertSame([], $this->panel->requests, 'nothing reached the panel');
        $this->assertArrayNotHasKey('iptvos_setup', $_SESSION);
    }

    // ---- 1 Connect ------------------------------------------------------------------

    public function testConnectShowsWhatThePanelSays(): void
    {
        $this->connected(['scopes' => ['lines:read', 'lines:write', 'packages:read', 'credits:read', 'account:admin'], 'allowed_ips' => ['203.0.113.0/24']]);
        $this->assertSame([['https://panel.example.com', self::KEY]], $this->clients, 'no scheme: https');
        $this->assertSame('ENCRYPTED==', $_SESSION['iptvos_setup']['key'], 'the session keeps the key encrypted');
        $this->assertStringNotContainsString(self::KEY, (string) json_encode($_SESSION));
        $html = $this->get('connect');
        $this->assertStringContainsString('<strong>example-reseller</strong> <span class="iptvos-muted">· Reseller</span>', $html);
        $this->assertStringContainsString('<strong>1,240</strong>', $html);
        $this->assertStringContainsString('<span class="iptvos-scope iptvos-scope--extra" title="Not needed by WHMCS">account:admin</span>', $html);
        $this->assertStringContainsString('account:admin is not used by the module.', $html);
        $this->assertStringContainsString('value="203.0.113.24"', $html, 'the address the panel saw');
        $this->assertStringContainsString('Works: the panel saw 203.0.113.24, and the key only allows its 1 listed address(es)', $html);
        $this->assertStringContainsString('storefront:write', $html, 'what the billing step will need');
        $this->assertStringContainsString('href="' . htmlspecialchars(self::LINK . '&page=setup&step=server') . '">Next: Server', $html);
        $this->assertStringNotContainsString(self::KEY, $html, 'the key is never on the page');
        $this->assertSame([], Capsule::$tables['tblservers'] ?? [], 'nothing saved in WHMCS yet');
    }

    public function testAnAddressWithoutHttpsIsWarnedAbout(): void
    {
        $this->connected();
        $this->assertStringNotContainsString('This address has no https', $this->get('connect'));
        $this->panel->on('GET /ping', 200, $this->ping());
        $this->post('connect', 'connect', ['url' => 'http://panel.example.com', 'key' => self::KEY]);
        $this->flash();
        $this->assertStringContainsString('This address has no https: WHMCS sends the API key unencrypted with every call', $this->get('connect'));
    }

    public function testAllowListResults(): void
    {
        $this->connected(['allowed_ips' => []]);
        $this->assertStringContainsString('The key works from any address. Add 203.0.113.24 to its allow-list.', $this->get('connect'));
        $this->panel = new FakePanel();
        $this->panel->on('GET /ping', 200, $this->ping(['allowed_ips' => ['198.51.100.7']]));
        $this->post('connect', 'recheck');
        $this->assertSame(['success', 'Checked again.'], $this->flash());
        $this->assertStringContainsString('which is not on the key&#039;s list', $this->get('connect'));
        $ping = $this->ping();
        unset($ping['allowed_ips'], $ping['client_ip']);
        $this->panel = new FakePanel();
        $this->panel->on('GET /ping', 200, $ping);
        $this->post('connect', 'recheck');
        $this->assertStringContainsString('Your panel does not report which address it saw yet', $this->get('connect'));
    }

    public function testConnectRefusesAKeyThatCannotProvision(): void
    {
        $this->connected(['scopes' => ['lines:read', 'packages:read'], 'api_version' => 1]);
        $html = $this->get('connect');
        $this->assertStringContainsString('The key lacks lines:write.', $html);
        $this->assertStringContainsString('<button class="btn btn-primary" disabled>Next: Server</button>', $html);
        $this->post('server', 'server');
        $this->assertSame(['danger', 'The key lacks lines:write. Create a key with the "WHMCS" preset and connect again.'], $this->flash());
        $this->assertSame([], Capsule::$tables['tblservers'] ?? []);
    }

    public function testConnectReportsThePanelsError(): void
    {
        $this->panel->fail('GET /ping', 'unauthorized', 'Invalid API key.', 401);
        $p = $this->post('connect', 'connect', ['url' => 'https://panel.example.com/', 'key' => 'wrong']);
        $this->assertSame(self::LINK . '&page=setup&step=connect', $p->redirect);
        $this->assertSame(['danger', 'Invalid API key. [unauthorized]'], $this->flash());
        $this->post('connect', 'connect', ['url' => '', 'key' => '']);
        $this->assertSame(['danger', 'Enter the panel address and the API key.'], $this->flash());
    }

    // ---- 2 Server -------------------------------------------------------------------

    public function testServerAndGroupAreMadeOnceAndUpdatedAfter(): void
    {
        $this->connected();
        $html = $this->get('server');
        $this->assertStringContainsString('Create</span><div class="iptvos-plan__what"><strong>Server &quot;IPTV OS – panel.example.com&quot;</strong>', $html);
        $this->assertStringContainsString('Create</span><div class="iptvos-plan__what"><strong>Server group &quot;IPTV OS&quot;</strong>', $html);
        $p = $this->post('server', 'server');
        $this->assertSame(self::LINK . '&page=setup&step=products', $p->redirect);
        $this->assertSame(['success', 'Server "IPTV OS – panel.example.com" is set up.'], $this->flash());
        $servers = Capsule::$tables['tblservers'];
        $this->assertCount(1, $servers);
        $this->assertSame(['iptvos', 'panel.example.com', 'ENCRYPTED==', '', 'on', 1], [$servers[0]['type'], $servers[0]['hostname'], $servers[0]['password'], $servers[0]['accesshash'], $servers[0]['secure'], $servers[0]['active']]);
        $this->assertSame([['id' => 1, 'name' => 'IPTV OS', 'filltype' => 1]], Capsule::$tables['tblservergroups']);
        $this->assertSame([['groupid' => 1, 'serverid' => 1]], Capsule::$tables['tblservergroupsrel']);
        $this->assertSame(1, SetupWhmcs::state()['server_id']);
        $this->assertFalse(SetupWizard::needed());

        // again, with an old Access Hash on the server: it is emptied, the key goes into the password
        Capsule::$tables['tblservers'][0]['accesshash'] = 'old-key';
        $html = $this->get('server');
        $this->assertStringContainsString('Update</span>', $html);
        $this->assertStringContainsString('Keep</span><div class="iptvos-plan__what"><strong>Server group &quot;IPTV OS&quot;</strong><small>Already there with 1 server(s)', $html);
        $this->post('server', 'server');
        $this->assertCount(1, Capsule::$tables['tblservers'], 'updated, not added');
        $this->assertSame('', Capsule::$tables['tblservers'][0]['accesshash']);
        $this->assertCount(1, Capsule::$tables['tblservergroupsrel']);
        $this->assertContains('IPTV OS Manager setup: server #1 for https://panel.example.com', $GLOBALS['iptvos_test_activity']);

        // WHMCS keeps the empty Port as 0: still the same panel, no second server
        Capsule::$tables['tblservers'][0]['port'] = 0;
        $this->assertSame('https://panel.example.com', SetupWhmcs::server(1)['base'] ?? '');
        $this->assertSame(1, SetupWhmcs::serverFor('https://panel.example.com')['id'] ?? 0);
        $html = $this->get('server');
        $this->assertStringContainsString('Update</span>', $html);
        $this->assertStringNotContainsString('Create</span><div class="iptvos-plan__what"><strong>Server &quot;', $html);
        $this->post('server', 'server');
        $this->assertCount(1, Capsule::$tables['tblservers'], 'updated, not added');
    }

    public function testASecondPanelGetsItsOwnServerInTheGroup(): void
    {
        $this->withServer();
        $this->panel->on('GET /ping', 200, $this->ping(['username' => 'eu-reseller']));
        $this->post('connect', 'connect', ['url' => 'http://eu.example.org:8080', 'key' => self::KEY]);
        $html = $this->get('server');
        $this->assertStringContainsString('Keep</span><div class="iptvos-plan__what"><strong>Server &quot;IPTV OS – panel.example.com&quot;</strong>', $html);
        $this->post('server', 'server');
        $this->assertCount(2, Capsule::$tables['tblservers']);
        $this->assertSame(['eu.example.org:8080', '', 0], [Capsule::$tables['tblservers'][1]['hostname'], Capsule::$tables['tblservers'][1]['secure'], Capsule::$tables['tblservers'][1]['active']]);
        $this->assertSame([['groupid' => 1, 'serverid' => 1], ['groupid' => 1, 'serverid' => 2]], Capsule::$tables['tblservergroupsrel']);
        $this->assertSame('http://eu.example.org:8080', SetupWhmcs::server(2)['base'] ?? '');

        // and on the next visit both are offered on step 1
        $_SESSION = [];
        $html = $this->get('connect');
        $this->assertStringContainsString('Panels already set up', $html);
        $this->assertStringContainsString('http://eu.example.org:8080', $html);
        $this->panel->on('GET /ping', 200, $this->ping());
        $this->post('connect', 'use_server', ['server' => 1]);
        $this->assertSame(['success', 'Connected to https://panel.example.com.'], $this->flash());
        $this->assertSame(1, $_SESSION['iptvos_setup']['server_id']);
    }

    // ---- 3 Products -------------------------------------------------------------------

    public function testOneProductPerPackage(): void
    {
        $this->withServer();
        $this->panel->on('GET /packages', 200, ['packages' => self::packages()]);
        $html = $this->get('products');
        $this->assertStringContainsString('Basic · 1 month', $html);
        $this->assertStringNotContainsString('>Old<', $html, 'disabled packages are not offered');
        $this->assertStringContainsString('<span data-iptvos-credits="180">180.00</span> EUR', $html, 'factor 1 until one is saved');
        $this->assertStringContainsString('free trial', $html);
        $this->assertStringContainsString('<span data-iptvos-credits="20">20.00</span> EUR <span class="iptvos-muted">one-time</span>', $html, '45 days is no WHMCS cycle');
        $this->assertStringContainsString('name="sell[]" value="3" aria-label="Sell Trial · 24 hours">', $html, 'trials are not ticked by default');

        $this->answerAddProduct(4);
        $p = $this->post('products', 'products', [
            'mode' => 'package', 'factor' => '0,5', 'sell' => ['1', '2', '3', '4', '5'],
            'name' => ['1' => 'Basic', '2' => 'Family 12', '3' => 'Trial', '4' => ''], 'kind' => ['2' => 'mag'],
        ]);
        $this->assertSame(self::LINK . '&page=setup&step=emails', $p->redirect);
        $this->assertSame(['success', '4 product(s) created, 0 updated, 5 custom field(s) added.'], $this->flash());
        $calls = $this->addProducts();
        $this->assertCount(4, $calls, 'the disabled package is not sold');
        [$basic, $family, $trial, $event] = $calls;
        $this->assertSame(['other', 1, 'Basic', true, 'recurring', 'payment', 'iptvos', 1], [$basic['type'], $basic['gid'], $basic['name'], $basic['hidden'], $basic['paytype'], $basic['autosetup'], $basic['module'], $basic['servergroupid']]);
        $this->assertSame([1 => ['monthly' => '5.00', 'quarterly' => '-1', 'semiannually' => '-1', 'annually' => '-1']], $basic['pricing']);
        $this->assertSame(['1', '', '', '', '', 'line', 'whmcs', ''], [$basic['configoption1'], $basic['configoption2'], $basic['configoption3'], $basic['configoption4'], $basic['configoption5'], $basic['configoption6'], $basic['configoption7'], $basic['configoption8']]);
        $this->assertSame([1 => ['monthly' => '-1', 'quarterly' => '-1', 'semiannually' => '-1', 'annually' => '90.00']], $family['pricing']);
        $this->assertSame('mag', $family['configoption6']);
        $this->assertSame(['free', 'order', [], 'on'], [$trial['paytype'], $trial['autosetup'], $trial['pricing'], $trial['configoption8']]);
        $this->assertSame(['Event · 45 days', 'onetime', [1 => ['monthly' => '10.00']]], [$event['name'], $event['paytype'], $event['pricing']], 'an empty name: the package\'s');
        $this->assertSame('IPTV', Capsule::$tables['tblproductgroups'][0]['name']);
        $this->assertSame('iptv', Capsule::$tables['tblproductgroups'][0]['slug']);
        $fields = array_map(static fn (array $f): array => [$f['relid'], $f['fieldname'], $f['adminonly'], $f['required'], $f['showorder']], Capsule::$tables['tblcustomfields']);
        $this->assertSame([[11, 'Line ID', 'on', '', ''], [12, 'Line ID', 'on', '', ''], [12, 'MAC address', '', 'on', 'on'], [13, 'Line ID', 'on', '', ''], [14, 'Line ID', 'on', '', '']], $fields);
        $this->assertSame(['pkg:1' => 11, 'pkg:2' => 12, 'pkg:3' => 13, 'pkg:4' => 14], SetupWhmcs::state()['products']);
        $this->assertSame(0.5, SetupWhmcs::state()['factor']);
        $this->assertSame('iptvos', Setting::$values['ModuleHooks'] ?? null, 'WHMCS loads the module\'s hooks.php (the welcome e-mail\'s access details)');

        // again: the products are updated (package, type, server group), nothing is added
        $this->materialize($calls);
        Capsule::$tables['tblproducts'][0]['name'] = 'Basic (renamed in WHMCS)';
        $html = $this->get('products');
        $this->assertStringContainsString('Update</span><div class="iptvos-plan__what"><strong>Product &quot;Basic (renamed in WHMCS)&quot;</strong>', $html);
        $this->assertStringContainsString('<span data-iptvos-credits="10">5.00</span> EUR', $html, 'the saved factor');
        $this->post('products', 'products', ['mode' => 'package', 'factor' => '0.5', 'sell' => ['1', '2'], 'kind' => ['1' => 'mag', '2' => 'mag']]);
        $this->assertSame(['success', '0 product(s) created, 2 updated, 1 custom field(s) added.'], $this->flash());
        $this->assertSame([], $this->addProducts());
        $this->assertSame(['mag', 'Basic (renamed in WHMCS)', 1], [Capsule::$tables['tblproducts'][0]['configoption6'], Capsule::$tables['tblproducts'][0]['name'], Capsule::$tables['tblproducts'][0]['hidden']]);
        $this->assertCount(6, Capsule::$tables['tblcustomfields'], 'Basic got its MAC field, nothing twice');
        $this->assertCount(1, Capsule::$tables['tblproductgroups']);
        $this->assertSame(['pkg:1' => 11, 'pkg:2' => 12, 'pkg:3' => 13, 'pkg:4' => 14], SetupWhmcs::state()['products'], 'the earlier products stay the wizard\'s');
    }

    public function testOneProductWithAPackagePerCycle(): void
    {
        $this->withServer();
        $this->panel->on('GET /packages', 200, ['packages' => self::packages()]);
        $html = $this->get('products');
        $this->assertStringContainsString('<option value="monthly" selected>Monthly</option>', $html, 'the cycle suggested by the duration');
        $this->post('products', 'products', ['mode' => 'cycle', 'factor' => '1', 'sell' => ['1', '2'], 'cycle' => ['1' => 'monthly', '2' => 'monthly']]);
        $this->assertSame(['danger', 'Only one package can be Monthly.'], $this->flash());
        $this->post('products', 'products', ['mode' => 'cycle', 'factor' => '1', 'sell' => ['3'], 'cycle' => ['3' => 'monthly']]);
        $this->assertSame(['danger', 'Choose a billing cycle for at least one ticked package.'], $this->flash(), 'a trial is no cycle');
        $this->post('products', 'products', ['mode' => 'cycle', 'factor' => 'x', 'sell' => ['1']]);
        $this->assertSame(['danger', 'The price factor must be a number such as 0.45.'], $this->flash());
        $this->assertSame([], $this->addProducts());

        $this->answerAddProduct(1);
        $this->post('products', 'products', ['mode' => 'cycle', 'factor' => '0.4', 'sell' => ['1', '2'], 'cycle' => ['1' => 'monthly', '2' => 'annually'], 'cycle_name' => 'IPTV Premium', 'cycle_kind' => 'line']);
        $this->assertSame(['success', '1 product(s) created, 0 updated, 1 custom field(s) added.'], $this->flash());
        $calls = $this->addProducts();
        $this->assertCount(1, $calls);
        $this->assertSame('IPTV Premium', $calls[0]['name']);
        $this->assertSame([1 => ['monthly' => '4.00', 'quarterly' => '-1', 'semiannually' => '-1', 'annually' => '72.00']], $calls[0]['pricing']);
        $this->assertSame(['1', '1', '', '', '2'], [$calls[0]['configoption1'], $calls[0]['configoption2'], $calls[0]['configoption3'], $calls[0]['configoption4'], $calls[0]['configoption5']]);
        $this->assertSame(['cycle' => 11], SetupWhmcs::state()['products']);

        $this->materialize($calls);
        $html = $this->get('products');
        $this->assertStringContainsString('Product &quot;IPTV Premium&quot;', $html);
        $this->assertStringContainsString('<option value="annually" selected>Annually</option>', $html, 'the product\'s own cycles');
    }

    // ---- decimal credits (api_version 2) ---------------------------------------------

    /** @return list<array<string,mixed>> packages of an api_version 2 panel: credits with one decimal place */
    private static function decimalPackages(): array
    {
        return [
            ['id' => 1, 'name' => 'Basic · 1 month', 'duration_days' => 30, 'trial_hours' => null, 'max_connections' => 1, 'credits' => 2.5, 'is_trial' => false, 'enabled' => true],
            ['id' => 2, 'name' => 'Paid trial', 'duration_days' => 1, 'trial_hours' => 24, 'max_connections' => 1, 'credits' => 0.5, 'is_trial' => true, 'enabled' => true],
            ['id' => 3, 'name' => 'Family · 12 months', 'duration_days' => 365, 'trial_hours' => null, 'max_connections' => 3, 'credits' => 24.9, 'is_trial' => false, 'enabled' => true],
        ];
    }

    private function connectedToApi2(): void
    {
        $this->connected(['api_version' => 2, 'credits' => 1240.5]);
        $this->post('server', 'server');
        $this->flash();
        $this->panel->on('GET /packages', 200, ['packages' => self::decimalPackages()]);
    }

    public function testAnApi2PanelShowsDecimalCredits(): void
    {
        $this->connected(['api_version' => 2, 'credits' => 1240.5]);
        $html = $this->get('connect');
        $this->assertStringContainsString('<strong>1,240.5</strong>', $html, 'the balance is not truncated');
        $this->assertStringContainsString('this module needs 1 or newer', $html, 'API 1 and 2 both work');
        $this->assertStringNotContainsString('Update your panel first', $html);
        $this->assertStringContainsString('href="' . htmlspecialchars(self::LINK . '&page=setup&step=server') . '">Next: Server', $html);
    }

    public function testAnApi1PanelStillWorksAndAnOlderOneIsRefused(): void
    {
        $this->connected(['api_version' => 1]);
        $this->assertStringNotContainsString('Update your panel first', $this->get('connect'));
        $this->post('server', 'server');
        $this->assertSame('success', $this->flash()[0]);

        $this->panel = new FakePanel();
        $this->panel->on('GET /ping', 200, $this->ping(['api_version' => 0]));
        $this->post('connect', 'recheck');
        $this->flash();
        $html = $this->get('connect');
        $this->assertStringContainsString('The panel&#039;s API is version 0; this module needs 1 or newer.', $html);
    }

    public function testPricesFromDecimalCredits(): void
    {
        $this->connectedToApi2();
        $html = $this->get('products');
        $this->assertStringContainsString('<td class="iptvos-num">2.5</td>', $html);
        $this->assertStringContainsString('<span data-iptvos-credits="2.5">2.50</span> EUR', $html, 'factor 1: 2.5 credits are 2.50, not 2');
        $this->assertStringContainsString('<span data-iptvos-credits="24.9">24.90</span> EUR', $html);

        // 2.5 credits × 3.996 = 9.99 €: WHMCS' own money price, to the cent
        $this->answerAddProduct(3);
        $this->post('products', 'products', ['mode' => 'package', 'factor' => '3.996', 'sell' => ['1', '2', '3']]);
        $this->assertSame('success', $this->flash()[0]);
        [$basic, $trial, $family] = $this->addProducts();
        $this->assertSame([1 => ['monthly' => '9.99', 'quarterly' => '-1', 'semiannually' => '-1', 'annually' => '-1']], $basic['pricing']);
        $this->assertSame([1 => ['monthly' => '-1', 'quarterly' => '-1', 'semiannually' => '-1', 'annually' => '99.50']], $family['pricing'], '24.9 × 3.996 = 99.5004');
        $this->assertSame(['free', 'on'], [$trial['paytype'], $trial['configoption8']], 'a trial product is free in WHMCS, whatever it costs the reseller');
    }

    public function testCyclePricesFromDecimalCredits(): void
    {
        $this->connectedToApi2();
        $this->answerAddProduct(1);
        $this->post('products', 'products', ['mode' => 'cycle', 'factor' => '3.996', 'sell' => ['1', '3'], 'cycle' => ['1' => 'monthly', '3' => 'annually']]);
        $this->assertSame('success', $this->flash()[0]);
        $calls = $this->addProducts();
        $this->assertSame([1 => ['monthly' => '9.99', 'quarterly' => '-1', 'semiannually' => '-1', 'annually' => '99.50']], $calls[0]['pricing']);
    }

    public function testATrialOfHalfACreditIsNotFree(): void
    {
        $this->connectedToApi2();
        Capsule::$tables['tblproducts'] = [];
        $this->assertStringContainsString('disabled title="The test order needs a free trial package in the panel."', $this->get('checklist'), '0.5 credit is not 0');
        $this->post('checklist', 'test');
        $this->assertSame(['warning', 'The test order needs a free trial package in the panel.'], $this->flash());
        $this->assertSame([], $this->panel->writes());

        $free = self::decimalPackages();
        $free[1]['credits'] = 0.0;
        $this->panel = new FakePanel();
        $this->panel->on('GET /packages', 200, ['packages' => $free]);
        $this->assertStringNotContainsString('The test order needs a free trial package', $this->get('checklist'), 'exactly 0 is free');
    }

    public function testProductsNeedATick(): void
    {
        $this->withServer();
        $this->panel->on('GET /packages', 200, ['packages' => self::packages()]);
        $this->post('products', 'products', ['mode' => 'package', 'factor' => '1', 'sell' => ['99']]);
        $this->assertSame(['danger', 'Tick at least one package.'], $this->flash());
    }

    // ---- 4 E-mails ----------------------------------------------------------------------

    public function testTheWelcomeEmailIsInstalledOnceInFiveLanguages(): void
    {
        $this->withServer();
        $this->panel->on('GET /packages', 200, ['packages' => self::packages()]);
        $this->answerAddProduct(2);
        $this->post('products', 'products', ['mode' => 'package', 'factor' => '1', 'sell' => ['1', '2']]);
        $this->materialize($this->addProducts());
        Capsule::$tables['tblproducts'][1]['welcomeemail'] = 77; // an admin's own choice
        $this->flash();

        $html = $this->get('emails');
        $this->assertStringContainsString('Create</span><div class="iptvos-plan__what"><strong>Product e-mail template &quot;IPTV access details&quot;</strong>', $html);
        $this->assertStringContainsString('Welcome e-mail of 1 product(s)', $html);
        $this->assertStringContainsString('<code>demo4821</code>', $html, 'the preview with sample data');
        $this->assertStringContainsString('<code>{$iptv_server}</code>', $html);
        $p = $this->post('emails', 'emails');
        $this->assertSame(self::LINK . '&page=setup&step=billing', $p->redirect);
        $this->assertSame(['success', 'The welcome e-mail is installed; 1 product(s) now send it.'], $this->flash());
        $rows = Capsule::$tables['tblemailtemplates'];
        $this->assertSame(['', 'german', 'turkish', 'french', 'spanish'], array_column($rows, 'language'));
        $this->assertSame(['product'], array_values(array_unique(array_column($rows, 'type'))));
        $this->assertSame('Ihre TV-Zugangsdaten', $rows[1]['subject']);
        $this->assertStringContainsString('{$service_username}', $rows[0]['message']);
        $this->assertStringNotContainsString('{$service_password}', $rows[0]['message'], 'no password in the e-mail');
        $this->assertSame([1, 77], array_column(Capsule::$tables['tblproducts'], 'welcomeemail'));

        // again: an edited template stays; a deleted language comes back
        Capsule::$tables['tblemailtemplates'][0]['subject'] = 'Edited';
        unset(Capsule::$tables['tblemailtemplates'][4]);
        Capsule::$tables['tblemailtemplates'] = array_values(Capsule::$tables['tblemailtemplates']);
        $html = $this->get('emails');
        $this->assertStringContainsString('Keep</span>', $html);
        $this->assertStringContainsString('Missing languages</strong><small>Español', $html);
        $this->post('emails', 'emails');
        $this->assertCount(5, Capsule::$tables['tblemailtemplates']);
        $this->assertSame('Edited', Capsule::$tables['tblemailtemplates'][0]['subject']);

        $this->post('emails', 'skip_emails');
        $this->assertSame(['info', 'E-mail step skipped.'], $this->flash());
    }

    // ---- 5 Billing ----------------------------------------------------------------------

    /** @param array<string,mixed> $over */
    private static function front(array $over = []): array
    {
        return array_merge([
            'id' => 3, 'name' => 'Main shop', 'slug' => 'main', 'status' => 'published', 'is_default' => true, 'external' => false,
            'url' => '', 'packages' => ['9' => 'https://other.example.com/buy/9'], 'renew_url' => '', 'panel_trials' => true,
            'panel_login' => 'readonly', 'open_orders' => 2,
        ], $over);
    }

    private function withProducts(): void
    {
        $this->withServer();
        $this->panel->on('GET /packages', 200, ['packages' => self::packages()]);
        $this->answerAddProduct(2);
        $this->post('products', 'products', ['mode' => 'package', 'factor' => '1', 'sell' => ['1', '2']]);
        $this->materialize($this->addProducts());
        $this->flash();
    }

    public function testBillingByWhmcsSetsTheStorefront(): void
    {
        $this->withProducts();
        $this->panel->on('GET /storefront/external-urls', 200, ['storefronts' => [self::front()]]);
        $html = $this->get('billing');
        $this->assertStringContainsString('Who bills your customers?', $html);
        $this->assertStringContainsString('https://billing.example.com/cart.php?a=add&amp;pid=11', $html);
        $this->assertStringContainsString('Event · 45 days</td><td>not sold in WHMCS · stays as it is', $html);
        $this->assertStringContainsString('https://billing.example.com/clientarea.php?action=services', $html);
        $this->assertStringContainsString('2 unpaid order(s) of the panel&#039;s checkout stay open', $html);

        $this->panel->on('PUT /storefront/external-urls', 200, self::front(['external' => true, 'panel_login' => 'off']));
        $p = $this->post('billing', 'billing', ['billing' => 'whmcs', 'storefront' => '3', 'panel_login' => 'off']);
        $this->assertSame(self::LINK . '&page=setup&step=checklist', $p->redirect);
        $this->assertSame(['success', 'Storefront "Main shop" now sells through WHMCS (2 order links).'], $this->flash());
        $put = array_values(array_filter($this->panel->writes(), static fn (array $r): bool => $r['method'] === 'PUT'));
        $this->assertCount(1, $put);
        $this->assertSame([
            'storefront_id' => 3, 'external' => true, 'url' => '',
            'packages' => ['1' => 'https://billing.example.com/cart.php?a=add&pid=11', '2' => 'https://billing.example.com/cart.php?a=add&pid=12', '9' => 'https://other.example.com/buy/9'],
            'renew_url' => 'https://billing.example.com/clientarea.php?action=services',
            'panel_login' => 'off', 'panel_trials' => false,
        ], $put[0]['body'], 'other packages keep their address; sign-in off ends the panel\'s trials');
        $this->assertStringStartsWith('whmcs-setup:storefront:', $put[0]['headers']['Idempotency-Key']);
        $this->assertSame('whmcs', SetupWhmcs::state()['billing']);
    }

    public function testBillingNeedsHttpsAndTheScope(): void
    {
        $this->withProducts();
        Setting::$values['SystemURL'] = 'http://billing.example.com/';
        $this->post('billing', 'billing', ['billing' => 'whmcs']);
        $this->assertSame(['danger', 'Set WHMCS\' System URL to its https:// address first (System Settings › General Settings).'], $this->flash());
        Setting::$values['SystemURL'] = 'https://billing.example.com';
        $this->panel->fail('GET /storefront/external-urls', 'forbidden', 'This key may not do that.', 403);
        $this->assertStringContainsString('The key lacks the scope storefront:write.', $this->get('billing'));
        $this->post('billing', 'billing', ['billing' => 'whmcs']);
        $this->assertSame('danger', $this->flash()[0]);
        $this->post('billing', 'billing', ['billing' => 'panel']);
        $this->assertSame(['info', 'Your panel keeps billing; the storefront is unchanged.'], $this->flash());
        $this->assertSame([], array_values(array_filter($this->panel->writes(), static fn (array $r): bool => $r['method'] === 'PUT')), 'the storefront was not touched');
        $this->assertSame('panel', SetupWhmcs::state()['billing']);
    }

    public function testBillingWithSeveralStorefrontsAsksWhich(): void
    {
        $this->withProducts();
        $this->panel->on('GET /storefront/external-urls', 200, ['storefronts' => [self::front(), self::front(['id' => 4, 'name' => 'Second'])]]);
        $this->assertStringContainsString('<option value="4">Second</option>', $this->get('billing'));
        $this->post('billing', 'billing', ['billing' => 'whmcs']);
        $this->assertSame(['danger', 'Choose the storefront.'], $this->flash());
    }

    // ---- 6 Checklist --------------------------------------------------------------------

    public function testChecklistTestOrderAndPublish(): void
    {
        $this->withProducts();
        $html = $this->get('checklist');
        $this->assertStringContainsString('Connected to https://panel.example.com', $html);
        $this->assertStringContainsString('2 product(s) in group &quot;IPTV&quot;', $html);
        $this->assertStringContainsString('2 hidden until you publish them', $html);
        $this->assertStringContainsString('Creates a line on &quot;Trial · 24 hours&quot;', $html);
        $this->assertStringContainsString('Publish 2 product(s)', $html);

        $this->panel->on('POST /lines', 201, line(9101, ['package_id' => 3]));
        $this->panel->on('DELETE /lines/9101', 200, ['deleted' => true]);
        $this->post('checklist', 'test');
        [$tone, $text] = $this->flash();
        $this->assertSame('success', $tone);
        $this->assertMatchesRegularExpression('/^Created line 9101 on "Trial · 24 hours" and deleted it again in \d+\.\d s\. No credits used\.$/', $text);
        $w = $this->panel->writes();
        $create = array_values(array_filter($w, static fn (array $r): bool => $r['method'] === 'POST'));
        $this->assertSame(3, $create[0]['body']['package_id']);
        $this->assertStringStartsWith('whmcs-setup-test-', $create[0]['body']['external_ref']);
        $this->assertSame('DELETE', end($w)['method']);
        $this->assertTrue(SetupWhmcs::state()['test']['ok']);

        $this->post('checklist', 'publish');
        $this->assertSame(['success', '2 product(s) are on sale now.'], $this->flash());
        $this->assertSame([0, 0], array_column(Capsule::$tables['tblproducts'], 'hidden'));
        $this->assertSame(0, Capsule::$tables['tblproductgroups'][0]['hidden']);
        $html = $this->get('checklist');
        $this->assertStringContainsString('Your 2 product(s) are on sale.', $html);
        $this->assertStringContainsString('Test order passed', $html);
        $this->assertStringContainsString('https://docs.iptv-os.com/en/api-and-whmcs', $html);
    }

    public function testATestOrderNeedsAFreeTrial(): void
    {
        $this->withServer();
        $this->panel->on('GET /packages', 200, ['packages' => [self::packages()[0]]]);
        Capsule::$tables['tblproducts'] = [];
        $this->assertStringContainsString('disabled title="The test order needs a free trial package in the panel."', $this->get('checklist'));
        $this->post('checklist', 'test');
        $this->assertSame(['warning', 'The test order needs a free trial package in the panel.'], $this->flash());
        $this->assertSame([], $this->panel->writes());
    }

    public function testATestLineThatIsNotDeletedIsReported(): void
    {
        $this->withProducts();
        $this->panel->on('POST /lines', 201, line(9102));
        $this->panel->fail('DELETE /lines/9102', 'internal_error', 'Database down.', 500);
        $this->post('checklist', 'test');
        $this->assertSame(['danger', 'Line 9102 was created but not deleted: Database down. [internal_error]. Delete it in the panel.'], $this->flash());
        $this->assertFalse(SetupWhmcs::state()['test']['ok']);
        $this->assertStringContainsString('iptvos-check__icon--fail', $this->get('checklist'));
    }

    // ---- small parts -----------------------------------------------------------------------

    public function testCyclesNumbersAndAddresses(): void
    {
        $this->assertSame('monthly', SetupWizard::cycleOf(30));
        $this->assertSame('quarterly', SetupWizard::cycleOf(90));
        $this->assertSame('semiannually', SetupWizard::cycleOf(180));
        $this->assertSame('annually', SetupWizard::cycleOf(365));
        $this->assertNull(SetupWizard::cycleOf(7));
        $this->assertSame(0.45, SetupWizard::number('0,45'));
        $this->assertSame(2.0, SetupWizard::number(' 2 '));
        $this->assertNull(SetupWizard::number('-1'));
        $this->assertNull(SetupWizard::number('1e3'));
        $this->assertNull(SetupWizard::number('5000'));
        $this->assertTrue(SetupWizard::ipAllowed('203.0.113.24', ['198.51.100.1', '203.0.113.0/24']));
        $this->assertTrue(SetupWizard::ipAllowed('203.0.113.24', ['203.0.113.24']));
        $this->assertTrue(SetupWizard::ipAllowed('203.0.113.24', ['203.0.112.0/23']));
        $this->assertFalse(SetupWizard::ipAllowed('203.0.114.1', ['203.0.112.0/23']));
        $this->assertTrue(SetupWizard::ipAllowed('2001:db8::5', ['2001:db8::/32']));
        $this->assertFalse(SetupWizard::ipAllowed('2001:db9::5', ['2001:db8::/32', '203.0.113.0/24']));
        $this->assertFalse(SetupWizard::ipAllowed('not-an-ip', ['0.0.0.0/0']));
        $this->assertFalse(SetupWizard::ipAllowed('203.0.113.24', ['203.0.113.0/40', 'junk']));
        $this->assertSame(['lines:write'], SetupWizard::missingScopes(['lines:read', 'packages:read', 'account:admin']));
    }

    public function testModuleHooksKeepsTheOtherModules(): void
    {
        Setting::$values['ModuleHooks'] = 'cpanel, plesk';
        $this->assertTrue(SetupWhmcs::loadModuleHooks());
        $this->assertSame('cpanel,plesk,iptvos', Setting::$values['ModuleHooks']);
        $this->assertFalse(SetupWhmcs::loadModuleHooks(), 'once');
        $this->assertSame('cpanel,plesk,iptvos', Setting::$values['ModuleHooks']);
        Setting::$values['ModuleHooks'] = '';
        $this->assertTrue(SetupWhmcs::loadModuleHooks());
        $this->assertSame('iptvos', Setting::$values['ModuleHooks']);
    }

    public function testTheAddonPageOpensTheWizardUntilAServerExists(): void
    {
        $_GET = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        iptvos_output(['modulelink' => self::LINK]);
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('Connect your panel', $html);
        $this->assertStringContainsString('iptvos-admin.css', $html);

        Capsule::$tables['tblservers'] = [['id' => 1, 'type' => 'iptvos', 'name' => 'IPTV OS – panel.example.com', 'hostname' => 'panel.example.com', 'secure' => 'on', 'port' => '']];
        ob_start();
        iptvos_output(['modulelink' => self::LINK]);
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('href="' . htmlspecialchars(self::LINK . '&page=setup') . '"><i class="fas fa-magic"></i> Run the setup</a>', $html);
        $this->assertStringNotContainsString('Connect your panel', $html);

        $_GET = ['page' => 'setup', 'step' => 'connect'];
        ob_start();
        iptvos_output(['modulelink' => self::LINK]);
        $this->assertStringContainsString('Panels already set up', (string) ob_get_clean());
        $_GET = [];
    }

    public function testActivateNamesTheSetup(): void
    {
        \IptvOs\Whmcs\Whmcs::$version = '9.1.2';
        $r = iptvos_activate();
        \IptvOs\Whmcs\Whmcs::$version = null;
        $this->assertStringEndsWith('Open Addons › IPTV OS Manager to run the setup.', $r['description']);
    }
}
