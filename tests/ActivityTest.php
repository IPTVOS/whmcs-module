<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Activity;
use IptvOs\Whmcs\Client;
use IptvOs\Whmcs\DbActivityLog;
use IptvOs\Whmcs\Migrations;
use IptvOs\Whmcs\ModuleCall;
use IptvOs\Whmcs\NullActivityLog;
use IptvOs\Whmcs\Provisioner;
use IptvOs\Whmcs\Service;
use IptvOs\Whmcs\Settings;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

final class ActivityTest extends TestCase
{
    protected function setUp(): void
    {
        Capsule::reset();
        DbActivityLog::forget();
    }

    public function testFromResult(): void
    {
        $ok = Activity::fromResult('create', 501, 'success', 'whmcs:501:create:1', 2, 1, 120);
        $this->assertTrue($ok->ok);
        $this->assertSame(['', ''], [$ok->message, $ok->errorCode]);
        $err = Activity::fromResult('renew', 501, 'Not enough credits. [insufficient_credits]');
        $this->assertFalse($err->ok);
        $this->assertSame('insufficient_credits', $err->errorCode);
        $this->assertSame('Not enough credits. [insufficient_credits]', $err->message);
        $this->assertSame('', Activity::fromResult('create', 501, 'No package is chosen.')->errorCode, 'the module\'s own refusal has no code');
    }

    public function testRow(): void
    {
        $row = (new Activity('create', 0, false, str_repeat('x', 3000), 'c', 'k', 0, 0, -5))
            ->row(new \DateTimeImmutable('2026-11-28 10:00:00', new \DateTimeZone('UTC')));
        $this->assertSame('2026-11-28 10:00:00', $row['created_at']);
        $this->assertSame([null, null, null], [$row['service_id'], $row['server_id'], $row['admin_id']]);
        $this->assertSame('error', $row['result']);
        $this->assertSame(2000, strlen((string) $row['message']));
        $this->assertSame(0, $row['duration_ms']);
    }

    public function testWritesWhenTheTableIsThere(): void
    {
        $log = new DbActivityLog(['ipk_secretkey']);
        $log->record(Activity::fromResult('create', 501, 'success'));
        $this->assertArrayNotHasKey(Activity::TABLE, Capsule::$tables, 'no addon, no table: nothing');

        DbActivityLog::forget();
        (new Migrations(Capsule::schema()))->install();
        $log->record(Activity::fromResult('renew', 501, 'Bad key ipk_secretkey. [unauthorized]', 'whmcs:501:renew:9', 2, 1, 37));
        $rows = Capsule::$tables[Activity::TABLE];
        $this->assertCount(1, $rows);
        $this->assertSame('renew', $rows[0]['action']);
        $this->assertSame(501, $rows[0]['service_id']);
        $this->assertSame('unauthorized', $rows[0]['error_code']);
        $this->assertSame('Bad key ********. [unauthorized]', $rows[0]['message'], 'the key is masked');
        $this->assertSame('whmcs:501:renew:9', $rows[0]['idempotency_key']);
        $this->assertSame(37, $rows[0]['duration_ms']);
    }

    public function testAFailedWriteDoesNotFailTheCall(): void
    {
        Capsule::$fail = new \RuntimeException('database down');
        (new DbActivityLog())->record(Activity::fromResult('create', 501, 'success'));
        (new NullActivityLog())->record(Activity::fromResult('create', 501, 'success'));
        $this->addToAssertionCount(1);
    }

    public function testModuleCallRecordsTheResultAndTheKey(): void
    {
        $panel = (new FakePanel())->on('POST /lines', 201, line(42));
        $client = new Client('https://panel.example.com', 'ipk_k', $panel, null, 30, 2, static function (int $s): void {
        });
        $prov = new Provisioner($client, new MemoryStore(), 'ipk_k', static fn (): int => 1764320000);
        $log = new class () implements \IptvOs\Whmcs\ActivityLog {
            /** @var list<Activity> */
            public array $got = [];

            public function record(Activity $a): void
            {
                $this->got[] = $a;
            }
        };
        $t = 10.0;
        $call = new ModuleCall($prov, $log, 3, 7, static function () use (&$t): float {
            return $t += 0.25;
        });
        $svc = new Service(501, new Settings(['package' => 7]), 'demo1234', 'Pass1234');
        $this->assertSame('success', $call->run('create', $svc, static fn (Provisioner $p, Service $s): string => $p->create($s)));
        $a = $log->got[0];
        $this->assertSame(['create', 501, true, 'whmcs:501:create:1764320000', 3, 7, 250], [$a->action, $a->serviceId, $a->ok, $a->idempotencyKey, $a->serverId, $a->adminId, $a->durationMs]);

        $this->assertSame('No package is chosen in the product\'s Module Settings.', $call->run('change-package', $svc, static fn (): string => 'No package is chosen in the product\'s Module Settings.'));
        $this->assertSame('', $log->got[1]->idempotencyKey, 'no write: no key of an earlier call');

        try {
            $call->run('sync', $svc, static function (): string {
                throw new \RuntimeException('boom');
            });
            $this->fail('the exception goes on to WHMCS');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }
        $this->assertSame('error: boom', $log->got[2]->message);
    }
}
