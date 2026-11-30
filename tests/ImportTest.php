<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Activity;
use IptvOs\Whmcs\Db;
use IptvOs\Whmcs\DbActivityLog;
use IptvOs\Whmcs\Importer;
use IptvOs\Whmcs\ManagerSettings;
use IptvOs\Whmcs\Panels;
use IptvOs\Whmcs\ServerSync;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/** The import of a panel's lines into WHMCS, and WHMCS' Server Sync. */
final class ImportTest extends TestCase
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

    private const OPT = ['new_clients' => true, 'no_email_client' => 0, 'no_product' => 0, 'foreign_refs' => false];

    public function testPlan(): void
    {
        $lines = [
            line(1, ['external_ref' => '', 'customer_email' => 'Alex@Example.com']),              // an existing client
            line(2, ['external_ref' => '', 'customer_email' => 'new@example.net']),              // a new client
            line(3, ['external_ref' => '', 'customer_email' => '', 'notes' => 'Paid by sam@example.net, 3 months']), // the address in the notes
            line(4, ['external_ref' => '', 'customer_email' => '']),                             // no e-mail
            line(5, ['external_ref' => '', 'customer_email' => 'x@example.net', 'package_id' => 99]), // no product has the package
            line(6, ['external_ref' => '', 'kind' => 'restream']),
            line(7, ['external_ref' => '', 'customer_email' => 'box@example.net', 'kind' => 'mag']), // the MAG product
            line(8, ['external_ref' => '501']),                                                  // WHMCS has it
            line(9, ['external_ref' => '9999', 'customer_email' => 'gone@example.net']),         // linked to a service that is gone
            line(10, ['external_ref' => '', 'customer_email' => 'fam@example.net', 'package_id' => 12]), // the annual package of Family
            line(11, ['external_ref' => '', 'customer_email' => 'not-an-address']),
            line(12, ['external_ref' => '', 'customer_email' => 'sub@example.net', 'own' => false]), // an account below the key's
        ];
        $clients = ['alex@example.com' => ['id' => 100, 'name' => 'Alex Moreno']];
        $products = Importer::products();
        $plan = Importer::plan($lines, [501], $clients, $products, [7 => 30, 99 => 30, 12 => 365], self::OPT);
        $by = [];
        foreach ($plan as $r) {
            $by[$r['line_id']] = $r;
        }
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 9, 10, 11], array_keys($by), 'line 8 is in WHMCS already, line 12 not the key\'s');
        $this->assertSame(['planned', 100, 0, 10, 'monthly'], [$by[1]['state'], $by[1]['client_id'], $by[1]['new_client'], $by[1]['product_id'], $by[1]['cycle']]);
        $this->assertSame(['planned', 0, 1, 'new@example.net'], [$by[2]['state'], $by[2]['client_id'], $by[2]['new_client'], $by[2]['email']]);
        $this->assertSame('sam@example.net', $by[3]['email']);
        $this->assertSame(['skipped', 'no_email'], [$by[4]['state'], $by[4]['note']]);
        $this->assertSame(['skipped', 'no_product'], [$by[5]['state'], $by[5]['note']]);
        $this->assertSame(['skipped', 'restream'], [$by[6]['state'], $by[6]['note']]);
        $this->assertSame([12, 'Box'], [$by[7]['product_id'], $by[7]['product']]);
        $this->assertSame(['skipped', 'foreign_ref', '9999'], [$by[9]['state'], $by[9]['note'], $by[9]['ref']], 'linked elsewhere: not by default');
        $this->assertSame([11, 'annually'], [$by[10]['product_id'], $by[10]['cycle']], 'the product with the package for a cycle');
        $this->assertSame(['skipped', 'no_email'], [$by[11]['state'], $by[11]['note']], 'not an address');

        $plan = Importer::plan($lines, [501], $clients, $products, [7 => 30], ['new_clients' => false, 'no_email_client' => 101, 'no_product' => 10, 'foreign_refs' => true]);
        $by = [];
        foreach ($plan as $r) {
            $by[$r['line_id']] = $r;
        }
        $this->assertSame(['no_client', '9999'], [$by[9]['note'], $by[9]['ref']], 'linked elsewhere, by choice: planned like any line (here: no client for its e-mail)');
        $this->assertArrayNotHasKey(12, $by);
        $this->assertSame(['skipped', 'no_client'], [$by[2]['state'], $by[2]['note']]);
        $this->assertSame(['planned', 101, 'assigned'], [$by[4]['state'], $by[4]['client_id'], $by[4]['note']]);
        $this->assertSame(['skipped', 'no_client', 10], [$by[5]['state'], $by[5]['note'], $by[5]['product_id']], 'the fallback product');
    }

    public function testProductAndCycle(): void
    {
        $p = [World::product(1, 'Free', '7', ['paytype' => 'free']), World::product(2, 'Once', '8', ['paytype' => 'onetime']), World::product(3, 'Q', '0', ['configoption3' => '9'])];
        $this->assertSame([1, 'Free', 'free'], Importer::product($p, 'line', 7, 30));
        $this->assertSame([2, 'Once', 'onetime'], Importer::product($p, 'line', 8, 30));
        $this->assertSame([3, 'Q', 'quarterly'], Importer::product($p, 'line', 9, 90));
        $this->assertSame([0, '', ''], Importer::product($p, 'mag', 7, 30));
        $this->assertSame([0, '', ''], Importer::product($p, 'line', 0, 30));
        $this->assertSame(['monthly', 'quarterly', 'semiannually', 'annually'], [Importer::cycleFor('recurring', 30), Importer::cycleFor('recurring', 90), Importer::cycleFor('recurring', 180), Importer::cycleFor('recurring', 365)]);
        $this->assertSame(['new_clients' => false, 'no_email_client' => 5, 'no_product' => 0, 'foreign_refs' => false], Importer::options(['new_clients' => '', 'no_email_client' => '5', 'no_product' => '-3']));
        $this->assertTrue(Importer::options(['foreign_refs' => '1'])['foreign_refs']);
        $this->assertTrue(Importer::options([])['new_clients']);
    }

    /** Dry run, then the import a chunk at a time. */
    public function testScanAndImport(): void
    {
        World::service(501, 1, 'Active', 'demo1234', 42);
        $this->panel->on('GET /lines', 200, ['lines' => [
            line(42),
            line(43, ['external_ref' => '', 'username' => 'old43', 'customer_email' => 'alex@example.com', 'status' => 'suspended', 'exp_date' => '2027-02-01T00:00:00Z', 'created_at' => '2025-06-01T00:00:00Z']),
            line(44, ['external_ref' => '', 'username' => 'old44', 'customer_email' => 'new@example.net']),
            line(45, ['external_ref' => '', 'username' => 'old45', 'customer_email' => 'new@example.net', 'exp_date' => null]),
            line(46, ['external_ref' => '', 'customer_email' => '']),
        ], 'next_after' => null]);
        $this->panel->on('GET /packages', 200, ['packages' => [['id' => 7, 'duration_days' => 30]]]);
        $p = Panels::find(1) ?? throw new \LogicException();
        $batch = Importer::scan($p, Panels::client($p), self::OPT);
        $this->assertSame($batch, ManagerSettings::state('import_batch'));
        $this->assertSame(['planned' => 3, 'skipped' => 1, 'done' => 0, 'failed' => 0], Importer::counts($batch));
        $this->assertSame([], World::commands(), 'a dry run changes nothing in WHMCS');
        $this->assertSame([], $this->panel->writes(), '… or in the panel');

        foreach ([43, 44, 45] as $line) {
            $this->panel->on('GET /lines/' . $line, 200, line($line, ['external_ref' => '', 'username' => 'old' . $line, 'status' => $line === 43 ? 'suspended' : 'active',
                'exp_date' => $line === 45 ? null : '2027-02-01T00:00:00Z', 'created_at' => '2025-06-01T00:00:00Z']));
            $this->panel->on('POST /lines/' . $line . '/external-ref', 200, line($line));
            $this->panel->on('GET /lines/' . $line . '/access', 200, ['kind' => 'line', 'server' => 'http://tv.example.net', 'username' => 'old' . $line, 'password' => $line === 44 ? null : 'pw' . $line]);
        }
        World::answer('GetPaymentMethods', ['result' => 'success', 'paymentmethods' => ['paymentmethod' => [['module' => 'banktransfer', 'displayname' => 'Bank']]]]);
        World::answer('AddClient', ['result' => 'success', 'clientid' => 300]);
        World::answer('AddOrder', ['result' => 'success', 'orderid' => 900, 'serviceids' => '700'], ['result' => 'success', 'orderid' => 901, 'serviceids' => '701'], ['result' => 'success', 'orderid' => 902, 'serviceids' => '702']);

        $GLOBALS['iptvos_test_localapi'] = [];
        $this->assertSame(2, Importer::next($batch, $p, Panels::client($p), new DbActivityLog(), 1, 2), 'a chunk');
        $this->assertSame(['planned' => 1, 'skipped' => 1, 'done' => 2, 'failed' => 0], Importer::counts($batch));
        $cmds = World::commands();
        $this->assertSame(['GetPaymentMethods', 'AddOrder', 'AcceptOrder', 'UpdateClientProduct', 'ModuleCustom', 'AddClient', 'AddOrder', 'AcceptOrder', 'UpdateClientProduct', 'ModuleCustom'], $cmds);
        $order = $GLOBALS['iptvos_test_localapi'][1][1];
        $this->assertSame(['clientid' => 100, 'pid' => [10], 'billingcycle' => ['monthly'], 'paymentmethod' => 'banktransfer', 'noinvoice' => true, 'noinvoiceemail' => true, 'noemail' => true], $order);
        $this->assertSame(['orderid' => 900, 'autosetup' => false, 'sendemail' => false], $GLOBALS['iptvos_test_localapi'][2][1], 'accepted without provisioning');
        $this->assertSame(['serviceid' => 700, 'status' => 'Suspended', 'serviceusername' => 'old43', 'nextduedate' => '2027-02-01', 'regdate' => '2025-06-01', 'servicepassword' => 'pw43'], $GLOBALS['iptvos_test_localapi'][3][1]);
        $this->assertSame(['serviceid' => 700, 'func_name' => 'SyncFromPanel'], $GLOBALS['iptvos_test_localapi'][4][1], 'the module saves the Line ID');
        $add = World::call('AddClient');
        $this->assertSame(['new', 'Customer', 'new@example.net', true, true], [$add['firstname'], $add['lastname'], $add['email'], $add['skipvalidation'], $add['noemail']]);
        $this->assertSame(['external_ref' => '700'], $this->panel->writes()[0]['body']);
        $this->assertSame('whmcs:700:import:43', $this->panel->writes()[0]['headers']['Idempotency-Key']);
        $upd = World::call('UpdateClientProduct');
        $this->assertArrayNotHasKey('servicepassword', $upd, 'the panel did not give the password');

        // the next chunk: the client made for line 44 is found again for line 45
        Capsule::$tables['tblclients'][] = ['id' => 300, 'firstname' => 'new', 'lastname' => 'Customer', 'email' => 'new@example.net'];
        $this->assertSame(1, Importer::next($batch, $p, Panels::client($p), new DbActivityLog(), 1));
        $this->assertSame(0, Importer::next($batch, $p, Panels::client($p), new DbActivityLog(), 1), 'done');
        $this->assertSame(1, count(array_filter(World::commands(), static fn (string $c): bool => $c === 'AddClient')), 'one client for both lines');
        $this->assertArrayNotHasKey('nextduedate', World::call('UpdateClientProduct'), 'a line that never expires keeps WHMCS\' date');
        $rows = Importer::batch($batch);
        $this->assertSame([700, 701, 702], array_values(array_filter(array_map(static fn (array $r): mixed => $r['service_id'], $rows))));
        $this->assertSame(['import', 'import', 'import'], array_column(Capsule::$tables[Activity::TABLE], 'action'));
    }

    public function testAFailedLineIsUndone(): void
    {
        $this->panel->on('GET /lines', 200, ['lines' => [line(43, ['external_ref' => '', 'customer_email' => 'alex@example.com']), line(44, ['external_ref' => '', 'customer_email' => 'alex@example.com'])], 'next_after' => null]);
        $this->panel->on('GET /packages', 200, ['packages' => []]);
        $p = Panels::find(1) ?? throw new \LogicException();
        $batch = Importer::scan($p, Panels::client($p), self::OPT);
        $this->panel->on('GET /lines/43', 200, line(43, ['external_ref' => '']));
        $this->panel->fail('POST /lines/43/external-ref', 'external_ref_taken', 'Taken', 409);
        $this->panel->on('GET /lines/44', 200, line(44, ['external_ref' => '777']));
        World::answer('GetPaymentMethods', ['result' => 'success', 'paymentmethods' => ['paymentmethod' => [['module' => 'paypal']]]]);
        World::answer('AddOrder', ['result' => 'success', 'orderid' => 900, 'serviceids' => '700']);
        $this->assertSame(2, Importer::next($batch, $p, Panels::client($p), new DbActivityLog(), 1));
        $this->assertSame(['planned' => 0, 'skipped' => 0, 'done' => 0, 'failed' => 2], Importer::counts($batch));
        $this->assertSame(['GetPaymentMethods', 'AddOrder', 'CancelOrder', 'DeleteOrder'], World::commands(), 'the order of the line that could not be linked is removed; line 44 changed since the dry run');
        $rows = Importer::batch($batch);
        $this->assertSame('Taken. [external_ref_taken]', $rows[0]['message']);
        $this->assertStringContainsString('linked to service 777 since the dry run', (string) $rows[1]['message']);
        $a = Capsule::$tables[Activity::TABLE];
        $this->assertSame(['error', 'external_ref_taken'], [$a[0]['result'], $a[0]['error_code']]);
    }

    public function testWhmcsRefusals(): void
    {
        $this->panel->on('GET /lines', 200, ['lines' => [line(43, ['external_ref' => '', 'customer_email' => 'alex@example.com'])], 'next_after' => null]);
        $this->panel->on('GET /packages', 200, ['packages' => []]);
        $this->panel->on('GET /lines/43', 200, line(43, ['external_ref' => '']));
        $p = Panels::find(1) ?? throw new \LogicException();
        $batch = Importer::scan($p, Panels::client($p), self::OPT);
        World::answer('GetPaymentMethods', ['result' => 'success', 'paymentmethods' => ['paymentmethod' => []]]);
        Importer::next($batch, $p, Panels::client($p), new DbActivityLog());
        $this->assertStringContainsString('no active payment gateway', (string) Importer::batch($batch)[0]['message']);

        $batch = Importer::scan($p, Panels::client($p), self::OPT);
        World::answer('GetPaymentMethods', ['result' => 'success', 'paymentmethods' => ['paymentmethod' => [['module' => 'paypal']]]]);
        World::answer('AddOrder', ['result' => 'error', 'message' => 'Invalid Product ID']);
        Importer::next($batch, $p, Panels::client($p), new DbActivityLog());
        $this->assertSame('AddOrder: Invalid Product ID. [whmcs]', Importer::batch($batch)[0]['message']);

        $batch = Importer::scan($p, Panels::client($p), self::OPT);
        World::answer('AddOrder', ['result' => 'success', 'orderid' => 1]);
        Importer::next($batch, $p, Panels::client($p), new DbActivityLog());
        $this->assertSame('AddOrder made no service. [whmcs]', Importer::batch($batch)[0]['message']);
        $this->assertSame([], Importer::batch(''));
        Capsule::$fail = new \RuntimeException('down');
        $this->assertSame([], Importer::batch($batch));
        $this->assertSame([], Importer::products());
    }

    /** 500 lines: planned in one dry run, imported 25 per request. */
    public function testFiveHundredLines(): void
    {
        $lines = [];
        for ($i = 1; $i <= 500; $i++) {
            $lines[] = line(1000 + $i, ['external_ref' => '', 'username' => 'u' . $i, 'customer_email' => 'c' . $i . '@example.net']);
        }
        $this->panel->on('GET /lines', 200, ['lines' => $lines, 'next_after' => null]);
        $this->panel->on('GET /packages', 200, ['packages' => [['id' => 7, 'duration_days' => 30]]]);
        $p = Panels::find(1) ?? throw new \LogicException();
        $batch = Importer::scan($p, Panels::client($p), self::OPT);
        $this->assertSame(500, Importer::counts($batch)['planned']);
        $this->assertSame(Importer::CHUNK, 25);
        $answers = [];
        for ($i = 1; $i <= 500; $i++) {
            $this->panel->on('GET /lines/' . (1000 + $i), 200, line(1000 + $i, ['external_ref' => '']));
            $this->panel->on('POST /lines/' . (1000 + $i) . '/external-ref', 200, line(1000 + $i));
            $answers[] = ['result' => 'success', 'orderid' => $i, 'serviceids' => (string) (5000 + $i)];
        }
        World::answer('AddOrder', ...$answers);
        World::answer('GetPaymentMethods', ['result' => 'success', 'paymentmethods' => ['paymentmethod' => [['module' => 'paypal']]]]);
        $held = [];
        Importer::$sleep = static function (float $s) use (&$held): void {
            World::$slept[] = $s;
            $held[] = Importer::emailPreSend(['messagename' => 'New Order Notification', 'relid' => 1]) + Importer::emailPreSend(['messagename' => 'Order Confirmation', 'relid' => 1]);
        };
        for ($requests = 0; $requests < 30; $requests++) {
            $done = Importer::next($batch, $p, Panels::client($p), new DbActivityLog());
            if ($done === 0) {
                break;
            }
        }
        $this->assertSame(20, $requests, '500 lines in 20 requests of 25');
        $this->assertSame(['planned' => 0, 'skipped' => 0, 'done' => 500, 'failed' => 0], Importer::counts($batch));
        $this->assertCount(480, World::$slept, 'a pause before every line but the first of a request: 4 panel calls a second at most');
        $this->assertLessThanOrEqual(Importer::LINE_SECONDS, max(World::$slept));
        $this->assertSame(array_fill(0, 480, ['abortsend' => true]), $held, 'while the import runs, WHMCS\' admin order notification is held back, nothing else');
        $this->assertSame([], Importer::emailPreSend(['messagename' => 'New Order Notification', 'relid' => 1]), 'after it, it goes again');
    }

    /** The key's rate limit: the line waits as planned, its order is removed, the import goes on after Retry-After. */
    public function testTheRateLimitPausesTheImport(): void
    {
        $this->panel->on('GET /lines', 200, ['lines' => [
            line(43, ['external_ref' => '', 'customer_email' => 'alex@example.com']),
            line(44, ['external_ref' => '', 'customer_email' => 'new@example.net']),
            line(45, ['external_ref' => '', 'customer_email' => 'alex@example.com']),
        ], 'next_after' => null]);
        $this->panel->on('GET /packages', 200, ['packages' => []]);
        $p = Panels::find(1) ?? throw new \LogicException();
        $batch = Importer::scan($p, Panels::client($p), self::OPT);
        foreach ([43, 44, 45] as $line) {
            $this->panel->on('GET /lines/' . $line, 200, line($line, ['external_ref' => '']));
        }
        $this->panel->on('POST /lines/43/external-ref', 200, line(43));
        $limited = ['error' => ['code' => 'rate_limited', 'message' => 'Too many requests']];
        $this->panel->on('POST /lines/44/external-ref', 429, $limited, ['retry-after' => '60'])->on('POST /lines/44/external-ref', 200, line(44));
        $this->panel->on('POST /lines/45/external-ref', 200, line(45));
        World::answer('GetPaymentMethods', ['result' => 'success', 'paymentmethods' => ['paymentmethod' => [['module' => 'paypal']]]]);
        World::answer('AddClient', ['result' => 'success', 'clientid' => 300]);
        World::answer('AddOrder', ['result' => 'success', 'orderid' => 900, 'serviceids' => '700'], ['result' => 'success', 'orderid' => 901, 'serviceids' => '701'],
            ['result' => 'success', 'orderid' => 902, 'serviceids' => '702'], ['result' => 'success', 'orderid' => 903, 'serviceids' => '703']);

        $this->assertSame(1, Importer::next($batch, $p, Panels::client($p), new DbActivityLog(), 1));
        $this->assertSame(['planned' => 2, 'skipped' => 0, 'done' => 1, 'failed' => 0], Importer::counts($batch), 'line 44 is not failed: it waits');
        $this->assertCount(1, array_filter($this->panel->requests, static fn (array $r): bool => $r['path'] === '/lines/44/external-ref'), 'no retry after 1 and 2 seconds: the minute is used up');
        $this->assertSame(['CancelOrder', 'DeleteOrder'], array_slice(World::commands(), -2), 'its order is removed');
        $this->assertSame(60, Importer::waitSeconds());
        $this->assertSame([], array_filter(Capsule::$tables[Activity::TABLE], static fn (array $a): bool => $a['result'] !== 'success'), 'no error in the activity');
        $html = (new \IptvOs\Whmcs\Manager('addonmodules.php?module=iptvos', 1))->handle(['page' => 'import'], ['do' => 'import_run', 'batch' => $batch, 'iptvos_csrf' => \IptvOs\Whmcs\Csrf::token()], 'POST')->html;
        $this->assertStringContainsString('the import goes on by itself in 60 seconds', $html);
        $this->assertStringContainsString('},60500);</script>', $html, 'the page sends itself again after the wait');

        $requests = count($this->panel->requests);
        $this->assertSame(0, Importer::next($batch, $p, Panels::client($p), new DbActivityLog(), 1), 'nothing during the wait');
        $this->assertCount($requests, $this->panel->requests);

        // WHMCS has the client made for line 44: the next try uses it
        Capsule::$tables['tblclients'][] = ['id' => 300, 'firstname' => 'new', 'lastname' => 'Customer', 'email' => 'new@example.net'];
        Db::$now = Db::now()->modify('+61 seconds');
        $this->assertSame(0, Importer::waitSeconds());
        $this->assertSame(2, Importer::next($batch, $p, Panels::client($p), new DbActivityLog(), 1));
        $this->assertSame(['planned' => 0, 'skipped' => 0, 'done' => 3, 'failed' => 0], Importer::counts($batch));
        $this->assertSame(1, count(array_filter(World::commands(), static fn (string $c): bool => $c === 'AddClient')), 'one client');
    }

    public function testServerSync(): void
    {
        $accounts = ServerSync::accounts([
            line(42, ['customer_email' => 'alex@example.com']),
            line(43, ['username' => 'tv43', 'status' => 'banned', 'customer_email' => '', 'notes' => '', 'created_at' => 'bad']),
            line(44, ['kind' => 'restream']),
        ]);
        $this->assertSame([
            ['email' => 'alex@example.com', 'username' => 'demo1234', 'domain' => '', 'uniqueIdentifier' => 'demo1234', 'product' => '7', 'primaryip' => '', 'created' => '2026-11-28 10:00:00', 'status' => 'Active'],
            ['email' => '', 'username' => 'tv43', 'domain' => '', 'uniqueIdentifier' => 'tv43', 'product' => '7', 'primaryip' => '', 'created' => '', 'status' => 'Suspended'],
        ], $accounts);
        $meta = iptvos_MetaData();
        $this->assertSame(['username', 'configoption1'], [$meta['ListAccountsUniqueIdentifierField'], $meta['ListAccountsProductField']]);

        $this->panel->on('GET /lines', 200, ['lines' => [line(42)], 'next_after' => null]);
        $params = ['serverhostname' => 'panel.example.com', 'serversecure' => true, 'serveraccesshash' => 'ipk_main_key_abcdef'];
        $r = iptvos_ListAccounts($params);
        $this->assertTrue($r['success']);
        $this->assertSame('demo1234', $r['accounts'][0]['username'] ?? null);
        \IptvOs\Whmcs\Module::$transport = (new FakePanel())->fail('GET /lines', 'unauthorized', 'Invalid API key', 401);
        $this->assertSame(['success' => false, 'error' => 'Invalid API key. [unauthorized]'], iptvos_ListAccounts($params));
    }
}
