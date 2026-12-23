<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Activity;
use IptvOs\Whmcs\DbActivityLog;
use IptvOs\Whmcs\Fixer;
use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\Panel;
use IptvOs\Whmcs\Panels;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/** The one-click fixes of the reconciliation. */
final class FixerTest extends TestCase
{
    private FakePanel $panel;
    private Panel $p;
    private Fixer $fixer;

    protected function setUp(): void
    {
        $this->panel = World::make();
        $this->p = Panels::find(1) ?? throw new \LogicException();
        $this->fixer = new Fixer(new DbActivityLog(), 1, Lang::get('en'));
    }

    protected function tearDown(): void
    {
        World::done();
    }

    /** @return array<string,mixed> */
    private static function row(string $fix, int $service = 501, int $line = 42): array
    {
        return ['id' => 1, 'server_id' => 1, 'kind' => 'x', 'fix' => $fix, 'service_id' => $service, 'line_id' => $line, 'detail' => []];
    }

    /** @return list<array<string,mixed>> */
    private static function activity(): array
    {
        return Capsule::$tables[Activity::TABLE];
    }

    public function testSuspendAndUnsuspendOnlyThePanel(): void
    {
        $this->panel->on('POST /lines/42/suspend', 200, line(42, ['status' => 'suspended']));
        $this->panel->on('POST /lines/42/unsuspend', 200, line(42));
        $this->assertSame('success', $this->fixer->apply(self::row('suspend'), $this->p, Panels::client($this->p)));
        $this->assertSame('success', $this->fixer->apply(self::row('unsuspend'), $this->p, Panels::client($this->p)));
        $w = $this->panel->writes();
        $this->assertSame(['reason' => 'WHMCS reconciliation'], $w[0]['body']);
        $this->assertStringStartsWith('whmcs:501:suspend:fix-', $w[0]['headers']['Idempotency-Key']);
        $this->assertSame([], World::commands(), 'WHMCS\' own status stays');
        $a = self::activity();
        $this->assertSame(['fix-suspend', 'fix-unsuspend'], array_column($a, 'action'));
        $this->assertSame([501, 1, 1, 'success'], [$a[0]['service_id'], $a[0]['server_id'], $a[0]['admin_id'], $a[0]['result']]);
        $this->assertStringStartsWith('whmcs:501:suspend:fix-', (string) $a[0]['idempotency_key']);
    }

    public function testRelinkSetsTheRefThenSyncs(): void
    {
        $this->panel->on('POST /lines/62/external-ref', 200, line(62));
        $this->assertSame('success', $this->fixer->apply(self::row('relink', 602, 62), $this->p, Panels::client($this->p)));
        $w = $this->panel->writes()[0];
        $this->assertSame(['external_ref' => '602'], $w['body']);
        $this->assertSame('whmcs:602:relink:62', $w['headers']['Idempotency-Key']);
        $this->assertSame(['ModuleCustom'], World::commands());
        $this->assertSame(['serviceid' => 602, 'func_name' => 'SyncFromPanel'], World::call('ModuleCustom'));
        $this->assertSame('fix-relink', self::activity()[0]['action']);
    }

    public function testSyncAndCreateRunTheModule(): void
    {
        $this->assertSame('success', $this->fixer->apply(self::row('sync', 607, 67), $this->p, Panels::client($this->p)));
        World::answer('ModuleCreate', ['result' => 'error', 'message' => 'Not enough credits. [insufficient_credits]']);
        $this->assertSame('Not enough credits. [insufficient_credits]', $this->fixer->apply(self::row('create', 601, 0), $this->p, Panels::client($this->p)));
        $this->assertSame(['ModuleCustom', 'ModuleCreate'], World::commands());
        $this->assertSame(['serviceid' => 601], World::call('ModuleCreate'));
        $this->assertSame([], $this->panel->requests, 'the module itself talks to the panel');
        World::answer('ModuleCustom', ['result' => 'error']);
        $this->assertSame('ModuleCustom failed', $this->fixer->apply(self::row('sync'), $this->p, Panels::client($this->p)));
    }

    public function testRenewUsesTheInvoicesKey(): void
    {
        World::service(612, 1, 'Active', 'u612', 72);
        Capsule::$tables['tblinvoices'] = [['id' => 88, 'status' => 'Paid']];
        Capsule::$tables['tblinvoiceitems'] = [['invoiceid' => 88, 'relid' => 612, 'type' => 'Hosting']];
        $this->panel->on('POST /lines/72/renew', 200, line(72));
        $this->assertSame('success', $this->fixer->apply(self::row('renew', 612, 72), $this->p, Panels::client($this->p)));
        $w = $this->panel->writes()[0];
        $this->assertSame('whmcs:612:renew:88', $w['headers']['Idempotency-Key'], 'the module\'s own key: a renewal of this invoice never charges twice');
        $this->assertSame(['package_id' => 7], $w['body']);

        $this->panel = new FakePanel();
        \IptvOs\Whmcs\Module::$transport = $this->panel;
        $this->panel->on('POST /lines/72/renew', 200, line(72), ['idempotent-replayed' => 'true']);
        $this->assertSame('success', $this->fixer->apply(self::row('renew', 612, 72), $this->p, Panels::client($this->p)), 'renewed once for the invoice: fixed');
        $a = self::activity();
        $this->assertSame(['success', 'Already renewed for invoice #88: the panel did not charge or extend again.'], [end($a)['result'], end($a)['message']]);
    }

    public function testChangePackage(): void
    {
        World::service(615, 1, 'Active', 'u615', 75, '2027-01-01', 11, 100, 'Annually');
        $this->panel->on('POST /lines/75/change-package', 200, ['line' => line(75), 'charged' => 3]);
        $this->assertSame('success', $this->fixer->apply(self::row('change_package', 615, 75), $this->p, Panels::client($this->p)));
        $this->assertSame(['package_id' => 12], $this->panel->writes()[0]['body']);
        $this->assertSame('fix-change-package', self::activity()[0]['action']);
        $this->assertSame('No package is chosen in the product\'s Module Settings.', $this->fixer->apply(self::row('change_package', 999, 75), $this->p, Panels::client($this->p)));
    }

    public function testErrorsAndRowsWithoutAFix(): void
    {
        $this->panel->fail('POST /lines/42/suspend', 'line_banned', 'The line is banned', 409);
        $this->assertSame('The line is banned. [line_banned]', $this->fixer->apply(self::row('suspend'), $this->p, Panels::client($this->p)));
        $a = self::activity()[0];
        $this->assertSame(['error', 'line_banned'], [$a['result'], $a['error_code']]);
        $none = 'This row has no automatic fix; check it and mark it reviewed.';
        foreach (['', 'import', 'delete'] as $fix) {
            $this->assertSame($none, $this->fixer->apply(self::row($fix), $this->p, Panels::client($this->p)), $fix);
        }
        $this->assertSame($none, $this->fixer->apply(self::row('suspend', 0), $this->p, Panels::client($this->p)), 'no service');
        $this->assertSame($none, $this->fixer->apply(self::row('suspend', 501, 0), $this->p, Panels::client($this->p)), 'no line');
    }
}
