<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Activity;
use IptvOs\Whmcs\ActivitySearch;
use IptvOs\Whmcs\Cron;
use IptvOs\Whmcs\Db;
use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\ManagerSettings;
use IptvOs\Whmcs\Mismatch;
use IptvOs\Whmcs\Mismatches;
use IptvOs\Whmcs\Panels;
use IptvOs\Whmcs\Service;
use IptvOs\Whmcs\ServiceTab;
use IptvOs\Whmcs\Settings;
use IptvOs\Whmcs\WidgetView;
use PHPUnit\Framework\TestCase;
use WHMCS\Config\Setting;
use WHMCS\Database\Capsule;

/** The daily cron, the widget and its hooks, the service tab, the activity search. */
final class JobsTest extends TestCase
{
    private FakePanel $panel;

    protected function setUp(): void
    {
        $this->panel = World::make();
        $this->panel->on('GET /ping', 200, World::ping());
        $this->panel->on('GET /credits', 200, ['credits' => 96, 'credits_low_at' => 150]);
    }

    protected function tearDown(): void
    {
        World::done();
    }

    public function testDailyRun(): void
    {
        Setting::$values['SystemURL'] = 'https://billing.example.com/';
        World::service(501, 1, 'Suspended', 'demo1234', 42);
        World::lines($this->panel, [line(42)]);
        $out = Cron::daily(ManagerSettings::load());
        $this->assertTrue($out['reconciled']);
        $this->assertTrue($out['summary_sent']);
        $this->assertSame([2, 1], $out['alerts'], 'both panels are below their threshold');
        $mails = array_values(array_filter($GLOBALS['iptvos_test_localapi'], static fn (array $c): bool => $c[0] === 'SendAdminEmail'));
        $this->assertCount(3, $mails);
        $summary = $mails[0][1];
        $this->assertSame('IPTV OS: 2 mismatches between WHMCS and the panel', $summary['customsubject']);
        $this->assertSame('system', $summary['type']);
        $this->assertStringContainsString('<li><strong>Main</strong>: 1 open mismatches</li>', $summary['custommessage']);
        $this->assertStringContainsString('<li>No service: 1</li><li>Status: 1</li>', $summary['custommessage']);
        $this->assertStringContainsString('https://billing.example.com/admin/addonmodules.php?module=iptvos&amp;page=reconcile', $summary['custommessage']);
        $this->assertSame('IPTV OS: low credits on Main', $mails[2][1]['customsubject']);
        $this->assertStringContainsString('has 96 credits left, below the alert at 150', $mails[2][1]['custommessage']);

        // the same day again: no second credit alert
        $GLOBALS['iptvos_test_localapi'] = [];
        $this->assertSame([], Cron::daily(ManagerSettings::load())['alerts']);
        Db::$now = Db::now()->modify('+1 day');
        $this->assertSame([2, 1], Cron::daily(ManagerSettings::load())['alerts'], 'the next day: again');
    }

    public function testLowCreditAlertWithDecimals(): void
    {
        \IptvOs\Whmcs\Module::$transport = (new FakePanel())->on('GET /ping', 200, World::ping(['api_version' => 2]))->on('GET /credits', 200, ['credits' => 2.4, 'credits_low_at' => 2.5])
            ->on('GET /lines', 200, ['lines' => []]);
        $this->assertSame([2, 1], Cron::daily(ManagerSettings::load())['alerts'], '2.4 is below 2.5');
        $mails = array_values(array_filter($GLOBALS['iptvos_test_localapi'], static fn (array $c): bool => $c[0] === 'SendAdminEmail'));
        $this->assertStringContainsString('has 2.4 credits left, below the alert at 2.5', end($mails)[1]['custommessage']);
        $d = WidgetView::data(ManagerSettings::load());
        $this->assertSame(2.4, $d['panels'][0]['credits']);
        $this->assertStringContainsString('<strong style="color:#93400d">2.4</strong>', WidgetView::render(Lang::get('en'), $d));
    }

    public function testDailyRunThatIsOff(): void
    {
        $s = ManagerSettings::load();
        $s->save(['schedule' => 'off', 'alert_to' => 'none']);
        $out = Cron::daily($s);
        $this->assertSame(['reconciled' => false, 'alerts' => [], 'summary_sent' => false], $out);
        $this->assertSame([], array_values(array_filter(World::commands(), static fn (string $c): bool => $c === 'SendAdminEmail')));
        $this->assertSame([], array_values(array_filter($this->panel->requests, static fn (array $r): bool => str_starts_with($r['path'], '/lines'))), 'no reconciliation');
    }

    public function testNothingToReport(): void
    {
        \IptvOs\Whmcs\Module::$transport = (new FakePanel())->on('GET /ping', 200, World::ping())->on('GET /credits', 200, ['credits' => 5000, 'credits_low_at' => 150])
            ->on('GET /lines', 200, ['lines' => [], 'next_after' => null])->on('GET /lines/panel-orders', 200, ['orders' => [], 'next_after' => null]);
        World::answer('SendAdminEmail', ['result' => 'error']);
        $out = Cron::daily(ManagerSettings::load());
        $this->assertSame(['reconciled' => true, 'alerts' => [], 'summary_sent' => false], $out);
        $this->assertSame([], World::commands());
    }

    public function testDailyHook(): void
    {
        $this->assertCount(1, $GLOBALS['iptvos_test_hooks']['DailyCronJob'] ?? []);
        $GLOBALS['iptvos_test_activity'] = [];
        Capsule::$fail = new \RuntimeException('database down');
        ($GLOBALS['iptvos_test_hooks']['DailyCronJob'][0])([]);
        $this->assertSame(['IPTV OS Manager: the daily run failed: database down'], $GLOBALS['iptvos_test_activity']);
        Capsule::$fail = null;
        World::lines($this->panel, []);
        ($GLOBALS['iptvos_test_hooks']['DailyCronJob'][0])([]);
        $this->assertNotNull(ManagerSettings::state('last_run'));
    }

    public function testWidget(): void
    {
        Mismatches::replace(1, [new Mismatch('status', 'status:1', 1, 1, 'suspend')]);
        Capsule::$tables[Activity::TABLE] = [
            ['id' => 1, 'created_at' => '2026-11-28 23:00:00', 'action' => 'create', 'service_id' => 7, 'server_id' => 1, 'result' => 'error', 'error_code' => 'old'],
            ['id' => 2, 'created_at' => '2026-11-29 08:41:00', 'action' => 'create', 'service_id' => 2318, 'server_id' => 1, 'result' => 'error', 'error_code' => 'insufficient_credits'],
        ];
        $d = WidgetView::data(ManagerSettings::load());
        $this->assertSame([1, 1], [$d['open'], $d['failed_today']]);
        $this->assertSame(['at' => '2026-11-29 08:41:00', 'code' => 'insufficient_credits', 'action' => 'create', 'service' => 2318, 'panel' => 'Main'], $d['last_error']);
        $this->assertSame(['eu.example.org', 'Main'], array_column($d['panels'], 'name'));
        $this->assertTrue($d['panels'][1]['low']);
        $html = WidgetView::render(Lang::get('en'), $d);
        foreach (['iptvos-widget', '>1</b><span>open mismatches', 'failed calls today', 'Main<small>', ' ms · v1', 'Low', '96', 'Last error 08:41: insufficient_credits (create #2318, Main)', 'Open dashboard', 'page=activity&amp;result=error&amp;from=2026-11-29'] as $want) {
            $this->assertStringContainsString($want, $html, $want);
        }
        $this->assertStringNotContainsString('is available', $html);

        $html = WidgetView::render(Lang::get('en'), ['update' => '<p><strong>1.1.0 is out</strong></p>', 'panels' => [['name' => 'X', 'ok' => false, 'error_code' => 'network', 'credits' => null]]]);
        $this->assertStringContainsString('iptvos-widget__note--update"><i class="fas fa-arrow-circle-up" aria-hidden="true"></i><div><p><strong>1.1.0 is out</strong></p></div>', $html, 'UpdatePage\'s notice');
        $this->assertStringContainsString('Unreachable', $html);
        $this->assertStringContainsString('<small>network</small>', $html);
        $this->assertStringContainsString('No WHMCS server', WidgetView::render(Lang::get('en'), []));
        Capsule::$tables[Activity::TABLE] = [];
        $this->assertNull(WidgetView::data(ManagerSettings::load())['last_error']);
    }

    public function testWidgetHook(): void
    {
        $hooks = $GLOBALS['iptvos_test_hooks']['AdminHomeWidgets'] ?? [];
        $this->assertCount(1, $hooks);
        $w = $hooks[0]();
        $this->assertInstanceOf(\WHMCS\Module\AbstractWidget::class, $w);
        $this->assertSame('IPTV OS', $w->title());
        $data = $w->getData();
        $this->assertSame('', $data['update'], 'the panel offers no newer module');
        $this->assertStringContainsString('iptvos-widget__stats', $w->generateOutput($data));
        $_SESSION['adminid'] = 3; // a Support Operator, without Access Control
        $data = $w->getData();
        $this->assertSame(['hidden' => true], $data);
        $this->assertStringContainsString('may not see IPTV OS Manager', $w->generateOutput($data));
    }

    public function testServiceTab(): void
    {
        $s = new Service(501, new Settings(['package' => 7]));
        $l = Lang::get('en');
        $fields = ['Panel line' => '#42', 'Open in panel' => 'old link'];
        $out = ServiceTab::extend($fields, $s, ['lines:read', 'panel:login'], $l);
        $this->assertStringContainsString('data-iptvos-post=', $out['Open in panel']);
        $this->assertStringContainsString('&quot;do&quot;:&quot;sso&quot;', $out['Open in panel']);
        $this->assertStringContainsString('data-iptvos-blank="1"', $out['Open in panel'], 'the panel opens in a new tab');
        $this->assertStringContainsString('valid for 60 seconds', $out['Open in panel']);
        $this->assertStringContainsString('In sync', $out['IPTV OS Manager']);
        $this->assertStringContainsString('Reset password', $out['Actions']);
        $this->assertStringContainsString('&quot;action&quot;:&quot;welcome&quot;', $out['Actions']);
        $this->assertSame(1, substr_count(implode('', $out), 'function iptvosPost'), 'the script once');
        $this->assertStringContainsString('&quot;iptvos_csrf&quot;:&quot;' . \IptvOs\Whmcs\Csrf::token(), $out['Actions']);

        $out = ServiceTab::extend($fields, $s, ['lines:read'], $l);
        $this->assertStringStartsWith('old link', $out['Open in panel']);
        $this->assertStringContainsString('scope panel:login', $out['Open in panel']);
        $this->assertSame(1, substr_count(implode('', $out), 'function iptvosPost'));

        Mismatches::replace(1, [new Mismatch('status', 'status:501', 501, 42, 'suspend'), new Mismatch('expiry', 'expiry:501', 501, 42, 'renew')]);
        ManagerSettings::setState('last_run', ['at' => '2026-11-29 03:00:00']);
        $out = ServiceTab::extend($fields, $s, [], $l);
        $this->assertStringContainsString('2 open mismatches', $out['IPTV OS Manager']);
        $this->assertStringContainsString('Status, Expiry', $out['IPTV OS Manager']);

        $_SESSION['adminid'] = 2; // may see, may not fix
        $out = ServiceTab::extend($fields, $s, ['panel:login'], $l);
        $this->assertSame('old link', $out['Open in panel']);
        $this->assertArrayNotHasKey('Actions', $out);

        Capsule::$tables['tbladdonmodules'] = [];
        $this->assertSame($fields, ServiceTab::extend($fields, $s, ['panel:login'], $l), 'without the addon: as before');
        Capsule::$fail = new \RuntimeException('down');
        $this->assertFalse(ServiceTab::addonActive());
    }

    public function testServiceTabThroughTheModule(): void
    {
        \IptvOs\Whmcs\Module::$transport = (new FakePanel())->on('GET /lines/42', 200, line(42))
            ->on('GET /ping', 200, World::ping(['scopes' => ['lines:read', 'lines:write', 'packages:read', 'panel:login']]));
        $params = ['serviceid' => 501, 'serverhostname' => 'panel.example.com', 'serversecure' => true, 'serveraccesshash' => 'ipk_main_key_abcdef', 'model' => new FakeModel()];
        $params['model']->serviceProperties->values['Line ID'] = '42';
        $out = iptvos_AdminServicesTabFields($params);
        $this->assertStringContainsString('iptvosPost', $out['Open in panel']);
        $this->assertArrayHasKey('IPTV OS Manager', $out);
    }

    public function testActivitySearch(): void
    {
        Capsule::$tables[Activity::TABLE] = [
            ['id' => 1, 'created_at' => '2026-11-27 10:00:00', 'action' => 'create', 'service_id' => 501, 'server_id' => 1, 'result' => 'success', 'error_code' => '', 'message' => '', 'idempotency_key' => 'whmcs:501:create:1', 'duration_ms' => 1, 'admin_id' => null],
            ['id' => 2, 'created_at' => '2026-11-28 10:00:00', 'action' => 'renew', 'service_id' => 502, 'server_id' => 2, 'result' => 'error', 'error_code' => 'insufficient_credits', 'message' => '=HYPERLINK("x")', 'idempotency_key' => 'whmcs:502:renew:9', 'duration_ms' => 2, 'admin_id' => 1],
            ['id' => 3, 'created_at' => '2026-11-29 08:00:00', 'action' => 'renew', 'service_id' => 501, 'server_id' => 1, 'result' => 'success', 'error_code' => '', 'message' => '', 'idempotency_key' => 'whmcs:501:renew:7', 'duration_ms' => 3, 'admin_id' => null],
        ];
        $ids = static fn (ActivitySearch $s): array => array_column($s->page(), 'id');
        $this->assertSame([3, 2, 1], $ids(new ActivitySearch()));
        $this->assertSame([3, 1], $ids(new ActivitySearch(['q' => '#501'])));
        $this->assertSame([3], $ids(new ActivitySearch(['q' => 'whmcs:501:renew'])));
        $this->assertSame([2], $ids(new ActivitySearch(['q' => 'insufficient_credits'])));
        $this->assertSame([3, 2], $ids(new ActivitySearch(['action' => 'renew'])));
        $this->assertSame([2], $ids(new ActivitySearch(['result' => 'error'])));
        $this->assertSame([3, 2, 1], $ids(new ActivitySearch(['result' => 'maybe'])));
        $this->assertSame([2], $ids(new ActivitySearch(['server' => '2'])));
        $this->assertSame([3, 2], $ids(new ActivitySearch(['from' => '2026-11-28'])));
        $this->assertSame([2, 1], $ids(new ActivitySearch(['to' => '2026-11-28', 'from' => 'bad'])));
        $this->assertSame(['q' => 'x'], (new ActivitySearch(['q' => ' x ', 'action' => '']))->filters());
        $this->assertSame([1], array_column((new ActivitySearch())->page(2, 2), 'id'));
        $csv = (new ActivitySearch(['server' => '2']))->csv([2 => 'EU']);
        $this->assertStringContainsString(',EU,1,error,insufficient_credits,"\'=HYPERLINK(""x"")",', $csv, 'a formula is quoted, not run');
        $this->assertSame(["'-1", "'+x", "'@x", 'x=1', ''], array_map([ActivitySearch::class, 'cell'], ['-1', '+x', '@x', 'x=1', '']));
        Capsule::$fail = new \RuntimeException('down');
        $this->assertSame([0, []], [(new ActivitySearch())->total(), (new ActivitySearch())->page()]);
        $this->assertSame("id,time_utc,action,service_id,panel,admin_id,result,error_code,message,idempotency_key,duration_ms\n", (new ActivitySearch())->csv());
    }
}
