<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Client;
use IptvOs\Whmcs\Provisioner;
use IptvOs\Whmcs\Service;
use IptvOs\Whmcs\Settings;
use PHPUnit\Framework\TestCase;

final class ProvisionerTest extends TestCase
{
    private const NOW = 1764320000;

    private FakePanel $panel;
    private MemoryStore $store;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
        $this->store = new MemoryStore();
    }

    private function prov(): Provisioner
    {
        $client = new Client('https://panel.example.com', 'ipk_k', $this->panel, null, 30, 2, static function (int $s): void {
        });
        return new Provisioner($client, $this->store, 'ipk_k', static fn (): int => self::NOW);
    }

    /** @param array<string,mixed> $over */
    private function svc(array $over = [], ?Settings $settings = null): Service
    {
        $a = array_merge([
            'id' => 501, 'username' => 'demo1234', 'password' => 'Pass1234', 'clientEmail' => 'Jane.Doe+tv@example.com',
            'cycle' => 'Monthly', 'mac' => '', 'suspendReason' => '', 'accessCode' => '',
        ], $over);
        return new Service($a['id'], $settings ?? new Settings(['package' => 7]), $a['username'], $a['password'],
            $a['clientEmail'], $a['cycle'], $a['mac'], $a['suspendReason'], $a['accessCode']);
    }

    public function testCreate(): void
    {
        $this->panel->on('POST /lines', 201, line(42));
        $this->assertSame('success', $this->prov()->create($this->svc()));
        $w = $this->panel->writes();
        $this->assertCount(1, $w);
        $this->assertSame('whmcs:501:create:' . self::NOW, $w[0]['headers']['Idempotency-Key']);
        $this->assertSame([
            'package_id' => 7, 'kind' => 'line', 'external_ref' => '501', 'notes' => 'WHMCS service #501',
            'username' => 'demo1234', 'password' => 'Pass1234',
        ], $w[0]['body']);
        $this->assertSame([501 => 42], $this->store->lines);
        $this->assertSame([], $this->store->credentials, 'the WHMCS login was taken as it is');
    }

    public function testCreateReplacesAPasswordThePanelRefusesAndSavesItFirst(): void
    {
        $this->panel->on('POST /lines', 201, line(42));
        $this->assertSame('success', $this->prov()->create($this->svc(['password' => 'a#b&c/d?'])));
        $sent = $this->panel->writes()[0]['body']['password'];
        $this->assertTrue(Provisioner::validPassword($sent));
        $this->assertSame([[501, 'demo1234', $sent]], $this->store->credentials);
    }

    public function testCreatePackagePerBillingCycle(): void
    {
        $this->panel->on('POST /lines', 201, line(42));
        $settings = new Settings(['package' => 7, 'package_quarterly' => 8, 'package_annually' => 9]);
        $this->prov()->create($this->svc(['cycle' => 'Annually'], $settings));
        $this->prov()->create($this->svc(['id' => 502, 'cycle' => 'Semi-Annually'], $settings));
        $this->assertSame(9, $this->panel->writes()[0]['body']['package_id']);
        $this->assertSame(7, $this->panel->writes()[1]['body']['package_id'], 'no own package: "Package"');
    }

    public function testCreateWithoutPackage(): void
    {
        $this->assertStringContainsString('No package', $this->prov()->create($this->svc([], new Settings(['package' => 0]))));
        $this->assertSame([], $this->panel->requests);
    }

    public function testRandomUsernameIsTheSameOnARetry(): void
    {
        $this->panel->on('POST /lines', 201, line(42));
        $s = new Settings(['package' => 7], 'line', 'random');
        $this->prov()->create($this->svc([], $s));
        $this->store->lines = [];
        $this->prov()->create($this->svc([], $s));
        $a = $this->panel->writes()[0]['body']['username'];
        $this->assertMatchesRegularExpression('/^tv[0-9a-z]{8}$/', $a);
        $this->assertSame($a, $this->panel->writes()[1]['body']['username']);
        $this->prov()->create($this->svc(['id' => 502], $s));
        $this->assertNotSame($a, $this->panel->writes()[2]['body']['username']);
    }

    public function testEmailUsernameFallsBackWhenTaken(): void
    {
        $this->panel->fail('POST /lines', 'username_taken', 'Username taken.', 409)->on('POST /lines', 201, line(42, ['username' => 'jane.doetv.501']))
            ->on('GET /lines', 200, ['lines' => []]);
        $this->assertSame('success', $this->prov()->create($this->svc([], new Settings(['package' => 7], 'line', 'email'))));
        $w = $this->panel->writes();
        $this->assertSame('jane.doetv', $w[0]['body']['username']);
        $this->assertSame('jane.doetv.501', $w[1]['body']['username']);
        $this->assertSame($w[0]['headers']['Idempotency-Key'], $w[1]['headers']['Idempotency-Key']);
        $this->assertSame([501, 'jane.doetv.501', 'Pass1234'], end($this->store->credentials));
    }

    public function testCreateAdoptsTheLineOfALostAnswer(): void
    {
        $this->panel->fail('POST /lines', 'external_ref_taken', 'external_ref taken', 409)
            ->on('GET /lines', 200, ['lines' => [line(42)]]);
        $this->assertSame('success', $this->prov()->create($this->svc()));
        $this->assertSame([501 => 42], $this->store->lines);
        $this->assertCount(1, $this->panel->writes(), 'no second line, no second charge');
    }

    /** IPT-574: Module Create again after a lost answer has a new key; the panel says the username is taken. */
    public function testCreateAdoptsTheLineWhenItsUsernameIsTaken(): void
    {
        foreach (['fixed' => new Settings(['package' => 7]), 'email' => new Settings(['package' => 7], 'line', 'email')] as $style => $settings) {
            $this->setUp();
            $this->panel->fail('POST /lines', 'username_taken', 'This username is taken. Choose another one.', 409)
                ->on('GET /lines', 200, ['lines' => [line(42, ['username' => 'demo1234', 'external_ref' => '501'])]]);
            $this->assertSame('success', $this->prov()->create($this->svc([], $settings)), $style);
            $this->assertSame([501 => 42], $this->store->lines, $style);
            $this->assertCount(1, $this->panel->writes(), $style . ': no second line, no second charge');
            $this->assertStringContainsString('external_ref=501', $this->panel->requests[1]['url'], $style);
        }
    }

    public function testCreateUsernameTakenByAnotherLine(): void
    {
        $this->panel->fail('POST /lines', 'username_taken', 'This username is taken. Choose another one.', 409)
            ->on('GET /lines', 200, ['lines' => []]);
        $this->assertSame('This username is taken. Choose another one. [username_taken]', $this->prov()->create($this->svc()));
        $this->assertSame([], $this->store->lines);
        $this->assertCount(1, $this->panel->writes());
    }

    public function testCreateWhenTheLineExists(): void
    {
        $this->store->lines[501] = 42;
        $this->panel->on('GET /lines/42', 200, line(42));
        $this->assertSame('success', $this->prov()->create($this->svc()));
        $this->assertSame([], $this->panel->writes());
    }

    public function testCreateRefused(): void
    {
        $this->panel->fail('POST /lines', 'insufficient_credits', 'Not enough credits.', 422);
        $this->assertSame('Not enough credits. [insufficient_credits]', $this->prov()->create($this->svc()));
        $this->assertSame([], $this->store->lines);
    }

    public function testCreateMag(): void
    {
        $s = new Settings(['package' => 7], 'mag');
        $this->assertStringContainsString('MAC address', $this->prov()->create($this->svc([], $s)));
        $this->panel->on('POST /lines', 201, line(43, ['kind' => 'mag', 'username' => 'mag001a79aabbcc']));
        $this->assertSame('success', $this->prov()->create($this->svc(['mac' => '00-1a-79-aa-bb-cc'], $s)));
        $body = $this->panel->writes()[0]['body'];
        $this->assertSame('00:1A:79:AA:BB:CC', $body['mac']);
        $this->assertSame('mag', $body['kind']);
        $this->assertArrayNotHasKey('username', $body);
        $this->assertSame([501, 'mag001a79aabbcc', 'Pass1234'], end($this->store->credentials), 'WHMCS keeps its password');
    }

    public function testSuspendAndUnsuspend(): void
    {
        $this->store->lines[501] = 42;
        $this->panel->on('POST /lines/42/suspend', 200, line(42, ['status' => 'suspended']))
            ->on('POST /lines/42/unsuspend', 200, line(42));
        $p = $this->prov();
        $this->assertSame('success', $p->suspend($this->svc(['suspendReason' => 'Overdue'])));
        $this->assertSame('success', $p->unsuspend($this->svc()));
        $w = $this->panel->writes();
        $this->assertSame(['reason' => 'Overdue'], $w[0]['body']);
        $this->assertSame('whmcs:501:suspend:' . self::NOW, $w[0]['headers']['Idempotency-Key']);
        $this->assertSame('whmcs:501:unsuspend:' . self::NOW, $w[1]['headers']['Idempotency-Key']);
    }

    public function testBannedLine(): void
    {
        $this->store->lines[501] = 42;
        $this->panel->fail('POST /lines/42/unsuspend', 'line_banned', 'The team banned this line.', 409);
        $this->assertSame('The team banned this line. [line_banned]', $this->prov()->unsuspend($this->svc()));
    }

    public function testFindsALostLineIdByExternalRef(): void
    {
        $this->panel->on('GET /lines', 200, ['lines' => [line(42)]])->on('POST /lines/42/suspend', 200, line(42));
        $this->assertSame('success', $this->prov()->suspend($this->svc()));
        $this->assertSame('/lines?external_ref=501', $this->panel->requests[0]['path']);
        $this->assertSame([501 => 42], $this->store->lines);
    }

    public function testOnlyTheKeysOwnLineByExternalRef(): void
    {
        // a sub-reseller's line with the same external_ref comes first: not this service's
        $this->panel->on('GET /lines', 200, ['lines' => [line(90, ['own' => false]), line(42, ['own' => true])]])->on('POST /lines/42/suspend', 200, line(42));
        $this->assertSame('success', $this->prov()->suspend($this->svc()));
        $this->assertSame([501 => 42], $this->store->lines);
        $this->assertSame('/lines/42/suspend', $this->panel->writes()[0]['path']);
    }

    public function testNoOwnLineByExternalRef(): void
    {
        $this->panel->on('GET /lines', 200, ['lines' => [line(90, ['own' => false])]]);
        $this->assertStringContainsString('no line', $this->prov()->suspend($this->svc()));
        $this->assertSame([], $this->panel->writes());
        $this->assertSame('success', $this->prov()->terminate($this->svc()), 'nothing of the service\'s to delete');
        $this->assertSame([], $this->panel->writes(), 'the sub-reseller\'s line stays');
    }

    public function testSeveralLinesWithTheRefAndNoOwn(): void
    {
        // a panel that does not say "own": two lines with the ref are one too many
        $this->panel->on('GET /lines', 200, ['lines' => [line(90), line(42)]]);
        $this->assertStringContainsString('[external_ref_ambiguous]', $this->prov()->suspend($this->svc()));
        $this->assertSame([], $this->panel->writes());
        $this->assertSame([], $this->store->lines);
    }

    public function testNoLine(): void
    {
        $this->panel->on('GET /lines', 200, ['lines' => []]);
        $this->assertStringContainsString('no line', $this->prov()->suspend($this->svc()));
    }

    public function testTerminate(): void
    {
        $this->store->lines[501] = 42;
        $this->panel->on('DELETE /lines/42', 200, ['id' => 42, 'deleted' => true, 'refunded' => 0]);
        $this->assertSame('success', $this->prov()->terminate($this->svc()));
        $this->assertSame([], $this->store->lines);
        $this->assertSame('whmcs:501:terminate:' . self::NOW, $this->panel->writes()[0]['headers']['Idempotency-Key']);
    }

    public function testTerminateAGoneLine(): void
    {
        $this->store->lines[501] = 42;
        $this->panel->fail('DELETE /lines/42', 'not_found', 'Not found.', 404);
        $this->assertSame('success', $this->prov()->terminate($this->svc()));
        $this->assertSame([], $this->store->lines);
    }

    public function testRenewKeyIsTheInvoice(): void
    {
        $this->store->lines[501] = 42;
        $this->store->invoices[501] = 1207;
        $this->panel->on('POST /lines/42/renew', 200, line(42));
        $settings = new Settings(['package' => 7, 'package_quarterly' => 8]);
        $this->assertSame('success', $this->prov()->renew($this->svc(['cycle' => 'Quarterly'], $settings)));
        $w = $this->panel->writes()[0];
        $this->assertSame('whmcs:501:renew:1207', $w['headers']['Idempotency-Key']);
        $this->assertSame(['package_id' => 8], $w['body']);
    }

    public function testRenewTwiceForOneInvoice(): void
    {
        $this->store->lines[501] = 42;
        $this->store->invoices[501] = 1207;
        $this->panel->on('POST /lines/42/renew', 200, line(42), ['idempotent-replayed' => 'true']);
        $p = $this->prov();
        $this->assertSame('success', $p->renew($this->svc()), 'renewed once for the invoice: WHMCS\' queued Renew can be completed');
        $this->assertStringContainsString('Already renewed for invoice #1207', $p->note);
        $log = new class () implements \IptvOs\Whmcs\ActivityLog {
            /** @var list<\IptvOs\Whmcs\Activity> */
            public array $entries = [];

            public function record(\IptvOs\Whmcs\Activity $a): void
            {
                $this->entries[] = $a;
            }
        };
        $this->assertSame('success', (new \IptvOs\Whmcs\ModuleCall($p, $log))->run('renew', $this->svc(), static fn (Provisioner $p, Service $s): string => $p->renew($s)));
        $this->assertTrue($log->entries[0]->ok);
        $this->assertStringContainsString('Already renewed for invoice #1207', $log->entries[0]->message, 'the note in the activity');
    }

    public function testRenewTimeoutDoesNotChargeTwice(): void
    {
        // the first try's answer is lost; the retry carries the same key, which the panel answers from its store
        $this->store->lines[501] = 42;
        $this->store->invoices[501] = 1207;
        $this->panel->timeout('POST /lines/42/renew')->on('POST /lines/42/renew', 200, line(42), ['idempotent-replayed' => 'true']);
        $this->assertSame('success', $this->prov()->renew($this->svc()));
        $keys = array_map(static fn (array $r): string => $r['headers']['Idempotency-Key'], $this->panel->writes());
        $this->assertSame(['whmcs:501:renew:1207', 'whmcs:501:renew:1207'], $keys);
    }

    public function testRenewTrial(): void
    {
        $this->assertStringContainsString('trial', $this->prov()->renew($this->svc([], new Settings(['package' => 7], 'line', 'whmcs', true))));
        $this->assertSame([], $this->panel->requests);
    }

    public function testChangePackage(): void
    {
        $this->store->lines[501] = 42;
        $this->panel->on('POST /lines/42/change-package', 200, ['line' => line(42, ['package_id' => 9]), 'charged' => 3]);
        $this->assertSame('success', $this->prov()->changePackage($this->svc(['cycle' => 'Annually'], new Settings(['package' => 7, 'package_annually' => 9]))));
        $w = $this->panel->writes()[0];
        $this->assertSame(['package_id' => 9], $w['body']);
        $this->assertSame('whmcs:501:change-package:' . self::NOW, $w['headers']['Idempotency-Key']);
    }

    public function testChangePassword(): void
    {
        $this->store->lines[501] = 42;
        $this->panel->on('POST /lines/42/password', 200, line(42));
        $this->assertStringContainsString('does not take this password', $this->prov()->changePassword($this->svc(['password' => 'a b'])));
        $this->assertSame('success', $this->prov()->changePassword($this->svc(['password' => 'N3wPass99'])));
        $this->assertSame(['password' => 'N3wPass99'], $this->panel->writes()[0]['body']);
    }

    public function testResetPassword(): void
    {
        $this->store->lines[501] = 42;
        $this->panel->on('POST /lines/42/password', 200, line(42));
        $this->assertSame('success', $this->prov()->resetPassword($this->svc()));
        $sent = $this->panel->writes()[0]['body']['password'];
        $this->assertSame(12, strlen($sent));
        $this->assertNotSame('Pass1234', $sent);
        $this->assertSame([[501, 'demo1234', $sent]], $this->store->credentials);
    }

    public function testSync(): void
    {
        $this->panel->on('GET /lines', 200, ['lines' => [line(42, ['username' => 'renamed'])]]);
        $this->assertSame('success', $this->prov()->sync($this->svc()));
        $this->assertSame([501 => 42], $this->store->lines);
        $this->assertSame([[501, 'renamed', 'Pass1234']], $this->store->credentials);
    }

    public function testTestConnection(): void
    {
        $this->panel->on('GET /ping', 200, ['api_version' => 1, 'scopes' => ['lines:read', 'lines:write', 'packages:read', 'credits:read']]);
        $this->assertSame(['success' => true, 'error' => ''], $this->prov()->testConnection());

        $this->setUp();
        $this->panel->on('GET /ping', 200, ['api_version' => 1, 'scopes' => ['lines:read']]);
        $r = $this->prov()->testConnection();
        $this->assertFalse($r['success']);
        $this->assertStringContainsString('lines:write, packages:read', $r['error']);

        $this->setUp();
        $this->panel->fail('GET /ping', 'ip_not_allowed', 'This address may not use the key.', 403);
        $this->assertSame(['success' => false, 'error' => 'This address may not use the key. [ip_not_allowed]'], $this->prov()->testConnection());

        // a panel older than the module: refused; a newer one works (the admin tab warns)
        $this->setUp();
        $this->panel->on('GET /ping', 200, ['scopes' => ['lines:read', 'lines:write', 'packages:read']]);
        $r = $this->prov()->testConnection();
        $this->assertFalse($r['success']);
        $this->assertStringContainsString('Update your panel first: it speaks API v0, this module needs v1', $r['error']);

        $this->setUp();
        $this->panel->on('GET /ping', 200, ['api_version' => 2, 'scopes' => ['lines:read', 'lines:write', 'packages:read']]);
        $this->assertSame(['success' => true, 'error' => ''], $this->prov()->testConnection());
    }

    public function testPackageOptions(): void
    {
        $this->panel->on('GET /packages', 200, ['packages' => [
            ['id' => 7, 'name' => 'Basic 30', 'duration_days' => 30, 'trial_hours' => null, 'max_connections' => 1, 'credits' => 1, 'is_trial' => false, 'enabled' => true],
            ['id' => 8, 'name' => 'Off', 'duration_days' => 30, 'trial_hours' => null, 'max_connections' => 1, 'credits' => 1, 'is_trial' => false, 'enabled' => false],
            ['id' => 9, 'name' => 'Trial', 'duration_days' => 1, 'trial_hours' => 24, 'max_connections' => 0, 'credits' => 0, 'is_trial' => true, 'enabled' => true],
        ]]);
        $this->assertSame([
            '0' => '— as "Package" —',
            '7' => 'Basic 30 – 30 days, 1 connection, 1 credits',
            '9' => 'Trial – 24 h trial, unlimited connections, 0 credits',
        ], $this->prov()->packageOptions(true));
    }

    public function testPackageOptionsWithDecimalCredits(): void
    {
        $this->panel->on('GET /packages', 200, ['packages' => [
            ['id' => 7, 'name' => 'Basic 30', 'duration_days' => 30, 'trial_hours' => null, 'max_connections' => 1, 'credits' => 2.5, 'is_trial' => false, 'enabled' => true],
            ['id' => 9, 'name' => 'Trial', 'duration_days' => 1, 'trial_hours' => 24, 'max_connections' => 1, 'credits' => 0.5, 'is_trial' => true, 'enabled' => true],
        ]]);
        $this->assertSame([
            '7' => 'Basic 30 – 30 days, 1 connection, 2.5 credits',
            '9' => 'Trial – 24 h trial, 1 connection, 0.5 credits',
        ], $this->prov()->packageOptions(false));
    }

    public function testClientArea(): void
    {
        $this->store->lines[501] = 42;
        $this->panel->on('GET /lines/42', 200, line(42))->on('GET /lines/42/access', 200, [
            'kind' => 'line', 'server' => 'https://tv.example.com', 'username' => 'demo1234', 'password' => 'Pass1234',
            'm3u' => 'https://tv.example.com/get.php?username=demo1234&password=Pass1234&type=m3u',
            'm3u_plus' => 'https://tv.example.com/get.php?username=demo1234&password=Pass1234&type=m3u_plus',
            'enigma2' => 'https://tv.example.com/get.php?username=demo1234&password=Pass1234&type=enigma22_script',
            'player_api' => 'https://tv.example.com/player_api.php?username=demo1234&password=Pass1234', 'portal' => null,
        ]);
        $v = $this->prov()->clientArea($this->svc());
        $this->assertSame('', $v['error']);
        $this->assertSame('https://tv.example.com', $v['server']);
        $this->assertSame('Pass1234', $v['password']);
        $this->assertSame('2026-12-28 10:00 UTC', $v['expires']);
        $this->assertSame('Basic 30', $v['package']);
        $this->assertStringStartsWith('<svg', $v['qr_svg']);
    }

    public function testClientAreaWithoutLine(): void
    {
        $this->panel->on('GET /lines', 200, ['lines' => []]);
        $this->assertSame(['error' => 'The line is not set up yet.'], $this->prov()->clientArea($this->svc()));
    }

    public function testAdminFields(): void
    {
        $this->store->lines[501] = 42;
        $this->panel->on('GET /lines/42', 200, line(42, ['username' => '<b>x</b>', 'expired' => true]))
            ->on('GET /ping', 200, ['api_version' => 3]);
        $f = $this->prov()->adminFields($this->svc(['accessCode' => 'x7k2']));
        $this->assertSame('#42 &lt;b&gt;x&lt;/b&gt; (line)', $f['Panel line']);
        $this->assertSame('expired', $f['Panel status']);
        $this->assertStringContainsString('newer than this module knows', $f['Panel API']);
        $this->assertStringContainsString('href="https://panel.example.com/x7k2/lines/42/edit"', $f['Open in panel']);
    }

    public function testMac(): void
    {
        $this->assertSame('00:1A:79:AA:BB:CC', Provisioner::mac('001a79aabbcc'));
        $this->assertSame('', Provisioner::mac('00:1A:79'));
    }

    /** WHMCS refuses a client's password without a digit: every one has a lower-case and an upper-case letter and a digit. */
    public function testRandomPasswordHasEveryKindOfCharacter(): void
    {
        $firsts = [];
        for ($i = 0; $i < 2000; $i++) {
            $pw = Provisioner::randomPassword(20);
            $this->assertSame(20, strlen($pw));
            $this->assertMatchesRegularExpression('/^(?=.*[a-z])(?=.*[A-Z])(?=.*[2-9])[a-zA-Z2-9]+$/', $pw);
            $this->assertDoesNotMatchRegularExpression('/[01lIoO]/', $pw, 'no characters that look alike');
            $firsts[$pw[0]] = true;
        }
        $this->assertGreaterThan(30, count($firsts), 'the required characters are not always in front');
        $this->assertMatchesRegularExpression('/^(?=.*[a-z])(?=.*[A-Z])(?=.*[2-9]).{12}$/', Provisioner::randomPassword());
        $this->assertSame(2, strlen(Provisioner::randomPassword(2)));
    }
}
