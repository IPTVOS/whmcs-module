<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Activity;
use IptvOs\Whmcs\Csrf;
use IptvOs\Whmcs\Health;
use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\Manager;
use IptvOs\Whmcs\ManagerSettings;
use IptvOs\Whmcs\Module;
use IptvOs\Whmcs\Mismatch;
use IptvOs\Whmcs\Mismatches;
use IptvOs\Whmcs\Page;
use IptvOs\Whmcs\Slots;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/** The addon's pages and their actions (Manager::handle). */
final class ManagerTest extends TestCase
{
    private FakePanel $panel;
    private const LINK = 'addonmodules.php?module=iptvos';

    protected function setUp(): void
    {
        $this->panel = World::make();
        $this->panel->on('GET /ping', 200, World::ping());
        $this->panel->on('GET /credits', 200, ['credits' => 1240, 'credits_low_at' => 200]);
    }

    protected function tearDown(): void
    {
        Slots::$tabs = [];
        World::done();
    }

    private function manager(int $admin = 1, string $lang = 'en'): Manager
    {
        $_SESSION['adminid'] = $admin;
        return new Manager(self::LINK, $admin, Lang::get($lang));
    }

    private function get(array $q = [], int $admin = 1): string
    {
        $page = $this->manager($admin)->handle($q, []);
        $this->assertSame('', $page->redirect);
        return $page->html;
    }

    /** @param array<string,mixed> $post */
    private function post(array $post, array $q = [], int $admin = 1): Page
    {
        $m = $this->manager($admin);
        return $m->handle($q, $post + ['iptvos_csrf' => Csrf::token()], 'POST');
    }

    private function flash(): string
    {
        $f = $_SESSION['iptvos_flash'] ?? ['', ''];
        return $f[0] . ': ' . $f[1];
    }

    private function seed(): void
    {
        World::service(501, 1, 'Active', 'demo1234', 42);
        World::service(502, 1, 'Suspended', 'demo502', 43);
        World::service(503, 1, 'Active', 'demo503', 44);
        Mismatches::replace(1, [
            new Mismatch('status', 'status:502', 502, 43, 'suspend', ['service' => '#502 · Alex Moreno', 'product' => 'Basic', 'whmcs' => 'Suspended', 'panel' => 'active', 'line' => 43, 'username' => 'demo502']),
            new Mismatch('package', 'package:503', 503, 44, 'change_package', ['service' => '#503', 'want' => 9, 'have' => 7, 'have_name' => 'Basic 30']),
            new Mismatch('charge', 'charge:9', 501, 42, '', ['order' => 9, 'order_status' => 'paid', 'amount' => 900, 'currency' => 'EUR', 'at' => '2026-11-20', 'method' => 'btcpay'], 9),
            new Mismatch('no_service', 'no_service:80', 0, 80, 'import', ['line' => 80, 'username' => 'x', 'ref' => '9999', 'why' => 'missing']),
            new Mismatch('expiry', 'expiry:501', 501, 42, 'renew', ['due' => '2027-01-12', 'expires' => '2026-12-12']),
            new Mismatch('no_line', 'no_line:504', 504, 0, 'create', ['why' => 'never']),
            new Mismatch('link', 'link:505', 505, 45, '', ['why' => 'other_ref', 'ref' => '777']),
        ]);
        ManagerSettings::setState('last_run', ['at' => '2026-11-29 03:00:00', 'panels' => [1 => ['name' => 'Main', 'ok' => true, 'error' => '', 'count' => 7], 2 => ['name' => 'eu.example.org', 'ok' => false, 'error' => 'Invalid API key. [unauthorized]', 'count' => 0]]]);
        Capsule::$tables[Activity::TABLE][] = ['id' => 1, 'created_at' => '2026-11-29 08:41:00', 'action' => 'create', 'service_id' => 501, 'server_id' => 1, 'admin_id' => null,
            'result' => 'error', 'error_code' => 'insufficient_credits', 'message' => 'Not enough credits. [insufficient_credits]', 'idempotency_key' => 'whmcs:501:create:1', 'duration_ms' => 120];
        Capsule::$tables[Activity::TABLE][] = ['id' => 2, 'created_at' => '2026-11-29 08:50:00', 'action' => 'renew', 'service_id' => 503, 'server_id' => 1, 'admin_id' => null,
            'result' => 'success', 'error_code' => '', 'message' => '', 'idempotency_key' => 'whmcs:503:renew:70', 'duration_ms' => 80];
    }

    public function testDashboard(): void
    {
        $this->seed();
        $html = $this->get();
        foreach ([
            'iptvos-admin.css', 'IPTV OS Manager', 'Module ' . Module::VERSION . ' · 3 panels', '<li class="active"><a href="addonmodules.php?module=iptvos&amp;page=dashboard">',
            'Reconciliation <span class="badge">7</span>', 'Panels reachable', '2 / 2', 'Lowest credit balance', '1,240', 'alert below 200',
            'Open mismatches', 'last check 03:00', '>2<', 'Active services', '1 suspended',
            'panel.example.com · example-reseller · reseller', 'Reachable', 'WHMCS preset', '203.0.113.24', 'insufficient_credits',
            'Disabled in WHMCS', 'Daily on the WHMCS cron', 'Run now', 'Fix selected', 'Suspend in panel', 'Change package…', 'Mark reviewed',
            'Panel charge on WHMCS line', 'Panel order 9 (paid, 9.00 EUR, btcpay) on 2026-11-20', 'Recent activity', 'whmcs:503:renew:70',
        ] as $want) {
            $this->assertStringContainsString($want, $html, $want);
        }
        $this->assertStringContainsString('name="iptvos_csrf"', $html);
        $this->assertStringContainsString('The API key of Main, Old is in Access Hash, which WHMCS keeps unencrypted.', $html, 'eu.example.org has it in Password');
        $this->assertStringContainsString('value="fix:', $html);
        $this->assertStringContainsString('onclick="return confirm(', $html, 'a fix that may charge asks first');
        $this->assertStringNotContainsString('alert-', explode('iptvos-kpis', $html)[0], 'no flash');
        $this->assertStringNotContainsString('<script', $html);
        $this->assertSame(1, substr_count($html, 'iptvos-kpis'));
    }

    public function testDashboardWithoutPanels(): void
    {
        Capsule::$tables['tblservers'] = [];
        $html = $this->get();
        $this->assertStringContainsString('No WHMCS server uses the IPTV OS module yet.', $html);
        $this->assertStringContainsString('The reconciliation has not run yet.', $html);
        $this->assertStringContainsString('No activity yet.', $html);
    }

    public function testHeaderOfOnePanel(): void
    {
        Capsule::$tables['tblservers'] = array_slice(Capsule::$tables['tblservers'], 0, 1);
        $this->assertStringContainsString('Module ' . Module::VERSION . ' · 1 panel<', $this->get());
        $this->assertStringContainsString('Modul ' . Module::VERSION . ' · 1 Panel<', $this->manager(1, 'de')->handle([], [])->html);
    }

    public function testDashboardOfAPanelThatIsDownOrLow(): void
    {
        \IptvOs\Whmcs\Module::$transport = (new FakePanel())
            ->on('GET /ping', 200, World::ping(['scopes' => ['lines:read', 'lines:write', 'packages:read', 'credits:read', 'account:admin', 'storefront:write'], 'allowed_ips' => []]))
            ->on('GET /credits', 200, ['credits' => 96, 'credits_low_at' => 150]);
        Health::keep(2, ['server_id' => 2, 'ok' => false, 'error' => 'Invalid API key', 'error_code' => 'unauthorized', 'latency_ms' => 40, 'checked_at' => '2026-11-29 08:59:00']);
        $html = $this->get();
        foreach (['Unreachable', 'unauthorized', 'Invalid API key', '1 / 2', '1 scope too many', 'Not needed by WHMCS: account:admin', 'any address', 'Limit it to this WHMCS server: 203.0.113.24', 'iptvos-meter--low', 'iptvos-kpi--warn', 'iptvos-kpi--danger'] as $want) {
            $this->assertStringContainsString($want, $html, $want);
        }
    }

    public function testDashboardWithDecimalCredits(): void
    {
        Capsule::$tables['tblservers'] = array_slice(Capsule::$tables['tblservers'], 0, 1);
        \IptvOs\Whmcs\Module::$transport = (new FakePanel())
            ->on('GET /ping', 200, World::ping(['api_version' => 2]))
            ->on('GET /credits', 200, ['credits' => 1240.5, 'credits_low_at' => 2.5]);
        $html = $this->get();
        foreach (['<div class="iptvos-kpi__value">1,240.5</div>', 'alert below 2.5', '<strong>1,240.5</strong>', '<td>v2</td>'] as $want) {
            $this->assertStringContainsString($want, $html, $want);
        }
        $this->assertStringNotContainsString('update the panel', $html, 'API 2 is this module\'s');
        $this->assertStringContainsString('name="credit_alert" type="number" min="0" max="10000000" step="0.1"', $this->get(['page' => 'settings']));
    }

    public function testReconcilePage(): void
    {
        $this->seed();
        $html = $this->get(['page' => 'reconcile']);
        foreach (['The last run could not read eu.example.org: Invalid API key. [unauthorized]', 'No service', 'Linked to WHMCS service #9999, which does not exist.',
            'Create in panel…', 'Renew in panel…', 'The saved line belongs to WHMCS service #777.', 'Show reviewed', 'Services', 'demo1234',
            'Sync from panel', 'Resend welcome e-mail', 'Reset password', 'Page 1 of 1 · 3 in all', 'name="services[]"', 'Import'] as $want) {
            $this->assertStringContainsString($want, $html, $want);
        }
        $this->assertStringNotContainsString('All 7 mismatches', $html, 'the full list');
        $this->assertStringContainsString('<span class="iptvos-diff__side">Due</span> 2027-01-12', $html);
        $status = $this->get(['page' => 'reconcile', 'kind' => 'status']);
        $this->assertStringNotContainsString('Panel charge on WHMCS line</span>', $status);
        $this->assertStringContainsString('<span class="iptvos-diff__side">WHMCS</span> Suspended', $status);
        $this->assertStringContainsString('class="btn btn-primary btn-sm" href="addonmodules.php?module=iptvos&amp;page=reconcile&amp;kind=status"', $status);
        $this->assertStringContainsString('demo503', $this->get(['page' => 'reconcile', 'q' => 'demo503']));
        $this->assertStringContainsString('No services found.', $this->get(['page' => 'reconcile', 'q' => 'nobody']));
    }

    public function testServicesArePaged(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            World::service(1000 + $i, 1, 'Active', 'p' . $i);
        }
        $first = $this->get(['page' => 'reconcile']);
        $this->assertStringContainsString('Page 1 of 2 · 60 in all', $first);
        $this->assertStringContainsString('p=2', $first);
        $second = $this->get(['page' => 'reconcile', 'p' => '2']);
        $this->assertStringContainsString('#1051', $second);
        $this->assertStringNotContainsString('#1001 ', $second);
        $this->assertStringContainsString('p=1', $second);
    }

    public function testRolesShapeThePages(): void
    {
        $this->seed();
        $html = $this->get(['page' => 'reconcile'], 2);
        $this->assertStringNotContainsString('Fix selected', $html, 'a Sales Operator sees, but may not fix');
        $this->assertStringNotContainsString('name="services[]"', $html);
        $this->assertStringNotContainsString('Run now', $html);
        $this->assertStringContainsString('may not import lines', $this->get(['page' => 'import'], 2));
        $settings = $this->get(['page' => 'settings'], 2);
        $this->assertStringContainsString('Only Full Administrators can change these settings.', $settings);
        $this->assertStringContainsString(' disabled', $settings);
        $this->assertStringNotContainsString('<form', $settings);
        foreach (['run', 'fix:1', 'review_selected', 'bulk', 'sso', 'test'] as $do) {
            $this->post(['do' => $do], [], 2);
            $this->assertSame('danger: Your admin role may not run fixes and bulk actions (IPTV OS Manager › Settings).', $this->flash(), $do);
        }
        foreach (['import_scan', 'import_run', 'import_discard'] as $do) {
            $this->post(['do' => $do], [], 2);
            $this->assertStringContainsString('may not import', $this->flash(), $do);
        }
        $this->post(['do' => 'settings'], ['page' => 'settings'], 2);
        $this->assertSame('danger: Only Full Administrators can change these settings.', $this->flash());
    }

    public function testPostNeedsTheToken(): void
    {
        $this->seed();
        $p = $this->manager()->handle(['page' => 'reconcile', 'kind' => 'status'], ['do' => 'run', 'iptvos_csrf' => 'forged'], 'POST');
        $this->assertSame('addonmodules.php?module=iptvos&page=reconcile', $p->redirect);
        $this->assertSame('danger: The form has expired. Open the page again and repeat the action.', $this->flash());
        $this->assertSame([], $this->panel->requests, 'nothing ran');
        $this->post(['do' => 'nonsense']);
        $this->assertSame('danger: Unknown action.', $this->flash());
    }

    public function testFlashIsShownOnce(): void
    {
        $this->post(['do' => 'review_selected', 'ids' => []]);
        $html = $this->get();
        $this->assertStringContainsString('<div class="alert alert-success" role="status">0 marked reviewed.</div>', $html);
        $this->assertStringNotContainsString('marked reviewed', $this->get());
        $_SESSION['iptvos_flash'] = ['weird', '<b>x</b>'];
        $this->assertStringContainsString('alert-info" role="status">&lt;b&gt;x&lt;/b&gt;', $this->get());
    }

    public function testRunNow(): void
    {
        World::service(501, 1, 'Suspended', 'demo1234', 42);
        World::lines($this->panel, [line(42)]);
        $p = $this->post(['do' => 'run']);
        $this->assertSame('addonmodules.php?module=iptvos&page=dashboard', $p->redirect);
        // one fake answers for both panels: on the second, line 42 belongs to a service on the first
        $this->assertSame('success: Reconciliation done: 2 open mismatches.', $this->flash());
        \IptvOs\Whmcs\Module::$transport = (new FakePanel())->fail('GET /lines', 'unauthorized', 'Invalid API key', 401);
        $this->post(['do' => 'run']);
        $this->assertSame('warning: Reconciliation ran, but some panels did not answer: eu.example.org: Invalid API key. [unauthorized]; Main: Invalid API key. [unauthorized]', $this->flash());
    }

    public function testFixAndReview(): void
    {
        $this->seed();
        $status = Mismatches::list('status')[0];
        $this->panel->on('POST /lines/43/suspend', 200, line(43, ['status' => 'suspended']));
        $p = $this->post(['do' => 'fix:' . $status['id']], ['page' => 'reconcile', 'kind' => 'status']);
        $this->assertSame('addonmodules.php?module=iptvos&page=reconcile&kind=status', $p->redirect, 'back to the same filter');
        $this->assertSame('success: 1 fixed.', $this->flash());
        $this->assertNull(Mismatches::find((int) $status['id']), 'gone until the next run finds it again');

        $charge = Mismatches::list('charge')[0];
        $this->post(['do' => 'fix:' . $charge['id']]);
        $this->assertStringContainsString('has no automatic fix', $this->flash());
        $this->post(['do' => 'review:' . $charge['id']]);
        $this->assertSame('success: 1 marked reviewed.', $this->flash());
        $this->assertNotNull(Mismatches::find((int) $charge['id'])['reviewed_at'] ?? null);
        $this->assertStringContainsString('reviewed', $this->get(['page' => 'reconcile', 'reviewed' => '1']));

        $ids = array_map(static fn (array $r): int => (int) $r['id'], Mismatches::list());
        $this->post(['do' => 'fix_selected', 'ids' => array_map('strval', $ids)]);
        $this->assertSame('warning: The selected rows need different fixes. Select rows of one kind of fix.', $this->flash());
        $this->post(['do' => 'fix_selected', 'ids' => []]);
        $this->assertSame('warning: Nothing selected.', $this->flash());
        $import = Mismatches::list('no_service')[0];
        $this->assertSame('addonmodules.php?module=iptvos&page=import', $this->post(['do' => 'fix_selected', 'ids' => [(string) $import['id']]])->redirect);
        $this->post(['do' => 'review_selected', 'ids' => array_map('strval', $ids)]);
        $this->assertSame(0, Mismatches::counts()['all']);
    }

    public function testFailedFixes(): void
    {
        $this->seed();
        $pkg = Mismatches::list('package')[0];
        $this->post(['do' => 'fix:' . $pkg['id']]);
        $this->assertStringStartsWith('danger: 0 fixed; failed: #503: ', $this->flash(), 'the panel refused');
        $this->assertNotNull(Mismatches::find((int) $pkg['id']), 'a failed fix stays');
        Capsule::$tables[Mismatches::TABLE][0]['server_id'] = 77;
        $first = Mismatches::list('status')[0];
        $this->post(['do' => 'fix:' . $first['id']]);
        $this->assertStringContainsString('That panel (WHMCS server) does not exist any more.', $this->flash());
    }

    public function testTest(): void
    {
        $this->post(['do' => 'test', 'server' => '1']);
        $this->assertStringStartsWith('success: Main answered in ', $this->flash());
        $this->assertNull((new \IptvOs\Whmcs\Updates())->available(), 'the panel offers no newer module');
        \IptvOs\Whmcs\Module::$transport = (new FakePanel())->on('GET /ping', 200, World::ping(['whmcs_module' => UpdatesTest::module('9.0.0')]))->on('GET /credits', 200, ['credits' => 1240]);
        $this->post(['do' => 'test', 'server' => '1']);
        $this->assertSame('9.0.0', (new \IptvOs\Whmcs\Updates())->available()?->release->version, 'Test tells the update notice of a new version at once');
        $this->post(['do' => 'test', 'server' => '99']);
        $this->assertSame('danger: That panel (WHMCS server) does not exist any more.', $this->flash());
        \IptvOs\Whmcs\Module::$transport = (new FakePanel())->fail('GET /ping', 'unauthorized', 'Invalid API key', 401);
        $this->post(['do' => 'test', 'server' => '1']);
        $this->assertSame('danger: Main does not answer: Invalid API key', $this->flash());
    }

    public function testBulk(): void
    {
        $this->seed();
        $this->post(['do' => 'bulk', 'action' => 'sync', 'services' => ['501', '503']]);
        $this->assertSame('success: Sync from panel: 2 of 2 done.', $this->flash());
        $this->assertSame(['ModuleCustom', 'ModuleCustom'], World::commands());
        $GLOBALS['iptvos_test_localapi'] = [];
        $this->post(['do' => 'bulk', 'action' => 'reset', 'services' => ['501']]);
        $this->assertSame(['ModuleChangePw'], World::commands());
        $this->assertSame(12, strlen((string) World::call('ModuleChangePw')['servicepassword']));
        $GLOBALS['iptvos_test_localapi'] = [];
        $this->post(['do' => 'bulk', 'action' => 'welcome', 'services' => ['501']]);
        $this->assertSame(['messagename' => 'IPTV access details', 'id' => 501], World::call('SendEmail'));
        $this->assertSame('welcome', end(Capsule::$tables[Activity::TABLE])['action']);
        World::answer('ModuleCustom', ['result' => 'error', 'message' => 'Line not found']);
        $this->post(['do' => 'bulk', 'action' => 'sync', 'services' => ['501']]);
        $this->assertSame('warning: Sync from panel: 0 of 1 done. #501: Line not found', $this->flash());
        $this->post(['do' => 'bulk', 'action' => 'delete', 'services' => ['501']]);
        $this->assertSame('warning: Select services and an action.', $this->flash());
        $this->post(['do' => 'bulk', 'action' => 'sync']);
        $this->assertSame('warning: Select services and an action.', $this->flash());
    }

    public function testWelcomeWithoutATemplate(): void
    {
        World::service(510, 1, 'Active', 'box510', 0, '2026-12-28', 12);
        $this->post(['do' => 'bulk', 'action' => 'welcome', 'services' => ['510']]);
        $this->assertSame('warning: Resend welcome e-mail: 0 of 1 done. #510: The product Box has no welcome e-mail.', $this->flash());
    }

    public function testOpenInPanel(): void
    {
        World::service(501, 1, 'Active', 'demo1234', 42);
        World::service(502, 1, 'Active', 'demo502', 0);
        $this->panel->on('POST /sso', 200, ['url' => 'https://panel.example.com/api/auth/sso?t=secret-token', 'expires_at' => '2026-11-29T09:01:00Z']);
        $p = $this->post(['do' => 'sso', 'service' => '501']);
        $this->assertSame('https://panel.example.com/api/auth/sso?t=secret-token', $p->redirect);
        $this->assertSame(['line_id' => 42], $this->panel->writes()[0]['body']);
        $this->assertSame('sso', end(Capsule::$tables[Activity::TABLE])['action']);
        foreach ($GLOBALS['iptvos_test_log'] as $log) {
            $this->assertStringNotContainsString('secret-token', (string) $log[3], 'a sign-in link is never logged');
        }
        $this->panel->on('GET /lines', 200, ['lines' => [line(77, ['external_ref' => '502'])], 'next_after' => null]);
        $this->post(['do' => 'sso', 'service' => '502']);
        $this->assertSame(['line_id' => 77], $this->panel->writes()[1]['body'], 'found by external_ref');

        \IptvOs\Whmcs\Module::$transport = (new FakePanel())->fail('POST /sso', 'scope_missing', 'The key lacks panel:login', 403);
        $p = $this->post(['do' => 'sso', 'service' => '501']);
        $this->assertSame('addonmodules.php?module=iptvos&page=reconcile', $p->redirect);
        $this->assertSame('danger: Open in panel for service #501 failed: For a one-time sign-in link, give the server\'s API key the scope panel:login.', $this->flash());
        \IptvOs\Whmcs\Module::$transport = (new FakePanel())->on('GET /lines', 200, ['lines' => [], 'next_after' => null]);
        $p = $this->post(['do' => 'sso', 'service' => '502']);
        $this->assertSame('addonmodules.php?module=iptvos&page=reconcile', $p->redirect);
        $this->assertSame('danger: Service #502 has no line on the panel.', $this->flash());
        $this->post(['do' => 'sso', 'service' => '999']);
        $this->assertSame('danger: The service is not one of the IPTV OS module.', $this->flash());
    }

    public function testImportPages(): void
    {
        $html = $this->get(['page' => 'import']);
        foreach (['Import lines from a panel', 'Dry run', 'Lines without an e-mail go to client', 'Basic', 'Server Sync', 'No plan yet.', '<option value="1">Main</option>'] as $want) {
            $this->assertStringContainsString($want, $html, $want);
        }
        $this->assertStringNotContainsString('<option value="3">', $html, 'not the disabled server');
        $this->panel->on('GET /lines', 200, ['lines' => [line(43, ['external_ref' => '', 'customer_email' => 'alex@example.com']), line(44, ['external_ref' => '', 'customer_email' => ''])], 'next_after' => null]);
        $this->panel->on('GET /packages', 200, ['packages' => []]);
        $p = $this->post(['do' => 'import_scan', 'server' => '1', 'new_clients' => '1'], ['page' => 'import']);
        $this->assertSame('addonmodules.php?module=iptvos&page=import', $p->redirect);
        $this->assertSame('info: Dry run: 1 lines to import, 1 skipped. Check the plan, then import.', $this->flash());
        $html = $this->get(['page' => 'import']);
        foreach (['Plan for Main', '1 planned · 1 skipped · 0 imported · 0 failed', '#100 Alex Moreno', 'Import 1 lines', 'no e-mail, and no client chosen', 'Discard plan'] as $want) {
            $this->assertStringContainsString($want, $html, $want);
        }
        $batch = (string) ManagerSettings::state('import_batch');

        $this->panel->on('GET /lines/43', 200, line(43, ['external_ref' => '']));
        $this->panel->on('POST /lines/43/external-ref', 200, line(43));
        World::answer('GetPaymentMethods', ['result' => 'success', 'paymentmethods' => ['paymentmethod' => [['module' => 'paypal']]]]);
        World::answer('AddOrder', ['result' => 'success', 'orderid' => 9, 'serviceids' => '700']);
        $p = $this->post(['do' => 'import_run', 'batch' => $batch], ['page' => 'import']);
        $this->assertSame('success: Import done: 1 imported, 0 failed, 1 skipped.', $this->flash());
        $this->assertStringContainsString('#700', $this->get(['page' => 'import']));
        $this->post(['do' => 'import_run', 'batch' => 'old']);
        $this->assertSame('warning: This plan is not the current one. Run the dry run again.', $this->flash());
        $this->post(['do' => 'import_discard']);
        $this->assertSame('info: The plan was discarded.', $this->flash());
        $this->assertStringContainsString('No plan yet.', $this->get(['page' => 'import']));
        $this->post(['do' => 'import_scan', 'server' => '99']);
        $this->assertSame('danger: That panel (WHMCS server) does not exist any more.', $this->flash());
        \IptvOs\Whmcs\Module::$transport = (new FakePanel())->fail('GET /lines', 'unauthorized', 'Invalid API key', 401);
        $this->post(['do' => 'import_scan', 'server' => '1']);
        $this->assertSame('danger: Invalid API key. [unauthorized]', $this->flash());
    }

    public function testAnImportContinuesItself(): void
    {
        $lines = [];
        for ($i = 1; $i <= 30; $i++) {
            $lines[] = line(100 + $i, ['external_ref' => '', 'customer_email' => 'alex@example.com']);
        }
        $this->panel->on('GET /lines', 200, ['lines' => $lines, 'next_after' => null]);
        $this->panel->on('GET /packages', 200, ['packages' => []]);
        $this->post(['do' => 'import_scan', 'server' => '1']);
        $batch = (string) ManagerSettings::state('import_batch');
        $p = $this->post(['do' => 'import_run', 'batch' => $batch]);
        $this->assertSame('', $p->redirect, 'more to do: a page that sends itself');
        $this->assertStringContainsString('Importing: 25 of 30 lines', $p->html);
        $this->assertStringContainsString('aria-valuenow="83"', $p->html);
        $this->assertStringContainsString('b.form.submit()', $p->html);
        $this->assertStringContainsString('value="' . $batch . '"', $p->html);
        $this->post(['do' => 'import_run', 'batch' => $batch]);
        $this->assertSame('warning: Import done: 0 imported, 30 failed, 0 skipped.', $this->flash(), 'the fake panel has no line routes, so each line fails – and the batch still ends');
    }

    public function testActivityPageAndCsv(): void
    {
        $this->seed();
        $html = $this->get(['page' => 'activity']);
        foreach (['2 entries', 'insufficient_credits', 'Not enough credits.', 'whmcs:501:create:1', '<option value="create">create</option>', 'export=csv'] as $want) {
            $this->assertStringContainsString($want, $html, $want);
        }
        $only = $this->get(['page' => 'activity', 'result' => 'error']);
        $this->assertStringContainsString('1 entries', $only);
        $this->assertStringContainsString('result=error', $only, 'the CSV link keeps the filter');
        $p = $this->manager()->handle(['page' => 'activity', 'export' => 'csv', 'result' => 'error'], []);
        $this->assertNotNull($p->download);
        $this->assertSame('iptvos-activity-20261129-090000.csv', $p->download['name']);
        $this->assertSame("id,time_utc,action,service_id,panel,admin_id,result,error_code,message,idempotency_key,duration_ms\n1,\"2026-11-29 08:41:00\",create,501,Main,,error,insufficient_credits,\"Not enough credits. [insufficient_credits]\",whmcs:501:create:1,120\n", $p->download['body']);
        for ($i = 3; $i <= 60; $i++) {
            Capsule::$tables[Activity::TABLE][] = ['id' => $i, 'created_at' => '2026-11-29 08:55:00', 'action' => 'sync', 'service_id' => 501, 'server_id' => 1, 'result' => 'success', 'error_code' => '', 'message' => '', 'idempotency_key' => '', 'duration_ms' => 1];
        }
        $html = $this->get(['page' => 'activity']);
        $this->assertStringContainsString('Page 1 of 2 · 60 in all', $html);
        $this->assertStringContainsString('&amp;p=2', $html);
        $this->assertStringContainsString('&amp;p=1', $this->get(['page' => 'activity', 'p' => '2']));
    }

    public function testSettingsPage(): void
    {
        $html = $this->get(['page' => 'settings']);
        foreach (['Username of new lines', 'Low-credit alert below', 'Daily on the WHMCS cron', 'May see IPTV OS Manager', 'Full Administrator, Sales Operator', 'Support Operator', 'The client&#039;s own language', 'Save'] as $want) {
            $this->assertStringContainsString($want, $html, $want);
        }
        $this->assertStringContainsString('value="1" checked disabled', $html, 'Full Administrators always may');
        $p = $this->post(['do' => 'settings', 'username_style' => 'email', 'line_kind' => 'line', 'alert_to' => 'system', 'schedule' => 'daily', 'client_language' => '',
            'credit_alert' => '100', 'expiry_tolerance' => '5', 'package_cache' => '15', 'roles_fix' => ['3']], ['page' => 'settings']);
        $this->assertSame('addonmodules.php?module=iptvos&page=settings', $p->redirect);
        $this->assertSame('success: Settings saved.', $this->flash());
        $this->assertSame([1, 3], ManagerSettings::load()->roles('roles_fix'));
        $this->post(['do' => 'settings', 'username_style' => 'x', 'line_kind' => 'line', 'alert_to' => 'system', 'schedule' => 'daily', 'credit_alert' => '1', 'expiry_tolerance' => '1', 'package_cache' => '1'], ['page' => 'settings']);
        $this->assertSame('warning: Saved, except: Username of new lines', $this->flash());
    }

    public function testSidebarFollowsTheRoles(): void
    {
        $this->seed();
        $full = $this->manager(1)->sidebar('reconcile');
        $this->assertStringContainsString('<li class="active"><a href="addonmodules.php?module=iptvos&amp;page=reconcile" style="font-weight:700"><i class="fas fa-fw fa-balance-scale"></i> Reconciliation <span class="badge">7</span></a></li>', $full, 'with the open count');
        $this->assertStringContainsString('page=import"', $full);
        $this->assertStringContainsString('page=setup"', $full);
        $support = $this->manager(3)->sidebar('dashboard');
        $this->assertStringNotContainsString('page=import"', $support, 'Support Operator may not import');
        $this->assertStringNotContainsString('page=setup"', $support, 'the setup is the Full Administrator\'s');
        $this->assertStringContainsString('page=settings"', $support, 'the settings to read');
        $this->assertStringContainsString('update=status"', $support);
        ManagerSettings::load()->update(['roles_import' => ['3']]);
        $this->assertStringContainsString('page=import"', $this->manager(3)->sidebar('dashboard'), 'once the settings let it');
        $this->assertStringContainsString('> Abgleich <span class="badge">7</span>', $this->manager(1, 'de')->sidebar(''));
    }

    public function testSettingsLinkToTheAccessControl(): void
    {
        $this->assertStringContainsString('<a href="configaddonmods.php#iptvos"><i class="fas fa-user-lock"></i> Open Access Control</a>', $this->get(['page' => 'settings']));
        $this->assertStringNotContainsString('configaddonmods.php', $this->get(['page' => 'settings'], 2), 'only the Full Administrator changes it');
    }

    public function testBannerAndMoreTabs(): void
    {
        Slots::$tabs['setup'] = ['label' => 'Setup', 'icon' => 'magic', 'after' => 'dashboard', 'render' => static fn (Manager $m, array $get): string => '<p>the wizard</p>'];
        $m = new Manager(self::LINK, 1, Lang::get('en'), banner: '<div class="alert alert-info iptvos-update">1.1.0</div>');
        $html = $m->handle([], [])->html;
        $this->assertLessThan(strpos($html, 'nav-tabs'), strpos($html, 'iptvos-update'), 'the update notice between the header and the tabs');
        $this->assertStringContainsString('page=dashboard"><i class="fas fa-tachometer-alt"></i>Dashboard</a></li><li><a href="addonmodules.php?module=iptvos&amp;page=setup"><i class="fas fa-magic"></i>Setup</a>', $html);
        $this->assertStringContainsString('<p>the wizard</p>', $m->handle(['page' => 'setup'], [])->html);
        $this->assertStringContainsString('Panels reachable', $this->get(['page' => 'nope']), 'an unknown page is the dashboard');
    }

    public function testGermanPages(): void
    {
        $this->seed();
        $html = $this->manager(1, 'de')->handle(['page' => 'reconcile'], [])->html;
        $this->assertStringContainsString('Abgleich', $html);
        $this->assertStringContainsString('Panel-Zahlung auf WHMCS-Line', $html);
    }
}
