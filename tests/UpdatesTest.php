<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Client;
use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\Module;
use IptvOs\Whmcs\ModuleRelease;
use IptvOs\Whmcs\PanelServer;
use IptvOs\Whmcs\Updates;
use PHPUnit\Framework\TestCase;
use WHMCS\Config\Setting;
use WHMCS\Database\Capsule;

/** lib/Update.php: ping's whmcs_module, cached, asked at most every 12 hours. */
final class UpdatesTest extends TestCase
{
    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        Setting::$values = [];
        Capsule::reset();
        $GLOBALS['iptvos_test_localapi'] = [];
        $GLOBALS['iptvos_test_localapi_answer'] = ['result' => 'success'];
    }

    protected function tearDown(): void
    {
        Setting::$values = [];
        Module::$transport = null;
    }

    /** @return array<string,mixed> */
    public static function module(string $version = '1.1.0', array $over = []): array
    {
        return array_merge([
            'version' => $version, 'file' => 'iptvos-whmcs-' . $version . '.zip', 'size' => 123456,
            'sha256' => str_repeat('ab', 32), 'changelog' => ['One.', 'Two.'], 'min_api_version' => 1,
            'download_url' => 'https://panel.example.com/api/v1/whmcs-module/download',
            'sha256sums' => str_repeat('ab', 32) . '  iptvos-whmcs-' . $version . ".zip\n", 'signature' => 'c2ln',
        ], $over);
    }

    private function updates(): Updates
    {
        return new Updates(fn (): int => $this->now);
    }

    public function testReleaseFromPing(): void
    {
        $r = ModuleRelease::from(self::module());
        $this->assertNotNull($r);
        $this->assertSame(['1.1.0', 'iptvos-whmcs-1.1.0.zip', 123456, ['One.', 'Two.'], 1], [$r->version, $r->file, $r->size, $r->changelog, $r->minApiVersion]);
        $this->assertTrue($r->signed());
        $this->assertSame($r->toArray(), ModuleRelease::from($r->toArray())?->toArray(), 'the cache keeps it whole');
        $this->assertFalse(ModuleRelease::from(self::module('1.1.0', ['signature' => null]))?->signed(), 'unsigned');
        $this->assertNull(ModuleRelease::from(self::module('1.1.0', ['sha256sums' => null]))?->sums);
        foreach ([null, [], self::module('1.1'), self::module('1.1.0', ['file' => '../evil.zip']), self::module('1.1.0', ['sha256' => 'xyz'])] as $bad) {
            $this->assertNull(ModuleRelease::from($bad));
        }
        $this->assertSame(1, ModuleRelease::from(self::module('1.1.0', ['min_api_version' => 0]))?->minApiVersion);
    }

    public function testVersions(): void
    {
        $this->assertTrue(Updates::newer('1.1.0', '1.0.0'));
        $this->assertTrue(Updates::newer('1.0.10', '1.0.9'));
        $this->assertFalse(Updates::newer('1.0.0', '1.0.0'));
        $this->assertFalse(Updates::newer('1.1.0-beta.1', '1.1.0'));
        $this->assertTrue(Updates::newer('1.1.0', '1.1.0-beta.1'));
        $this->assertFalse(Updates::newer('junk', '1.0.0'));
    }

    public function testRecordAndAvailable(): void
    {
        $u = $this->updates();
        $this->assertFalse($u->checked());
        $this->assertNull($u->available());
        $u->record(3, ['api_version' => 1, 'whmcs_module' => self::module('1.1.0')]);
        $a = $u->available('1.0.0');
        $this->assertNotNull($a);
        $this->assertSame([3, '1.1.0', 1, false], [$a->serverId, $a->release->version, $a->apiVersion, $a->panelFirst()]);
        $this->assertNull($u->available('1.1.0'), 'installed already');
        $this->assertNull($u->available('1.0.0', 4), 'another server');
        // kept in WHMCS' settings: the next page knows it without asking
        $again = $this->updates();
        $this->assertSame('1.1.0', $again->available('1.0.0')?->release->version);
        $this->assertFalse($again->due(3));
    }

    public function testTheNewestOfSeveralPanels(): void
    {
        $u = $this->updates();
        $u->record(1, ['api_version' => 1, 'whmcs_module' => self::module('1.1.0')]);
        $u->record(2, ['api_version' => 1, 'whmcs_module' => self::module('1.2.0')]);
        $u->record(5, ['api_version' => 1, 'whmcs_module' => null]);
        $this->assertSame([2, '1.2.0'], [$u->available('1.0.0')?->serverId, $u->available('1.0.0')?->release->version]);
    }

    public function testPanelFirst(): void
    {
        $u = $this->updates();
        $u->record(1, ['api_version' => 1, 'whmcs_module' => self::module('1.1.0', ['min_api_version' => 2])]);
        $this->assertTrue($u->available('1.0.0')?->panelFirst());
        // the same version from a panel that is new enough wins
        $u->record(2, ['api_version' => 2, 'whmcs_module' => self::module('1.1.0', ['min_api_version' => 2])]);
        $this->assertSame(2, $u->available('1.0.0')?->serverId);
        $this->assertFalse($u->available('1.0.0')?->panelFirst());
    }

    public function testDueEvery12Hours(): void
    {
        $u = $this->updates();
        $this->assertTrue($u->due(1), 'never asked');
        $u->record(1, ['api_version' => 1]);
        $this->now += Updates::TTL - 1;
        $this->assertFalse($u->due(1));
        $this->now += 1;
        $this->assertTrue($u->due(1));
        $this->now -= 2 * Updates::TTL;
        $this->assertTrue($u->due(1), 'a clock that went back');
    }

    public function testTheSameAnswerIsWrittenAtMostHourly(): void
    {
        $u = $this->updates();
        $u->record(1, ['api_version' => 1, 'whmcs_module' => self::module()]);
        $saved = Setting::$values[Updates::SETTING];
        $this->now += 600;
        $u->record(1, ['api_version' => 1, 'whmcs_module' => self::module()]);
        $this->assertSame($saved, Setting::$values[Updates::SETTING]);
        $u->record(1, ['api_version' => 1, 'whmcs_module' => self::module('1.2.0')]);
        $this->assertNotSame($saved, Setting::$values[Updates::SETTING], 'a new answer is written at once');
        $u->record(0, ['api_version' => 1]);
        $u->record(1, []);
        $this->assertSame('1.2.0', $this->updates()->available('1.0.0')?->release->version, 'no server, no answer: nothing recorded');
    }

    public function testFailedKeepsTheLastAnswer(): void
    {
        $u = $this->updates();
        $u->record(1, ['api_version' => 1, 'whmcs_module' => self::module()]);
        $this->now += Updates::TTL;
        $u->failed(1, 'The panel did not answer (timeout). [network]');
        $this->assertFalse($u->due(1), 'not asked again at once');
        $this->assertSame('1.1.0', $u->available('1.0.0')?->release->version);
        $this->assertSame('The panel did not answer (timeout). [network]', $u->lastError());
        $u->failed(2, '');
        $this->assertSame('error', $u->lastError());
        $u->failed(0, 'x');
        $this->assertNull($u->state(0));
    }

    public function testBrokenSettingIsNoCache(): void
    {
        Setting::$values[Updates::SETTING] = '{nope';
        $this->assertFalse($this->updates()->checked());
        Setting::$values[Updates::SETTING] = '[{"server":0},{"server":4,"at":1,"api":1,"module":{"version":"x"}}]';
        $u = $this->updates();
        $this->assertNull($u->state(0));
        $this->assertNull($u->state(4)?->release);
    }

    public function testRefreshAsksOnlyDuePanelsAndForgetsGoneOnes(): void
    {
        $panel = new FakePanel();
        $panel->on('GET /ping', 200, ['api_version' => 1, 'whmcs_module' => self::module('1.1.0')]);
        Module::$transport = $panel;
        $u = $this->updates();
        $u->record(9, ['api_version' => 1, 'whmcs_module' => self::module('1.5.0')]);
        $servers = [new PanelServer(1, 'Main', ['serverhostname' => 'panel.example.com', 'serveraccesshash' => 'ipk_a'])];
        $client = static fn (PanelServer $s): Client => Client::forServer($s->params, Lang::get('en'), 5, 0);
        $u->refresh($servers, $client);
        $this->assertNull($u->state(9), 'server 9 is no longer in WHMCS');
        $this->assertSame('1.1.0', $u->available('1.0.0')?->release->version);
        $u->refresh($servers, $client);
        $this->assertCount(1, $panel->requests, 'asked once in 12 hours');
        $u->refresh($servers, $client, true);
        $this->assertCount(2, $panel->requests, 'unless forced');
        Module::$transport = (new FakePanel())->fail('GET /ping', 'unauthorized', 'The key is not valid.', 401);
        $this->now += Updates::TTL;
        $u->refresh($servers, $client);
        $this->assertSame('The key is not valid. [unauthorized]', $u->lastError());
    }

    public function testPanelServersFromWhmcs(): void
    {
        Capsule::$tables['tblservers'] = [
            ['id' => 1, 'name' => 'Main', 'type' => 'iptvos', 'disabled' => 0, 'hostname' => 'panel.example.com', 'ipaddress' => '', 'secure' => 'on', 'port' => '', 'accesshash' => 'ipk_hash', 'password' => 'enc'],
            ['id' => 2, 'name' => 'Second', 'type' => 'iptvos', 'disabled' => 0, 'hostname' => '', 'ipaddress' => '203.0.113.5', 'secure' => '', 'port' => '8080', 'accesshash' => '', 'password' => 'enc2'],
            ['id' => 3, 'name' => 'Off', 'type' => 'iptvos', 'disabled' => 1, 'hostname' => 'x', 'accesshash' => 'k'],
            ['id' => 4, 'name' => 'cPanel', 'type' => 'cpanel', 'disabled' => 0, 'hostname' => 'y', 'accesshash' => 'k'],
        ];
        $GLOBALS['iptvos_test_localapi_answer'] = ['result' => 'success', 'password' => 'ipk_decrypted'];
        $s = PanelServer::all();
        $this->assertSame([1, 2], array_map(static fn (PanelServer $p): int => $p->id, $s));
        $this->assertSame('ipk_hash', Client::serverKey($s[0]->params));
        $this->assertSame([['DecryptPassword', ['password2' => 'enc2']]], $GLOBALS['iptvos_test_localapi'], 'only the one without an Access Hash');
        $this->assertSame('ipk_decrypted', Client::serverKey($s[1]->params));
        $this->assertSame('http://203.0.113.5:8080', Client::forServer($s[1]->params, Lang::get('en'))->panelUrl());
        Capsule::$fail = new \RuntimeException('down');
        $this->assertSame([], PanelServer::all());
    }
}
