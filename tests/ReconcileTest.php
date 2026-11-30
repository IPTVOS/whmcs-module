<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Db;
use IptvOs\Whmcs\ManagerSettings;
use IptvOs\Whmcs\Mismatch;
use IptvOs\Whmcs\Mismatches;
use IptvOs\Whmcs\Panels;
use IptvOs\Whmcs\Reconciler;
use IptvOs\Whmcs\ServiceRow;
use IptvOs\Whmcs\Services;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/** The reconciliation: WHMCS' services against the panel's lines and orders. */
final class ReconcileTest extends TestCase
{
    private FakePanel $panel;

    protected function setUp(): void
    {
        $this->panel = World::make();
    }

    protected function tearDown(): void
    {
        World::done();
    }

    private static function svc(int $id, string $status = 'Active', array $over = []): ServiceRow
    {
        $v = array_merge(['username' => 'user' . $id, 'lineId' => 0, 'due' => '2026-12-28', 'packageId' => 7, 'trial' => false], $over);
        return new ServiceRow($id, 1, $status, $v['username'], $v['lineId'], $v['due'], 'Monthly', 10, 'Basic', $v['packageId'], 'line', $v['trial'], 100, 'Alex Moreno');
    }

    /** @return array<string,Mismatch> ref → mismatch */
    private static function byRef(array $found): array
    {
        $out = [];
        foreach ($found as $m) {
            $out[$m->ref] = $m;
        }
        return $out;
    }

    public function testEverythingInSync(): void
    {
        $found = Reconciler::compare(
            [self::svc(501, 'Active', ['lineId' => 42]), self::svc(502, 'Suspended', ['lineId' => 43]), self::svc(503, 'Pending'), self::svc(504, 'Terminated')],
            [line(42, ['username' => 'user501']), line(43, ['external_ref' => '502', 'status' => 'suspended']), line(44, ['external_ref' => '', 'username' => 'panel-only'])],
            [],
            3,
            Db::now(),
        );
        $this->assertSame([], $found, 'a pending service has no line yet, a terminated one none any more, a line without external_ref is for the import');
    }

    public function testLinesBelowTheKeyAreNotMatched(): void
    {
        $orders = [['id' => 3002, 'line_id' => 90, 'external_ref' => '501', 'kind' => 'renew', 'status' => 'paid', 'method' => 'btcpay', 'amount_cents' => 900, 'currency' => 'EUR', 'created_at' => '2026-11-20T10:00:00Z']];
        $found = Reconciler::compare(
            [self::svc(501, 'Active')],
            // a sub-reseller's lines: one with the same ref (first), one with a ref of its own billing
            [line(90, ['own' => false, 'status' => 'suspended']), line(91, ['own' => false, 'external_ref' => '9999']), line(42, ['own' => true])],
            $orders,
            3,
            Db::now(),
        );
        $this->assertSame([], $found, 'service 501 is line 42; the lines below are not WHMCS\'s, nor their orders');

        // a panel that does not say "own", two lines with the ref: neither is taken for the service
        $m = self::byRef(Reconciler::compare([self::svc(501, 'Active')], [line(90, ['status' => 'suspended']), line(42)], [], 3, Db::now()));
        $this->assertSame(['no_line:501'], array_keys($m));
    }

    public function testEveryKind(): void
    {
        $services = [
            self::svc(601),                                          // no line at all
            self::svc(602, 'Active', ['username' => 'TV602']),       // a line of the same username, not linked
            self::svc(603, 'Suspended', ['lineId' => 99]),           // its saved line is gone
            self::svc(604, 'Active', ['lineId' => 64]),              // line 64 has no external_ref
            self::svc(605, 'Active', ['lineId' => 65]),              // line 65 belongs to another service
            self::svc(606, 'Active', ['lineId' => 0]),               // found by external_ref, no Line ID saved: fine
            self::svc(607, 'Active', ['lineId' => 70]),              // found by external_ref, another Line ID saved
            self::svc(608, 'Active'),                                // suspended in the panel
            self::svc(609, 'Suspended'),                             // active in the panel
            self::svc(610, 'Terminated'),                            // the line still runs
            self::svc(611, 'Active'),                                // banned by the team
            self::svc(612, 'Active', ['due' => '2027-01-12']),       // the panel expires a month before the due date
            self::svc(613, 'Active', ['due' => '2026-11-01']),       // the panel runs longer
            self::svc(614, 'Active', ['due' => '2026-12-26']),       // two days off: within the tolerance
            self::svc(615, 'Active', ['packageId' => 9]),            // another package in the panel
            self::svc(616, 'Active', ['due' => '2027-06-01', 'trial' => true]), // trials are not compared by expiry
            self::svc(617, 'Active', ['packageId' => 0]),            // the product has no package: not compared
            self::svc(618, 'Active', ['due' => '']),                 // a free product: no due date
        ];
        $lines = [
            line(62, ['external_ref' => '', 'username' => 'tv602']),
            line(64, ['external_ref' => '']),
            line(65, ['external_ref' => '777']),
            line(66, ['external_ref' => '606']),
            line(67, ['external_ref' => '607']),
            line(68, ['external_ref' => '608', 'status' => 'suspended']),
            line(69, ['external_ref' => '609']),
            line(70, ['external_ref' => '610']),
            line(71, ['external_ref' => '611', 'status' => 'banned']),
            line(72, ['external_ref' => '612', 'exp_date' => '2026-12-12T10:00:00Z']),
            line(73, ['external_ref' => '613']),
            line(74, ['external_ref' => '614']),
            line(75, ['external_ref' => '615', 'package_id' => 7, 'package_name' => 'Basic 30']),
            line(76, ['external_ref' => '616']),
            line(77, ['external_ref' => '617', 'package_id' => 3]),
            line(78, ['external_ref' => '618']),
            line(80, ['external_ref' => '9999']),                    // no such service
            line(81, ['external_ref' => '8888']),                    // a service on another server
            line(82, ['external_ref' => 'shop-12']),                 // another billing system's id
        ];
        $orders = [['id' => 3001, 'line_id' => 72, 'external_ref' => '612', 'kind' => 'renew', 'status' => 'paid', 'method' => 'btcpay', 'amount_cents' => 900, 'currency' => 'EUR', 'created_at' => '2026-11-20T10:00:00Z', 'paid_at' => '2026-11-20T10:05:00Z']];
        $m = self::byRef(Reconciler::compare($services, $lines, $orders, 3, Db::now(), [8888]));

        $want = [
            'no_line:601' => ['no_line', 'create', 0], 'no_line:602' => ['no_line', 'relink', 62], 'no_line:603' => ['no_line', 'create', 99],
            'link:604' => ['link', 'relink', 64], 'link:605' => ['link', '', 65], 'link:607' => ['link', 'sync', 67],
            'status:608' => ['status', 'unsuspend', 68], 'status:609' => ['status', 'suspend', 69], 'status:610' => ['status', 'suspend', 70],
            'status:611' => ['status', '', 71], 'expiry:612' => ['expiry', 'renew', 72], 'expiry:613' => ['expiry', '', 73],
            'package:615' => ['package', 'change_package', 75],
            'no_service:80' => ['no_service', 'import', 80], 'no_service:81' => ['no_service', 'import', 81], 'no_service:82' => ['no_service', 'import', 82],
            'charge:3001' => ['charge', '', 72],
        ];
        $this->assertEqualsCanonicalizing(array_keys($want), array_keys($m));
        foreach ($want as $ref => [$kind, $fix, $line]) {
            $this->assertSame([$kind, $fix, $line], [$m[$ref]->kind, $m[$ref]->fix, $m[$ref]->lineId], $ref);
        }
        $this->assertSame('same_username', $m['no_line:602']->detail['why']);
        $this->assertSame('line_gone', $m['no_line:603']->detail['why']);
        $this->assertSame('never', $m['no_line:601']->detail['why']);
        $this->assertSame(['other_ref', '777'], [$m['link:605']->detail['why'], $m['link:605']->detail['ref']]);
        $this->assertSame(['stale_id', 70], [$m['link:607']->detail['why'], $m['link:607']->detail['saved']]);
        $this->assertSame(['Suspended', 'active'], [$m['status:609']->detail['whmcs'], $m['status:609']->detail['panel']]);
        $this->assertSame(['2027-01-12', '2026-12-12', -31], [$m['expiry:612']->detail['due'], $m['expiry:612']->detail['expires'], $m['expiry:612']->detail['days']]);
        $this->assertSame([9, 7, 'Basic 30'], [$m['package:615']->detail['want'], $m['package:615']->detail['have'], $m['package:615']->detail['have_name']]);
        $this->assertSame('other_server', $m['no_service:81']->detail['why']);
        $this->assertSame('missing', $m['no_service:80']->detail['why']);
        $this->assertSame(['elsewhere', 'shop-12'], [$m['no_service:82']->detail['why'], $m['no_service:82']->detail['ref']], 'no WHMCS service number: another system\'s');
        $c = $m['charge:3001'];
        $this->assertSame([612, 3001, 900, 'EUR', 'paid', '2026-11-20'], [$c->serviceId, $c->orderId, $c->detail['amount'], $c->detail['currency'], $c->detail['order_status'], $c->detail['at']]);
        $this->assertSame('#601 · Alex Moreno', $m['no_line:601']->detail['service']);
    }

    public function testToleranceIsASetting(): void
    {
        $s = [self::svc(614, 'Active', ['due' => '2026-12-26'])];
        $l = [line(74, ['external_ref' => '614'])];
        $this->assertSame([], Reconciler::compare($s, $l, [], 3, Db::now()));
        $this->assertCount(1, Reconciler::compare($s, $l, [], 1, Db::now()));
    }

    public function testServicesFromWhmcs(): void
    {
        World::service(501, 1, 'Active', 'demo1234', 42);
        World::service(502, 1, 'Suspended', 'fam502', 43, '2027-03-01', 11, 101, 'Annually');
        World::service(503, 2, 'Active', 'eu503', 0, '0000-00-00');
        Capsule::$tables['tblhosting'][] = ['id' => 504, 'userid' => 100, 'server' => 1, 'packageid' => 13, 'domainstatus' => 'Active', 'username' => 'web', 'nextduedate' => '2026-12-01', 'billingcycle' => 'Monthly'];
        Capsule::$tables['tblcustomfieldsvalues'][] = ['fieldid' => 52, 'relid' => 503, 'value' => '777']; // not the Line ID field

        $all = Services::load();
        $this->assertSame([501, 502, 503], array_map(static fn (ServiceRow $s): int => $s->id, $all), 'only the module\'s services');
        [$a, $b, $c] = $all;
        $this->assertSame([1, 'Active', 'demo1234', 42, '2026-12-28', 7, 'Alex Moreno', 'alex@example.com', 'Basic'], [$a->serverId, $a->status, $a->username, $a->lineId, $a->due, $a->packageId, $a->client, $a->email, $a->product]);
        $this->assertSame([43, 12, 'Example Ltd', 'Annually'], [$b->lineId, $b->packageId, $b->client, $b->cycle], 'the annual package of an annual service, the company without a name');
        $this->assertSame([0, ''], [$c->lineId, $c->due], 'no Line ID; a zero date is none');
        $this->assertSame([503], array_map(static fn (ServiceRow $s): int => $s->id, Services::load(2)));
        $this->assertSame([502], array_map(static fn (ServiceRow $s): int => $s->id, Services::load(0, [502])));
        $this->assertSame([502], array_map(static fn (ServiceRow $s): int => $s->id, Services::load(0, [], 'fam')));
        $this->assertSame([503], array_map(static fn (ServiceRow $s): int => $s->id, Services::load(0, [], '#503')));
        $this->assertSame([502], array_map(static fn (ServiceRow $s): int => $s->id, Services::load(0, [], '', 1, 1)));
        $this->assertSame(3, Services::count());
        $this->assertSame([], Services::lineIds([]));
        Capsule::$tables['tblcustomfields'] = [];
        $this->assertSame([], Services::lineIds([501]));
    }

    public function testPaidInvoice(): void
    {
        $this->assertNull(Services::paidInvoice(501));
        Capsule::$tables['tblinvoices'] = [['id' => 70, 'status' => 'Paid'], ['id' => 71, 'status' => 'Unpaid'], ['id' => 72, 'status' => 'Paid']];
        Capsule::$tables['tblinvoiceitems'] = [['invoiceid' => 70, 'relid' => 501, 'type' => 'Hosting'], ['invoiceid' => 71, 'relid' => 501, 'type' => 'Hosting'], ['invoiceid' => 72, 'relid' => 502, 'type' => 'Hosting']];
        $this->assertSame(70, Services::paidInvoice(501));
        Capsule::$fail = new \RuntimeException('down');
        $this->assertNull(Services::paidInvoice(501));
    }

    public function testMismatchesAreKept(): void
    {
        $a = new Mismatch('status', 'status:501', 501, 42, 'suspend', ['whmcs' => 'Suspended', 'panel' => 'active']);
        $b = new Mismatch('charge', 'charge:9', 502, 43, '', ['order' => 9], 9);
        Mismatches::replace(1, [$a, $b]);
        Mismatches::replace(2, [new Mismatch('no_service', 'no_service:80', 0, 80, 'import')]);
        $this->assertEquals(['all' => 3, 'status' => 1, 'charge' => 1, 'no_service' => 1], Mismatches::counts());
        $this->assertEquals(['all' => 2, 'status' => 1, 'charge' => 1], Mismatches::counts(1));
        $list = Mismatches::list();
        $this->assertSame(['no_service', 'status', 'charge'], array_map(static fn (array $r): string => (string) $r['kind'], $list), 'in the order of the kinds');
        $this->assertSame(['whmcs' => 'Suspended', 'panel' => 'active'], $list[1]['detail']);

        $charge = Mismatches::list('charge')[0];
        Mismatches::review((int) $charge['id'], 1);
        $this->assertEquals(['all' => 2, 'status' => 1, 'no_service' => 1], Mismatches::counts(), 'reviewed: not open');
        $this->assertCount(3, Mismatches::list('', true));

        // the next run: the charge is still there (stays reviewed), the status is gone, a new one came
        $c = new Mismatch('package', 'package:503', 503, 44, 'change_package', ['want' => 9, 'have' => 7]);
        Mismatches::replace(1, [$b, $c]);
        $rows = Mismatches::list('', true, 1);
        $this->assertSame(['package', 'charge'], array_map(static fn (array $r): string => (string) $r['kind'], $rows));
        $this->assertNotNull($rows[1]['reviewed_at'], 'a reviewed one stays reviewed');
        $this->assertSame(1, $rows[1]['reviewed_by']);
        $this->assertSame(Db::stamp(), $rows[1]['last_seen']);

        Mismatches::resolve((int) $rows[0]['id']);
        $this->assertNull(Mismatches::find((int) $rows[0]['id']));
        $this->assertSame('charge', Mismatches::find((int) $rows[1]['id'])['kind'] ?? null);
        Capsule::$fail = new \RuntimeException('down');
        $this->assertSame([], Mismatches::list());
    }

    public function testRunAgainstThePanel(): void
    {
        World::service(501, 1, 'Active', 'demo1234', 42);
        World::service(502, 1, 'Suspended', 'demo502', 43);
        World::service(601, 2, 'Active', 'eu601', 0);
        World::lines($this->panel, [line(42), line(43, ['external_ref' => '502']), line(90, ['external_ref' => '601'])],
            [['id' => 5, 'line_id' => 42, 'external_ref' => '501', 'kind' => 'renew', 'status' => 'pending', 'method' => 'manual', 'amount_cents' => 500, 'currency' => 'EUR', 'created_at' => '2026-11-28T10:00:00Z', 'paid_at' => null]]);
        $p = Panels::find(1);
        $this->assertNotNull($p);
        $r = Reconciler::run($p, Panels::client($p), ManagerSettings::load());
        $this->assertSame(['ok' => true, 'error' => '', 'count' => 3], $r);
        $kinds = array_map(static fn (array $m): string => (string) $m['kind'], Mismatches::list('', false, 1));
        $this->assertSame(['no_service', 'status', 'charge'], $kinds, '601 is on the other server; 502 runs while suspended; the panel took an order on 501');
        $this->assertSame('ipk_main_key_abcdef', substr($this->panel->requests[0]['headers']['Authorization'], 7), 'the server\'s Access Hash');
        $this->assertStringContainsString('/api/v1/lines?after=0&limit=500', $this->panel->requests[0]['url']);
    }

    public function testPagesOfLines(): void
    {
        $this->panel->on('GET /lines', 200, ['lines' => [line(1, ['external_ref' => ''])], 'next_after' => 1]);
        $this->panel->on('GET /lines', 200, ['lines' => [line(2, ['external_ref' => ''])], 'next_after' => null]);
        $this->panel->on('GET /lines/panel-orders', 200, ['orders' => [['id' => 1]], 'next_after' => 1]);
        $this->panel->on('GET /lines/panel-orders', 200, ['orders' => [['id' => 2]], 'next_after' => null]);
        $c = Panels::client(Panels::find(1) ?? throw new \LogicException());
        $this->assertSame([1, 2], array_map(static fn (array $l): mixed => $l['id'], $c->allLines()));
        $this->assertSame([1, 2], array_map(static fn (array $o): mixed => $o['id'], $c->panelOrders()));
        $this->assertStringContainsString('after=1', $this->panel->requests[1]['url']);
    }

    public function testAPanelWithoutTheOrdersEndpoint(): void
    {
        World::service(501, 1, 'Suspended', 'demo1234', 42);
        $this->panel->on('GET /lines', 200, ['lines' => [line(42)], 'next_after' => null]);
        $p = Panels::find(1) ?? throw new \LogicException();
        $this->assertTrue(Reconciler::run($p, Panels::client($p), ManagerSettings::load())['ok'], 'an older panel answers 404: no charge check, the rest works');
        $this->assertSame(['all' => 1, 'status' => 1], Mismatches::counts());

        $this->panel->fail('GET /lines/panel-orders', 'bad_request', 'invalid line id', 400)->fail('GET /lines/panel-orders', 'internal_error', 'boom', 500);
        $this->assertTrue(Reconciler::run($p, Panels::client($p, retries: 0), ManagerSettings::load())['ok'], 'there it is GET /lines/{id}: 400, the rest works');
        $this->assertSame(['all' => 1, 'status' => 1], Mismatches::counts());

        $r = Reconciler::run($p, Panels::client($p, retries: 0), ManagerSettings::load());
        $this->assertFalse($r['ok']);
        $this->assertSame('boom. [internal_error]', $r['error']);
        $this->assertSame(['all' => 1, 'status' => 1], Mismatches::counts(), 'a failed run keeps what the last one found');
    }

    public function testRunAll(): void
    {
        World::service(501, 1, 'Suspended', 'demo1234', 42);
        World::lines($this->panel, [line(42)]);
        $calls = [];
        $sum = Reconciler::runAll(ManagerSettings::load(), static function ($p) use (&$calls) {
            $calls[] = $p->id;
            return $p->id === 2 ? 'not a client' : Panels::client($p);
        });
        $this->assertSame([2, 1], $calls, 'by name (the second has none); the disabled server is left out');
        $this->assertSame([1], array_keys($sum['panels']));
        $this->assertSame(['name' => 'Main', 'ok' => true, 'error' => '', 'count' => 1], $sum['panels'][1]);
        $this->assertSame(['all' => 1, 'status' => 1], $sum['open']);
        $this->assertSame($sum, ManagerSettings::state('last_run'));
    }
}
