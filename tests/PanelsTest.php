<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Activity;
use IptvOs\Whmcs\Csrf;
use IptvOs\Whmcs\Db;
use IptvOs\Whmcs\Health;
use IptvOs\Whmcs\Html;
use IptvOs\Whmcs\ManagerSettings;
use IptvOs\Whmcs\Panel;
use IptvOs\Whmcs\Panels;
use IptvOs\Whmcs\Roles;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/** The panels (WHMCS servers), their health, the addon's settings, roles and CSRF token. */
final class PanelsTest extends TestCase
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

    public function testPanelsAreTheModulesServers(): void
    {
        $all = Panels::all();
        $this->assertSame([2, 1, 3], array_map(static fn (Panel $p): int => $p->id, $all), 'by name, without the cPanel server');
        [$eu, $main, $old] = $all;
        $this->assertSame(['https://panel.example.com', 'ipk_main_key_abcdef', 'Main', false], [$main->base, $main->key, $main->label(), $main->disabled]);
        $this->assertSame(['ipk_eu_key_from_password', 'eu.example.org', 'eu.example.org'], [$eu->key, $eu->label(), $eu->host()], 'the encrypted password, decrypted by WHMCS');
        $this->assertSame(['encrypted'], [World::call('DecryptPassword')['password2']]);
        $this->assertSame(['http://old.example.net', true], [$old->base, $old->disabled], 'Secure off');
        $this->assertNull(Panels::find(4));
        Capsule::$tables['tblservers'][0]['port'] = 0; // WHMCS keeps an empty Port as 0
        $this->assertSame('https://panel.example.com', Panels::find(1)?->base);
        $this->assertSame('x', (new Panel(9, '', 'x', 'k'))->host());
        Capsule::$fail = new \RuntimeException('down');
        $this->assertSame([], Panels::all());
    }

    public function testHealth(): void
    {
        $this->panel->on('GET /ping', 200, World::ping(['scopes' => ['lines:read', 'lines:write', 'packages:read', 'credits:read', 'panel:login', 'account:admin']]));
        $this->panel->on('GET /credits', 200, ['credits' => 96, 'credits_low_at' => 150]);
        $p = Panels::find(1) ?? throw new \LogicException();
        $t = 0.0;
        $h = Health::check($p, Panels::client($p), static function () use (&$t): float {
            return $t += 0.092;
        });
        $this->assertTrue($h['ok']);
        $this->assertSame([92, 1, 'example-reseller', 'reseller', 96.0, 150.0], [$h['latency_ms'], $h['api_version'], $h['account'], $h['role'], $h['credits'], $h['credits_low_at']]);
        $this->assertSame([[], ['account:admin']], [$h['missing_scopes'], $h['extra_scopes']], 'panel:login is used for Open in panel; account:admin is more than WHMCS needs');
        $this->assertSame([['203.0.113.24'], '203.0.113.24'], [$h['allowed_ips'], $h['client_ip']]);

        $s = ManagerSettings::load();
        $this->assertSame(150.0, Health::threshold($s, $h), 'the panel\'s own threshold');
        $this->assertTrue(Health::low($s, $h));
        $s->save(['credit_alert' => '50']);
        $this->assertSame(50.0, Health::threshold($s, $h));
        $this->assertFalse(Health::low($s, $h));
        $this->assertFalse(Health::low($s, ['credits' => null, 'credits_low_at' => 10]));
    }

    /** An api_version 2 panel: balance and threshold with one decimal place; 2.4 is below 2.5. */
    public function testHealthWithDecimalCredits(): void
    {
        $this->panel->on('GET /ping', 200, World::ping(['api_version' => 2, 'credits' => 2.4]));
        $this->panel->on('GET /credits', 200, ['credits' => 2.4, 'credits_low_at' => 2.5]);
        $p = Panels::find(1) ?? throw new \LogicException();
        $h = Health::of($p, true);
        $this->assertSame([2, 2.4, 2.5], [$h['api_version'], $h['credits'], $h['credits_low_at']]);
        $this->assertSame($h, Health::kept(1), 'kept as decimals');
        $s = ManagerSettings::load();
        $this->assertTrue(Health::low($s, $h), '2.4 < 2.5: not truncated to 2 < 2');
        $this->assertSame([], $s->update(['username_style' => 'whmcs', 'line_kind' => 'line', 'alert_to' => 'none', 'schedule' => 'daily', 'client_language' => '', 'credit_alert' => '2,3', 'expiry_tolerance' => '0', 'package_cache' => '0']));
        $this->assertSame('2.3', ManagerSettings::load()->get('credit_alert'), 'one decimal place, saved with a point');
        $this->assertSame(2.3, Health::threshold(ManagerSettings::load(), $h));
        $this->assertFalse(Health::low(ManagerSettings::load(), $h));
        foreach (['2.35', '-1', '10000000.5', 'x'] as $bad) {
            $this->assertSame(['credit_alert'], $s->update(['username_style' => 'whmcs', 'line_kind' => 'line', 'alert_to' => 'none', 'schedule' => 'daily', 'client_language' => '', 'credit_alert' => $bad, 'expiry_tolerance' => '0', 'package_cache' => '0']), $bad);
        }
        $this->assertSame('2.3', ManagerSettings::load()->get('credit_alert'), 'a refused value keeps the saved one');
    }

    public function testHealthOfAKeyWithoutCredits(): void
    {
        $this->panel->on('GET /ping', 200, World::ping(['scopes' => ['lines:read'], 'credits' => 12]));
        $p = Panels::find(1) ?? throw new \LogicException();
        $h = Health::check($p, Panels::client($p));
        $this->assertSame(['lines:write', 'packages:read', 'credits:read'], $h['missing_scopes']);
        $this->assertSame(12.0, $h['credits'], 'from the ping');
        $this->assertCount(1, $this->panel->requests, 'no credits call without credits:read');

        \IptvOs\Whmcs\Module::$transport = (new FakePanel())->on('GET /ping', 200, World::ping(['scopes' => ['lines:read'], 'credits' => null]));
        $this->assertNull(Health::check($p, Panels::client($p))['credits'], 'the team is not billed in credits');
    }

    public function testHealthOfAPanelThatDoesNotAnswer(): void
    {
        $this->panel->fail('GET /ping', 'unauthorized', 'Invalid API key', 401);
        $p = Panels::find(1) ?? throw new \LogicException();
        $h = Health::check($p, Panels::client($p));
        $this->assertFalse($h['ok']);
        $this->assertSame(['unauthorized', 'Invalid API key'], [$h['error_code'], $h['error']]);
    }

    public function testHealthIsKept(): void
    {
        $this->panel->on('GET /ping', 200, World::ping());
        $this->panel->on('GET /credits', 200, ['credits' => 1240, 'credits_low_at' => 0]);
        $p = Panels::find(1) ?? throw new \LogicException();
        $first = Health::of($p);
        $this->assertSame($first, Health::kept(1));
        $this->assertSame(2, count($this->panel->requests));
        $this->assertSame($first, Health::of($p), 'within five minutes: the kept one');
        $this->assertSame(2, count($this->panel->requests));
        Db::$now = Db::now()->modify('+6 minutes');
        Health::of($p);
        $this->assertSame(4, count($this->panel->requests), 'older: checked again');
        $this->assertCount(1, Capsule::$tables[Health::TABLE], 'one row per panel');
        Health::of($p, true);
        $this->assertSame(6, count($this->panel->requests), 'fresh: always');
        $this->assertNull(Health::kept(2));
        Capsule::$fail = new \RuntimeException('down');
        $this->assertNull(Health::kept(1));
        Health::keep(1, ['checked_at' => 'x']); // no table: nothing, no error
    }

    public function testLastErrors(): void
    {
        $rows = [
            ['id' => 1, 'created_at' => '2026-11-20 10:00:00', 'server_id' => 1, 'result' => 'error', 'error_code' => 'old'],
            ['id' => 2, 'created_at' => '2026-11-28 10:00:00', 'server_id' => 1, 'result' => 'error', 'error_code' => 'insufficient_credits'],
            ['id' => 3, 'created_at' => '2026-11-29 08:00:00', 'server_id' => 1, 'result' => 'success', 'error_code' => ''],
            ['id' => 4, 'created_at' => '2026-11-29 08:30:00', 'server_id' => 2, 'result' => 'error', 'error_code' => 'network'],
            ['id' => 5, 'created_at' => '2026-11-29 08:45:00', 'server_id' => 1, 'result' => 'error', 'error_code' => 'line_banned'],
        ];
        Capsule::$tables[Activity::TABLE] = $rows;
        $this->assertSame(['line_banned', 'insufficient_credits'], array_column(Health::lastErrors(1), 'error_code'), 'newest first, 7 days');
        Capsule::$fail = new \RuntimeException('down');
        $this->assertSame([], Health::lastErrors(1));
    }

    public function testSettings(): void
    {
        $s = ManagerSettings::load();
        $this->assertSame(['whmcs', 3, [1]], [$s->get('username_style'), $s->int('expiry_tolerance'), $s->roles('roles_fix')], 'the defaults');
        $this->assertSame('', $s->get('no_such'));
        $bad = $s->update([
            'username_style' => 'random', 'line_kind' => 'mag', 'alert_to' => 'account', 'schedule' => 'off', 'client_language' => 'de',
            'credit_alert' => '200', 'expiry_tolerance' => '61', 'package_cache' => 'x', 'roles_fix' => ['2', '3', 'x'], 'roles_import' => [],
        ]);
        $this->assertSame(['expiry_tolerance', 'package_cache'], $bad);
        $again = ManagerSettings::load();
        $this->assertSame(['random', 'mag', 'account', 'off', 'de', 200, 3, 10], [
            $again->get('username_style'), $again->get('line_kind'), $again->get('alert_to'), $again->get('schedule'), $again->get('client_language'),
            $again->int('credit_alert'), $again->int('expiry_tolerance'), $again->int('package_cache'),
        ], 'what was refused keeps its value');
        $this->assertSame([1, 2, 3], $again->roles('roles_fix'), 'Full Administrators are always in');
        $this->assertSame([1], $again->roles('roles_import'));
        $this->assertSame([], $again->update(['username_style' => 'whmcs', 'line_kind' => 'line', 'alert_to' => 'none', 'schedule' => 'daily', 'client_language' => '', 'credit_alert' => '0', 'expiry_tolerance' => '0', 'package_cache' => '0']));
        $this->assertSame(['username_style', 'line_kind', 'alert_to', 'schedule', 'credit_alert', 'expiry_tolerance', 'package_cache'], $again->update([]), 'an empty form changes nothing but the roles ("" is a valid client language)');
        $rows = array_values(array_filter(Capsule::$tables['tbladdonmodules'], static fn (array $r): bool => $r['setting'] === 'mgr_username_style'));
        $this->assertCount(1, $rows, 'saved once, updated after');

        ManagerSettings::setState('last_run', ['at' => '2026-11-29 03:00:00']);
        $this->assertSame(['at' => '2026-11-29 03:00:00'], ManagerSettings::state('last_run'));
        $this->assertNull(ManagerSettings::state('none'));
        Capsule::$fail = new \RuntimeException('down');
        $this->assertSame('whmcs', ManagerSettings::load()->get('username_style'));
        $this->assertNull(ManagerSettings::state('last_run'));
    }

    public function testRoles(): void
    {
        $s = ManagerSettings::load();
        $this->assertSame([1, 2, 3, 0, 0], [Roles::of(1), Roles::of(2), Roles::of(3), Roles::of(99), Roles::of(0)]);
        $this->assertSame([1 => 'Full Administrator', 2 => 'Sales Operator', 3 => 'Support Operator'], Roles::all());
        $this->assertSame([true, true, false, false], [Roles::canSee(1), Roles::canSee(2), Roles::canSee(3), Roles::canSee(0)], 'WHMCS\' Access Control');
        $this->assertSame([true, false, true], [Roles::may($s, 'fix', 1), Roles::may($s, 'fix', 2), Roles::may($s, 'import', 1)]);
        $s->save(['roles_fix' => '1,2', 'roles_import' => '1,3']);
        $this->assertSame([true, false, true, false], [Roles::may($s, 'fix', 2), Roles::may($s, 'import', 2), Roles::may($s, 'import', 3), Roles::may($s, 'settings', 2)]);
        Capsule::$fail = new \RuntimeException('down');
        $this->assertSame([0, [], false, true], [Roles::of(1), Roles::all(), Roles::canSee(2), Roles::canSee(1)]);
    }

    public function testCsrf(): void
    {
        $_SESSION = [];
        $this->assertFalse(Csrf::valid(['iptvos_csrf' => '']), 'no token yet');
        $t = Csrf::token();
        $this->assertSame(64, strlen($t));
        $this->assertSame($t, Csrf::token(), 'one per session');
        $this->assertTrue(Csrf::valid(['iptvos_csrf' => $t]));
        $this->assertFalse(Csrf::valid(['iptvos_csrf' => strrev($t)]));
        $this->assertFalse(Csrf::valid([]));
        $this->assertSame('<input type="hidden" name="iptvos_csrf" value="' . $t . '"><input type="hidden" name="token" value="tok3n">', Csrf::fields());
        unset($_SESSION);
        $this->assertFalse(Csrf::valid(['iptvos_csrf' => $t]));
        $this->assertSame(64, strlen(Csrf::token()));
    }

    public function testHtml(): void
    {
        $this->assertSame('&lt;b&gt; &quot;x&quot; &#039;', Html::e('<b> "x" \''));
        $this->assertSame('<span class="iptvos-chip iptvos-chip--ok iptvos-chip--plain" title="a&amp;b">OK</span>', Html::chip('ok', 'OK', true, 'a&b'));
        $this->assertSame('addonmodules.php?module=iptvos&page=import', Html::link('addonmodules.php?module=iptvos', ['page' => 'import']));
        $this->assertSame('x.php?a=1', Html::link('x.php', ['a' => 1]));
        $this->assertSame(['08:15', '28 Nov 23:00', '1 Dec 2025', '–', '–'], [
            Html::when('2026-11-29 08:15:00'), Html::when('2026-11-28 23:00:00'), Html::when('2025-12-01 10:00:00'), Html::when(''), Html::when('not a date'),
        ]);
        $this->assertSame('admin', Html::adminFolder());
        $GLOBALS['customadminpath'] = 'backoffice';
        $this->assertSame('backoffice', Html::adminFolder());
        $GLOBALS['customadminpath'] = '../etc';
        $this->assertSame('admin', Html::adminFolder());
        unset($GLOBALS['customadminpath']);
    }
}
