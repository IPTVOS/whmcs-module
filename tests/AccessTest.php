<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Access;
use PHPUnit\Framework\TestCase;
use WHMCS\Config\Setting;
use WHMCS\Database\Capsule;

/** Who sees IPTV OS Manager in WHMCS' Addons menu (Access). */
final class AccessTest extends TestCase
{
    private const NAME = 'IPTV OS Manager';
    // what WHMCS 9.1.2 wrote when the Access Control was saved with Full
    // Administrator, and with Full Administrator and Sales Operator
    private const WHMCS_1 = 'a:1:{i:1;a:1:{s:6:"iptvos";s:15:"IPTV OS Manager";}}';
    private const WHMCS_1_2 = 'a:2:{i:1;a:1:{s:6:"iptvos";s:15:"IPTV OS Manager";}i:2;a:1:{s:6:"iptvos";s:15:"IPTV OS Manager";}}';

    protected function setUp(): void
    {
        Capsule::reset();
        Setting::$values = [];
    }

    protected function tearDown(): void
    {
        Setting::$values = [];
    }

    public function testNoRoleYetGivesTheFullAdministrator(): void
    {
        $this->assertSame(['access' => '1', 'perms' => self::WHMCS_1], Access::merge('', 'a:0:{}', [1, 1], self::NAME), 'as WHMCS writes it');
        $this->assertSame(['access' => '1', 'perms' => self::WHMCS_1], Access::merge('', '', [1, 0], self::NAME), 'the setting unset, no admin logged in');
        $this->assertSame(['access' => '1,2', 'perms' => self::WHMCS_1_2], Access::merge('', 'a:0:{}', [1, 2], self::NAME), 'and the activating admin\'s role');
        $this->assertSame(['access' => '1', 'perms' => self::WHMCS_1], Access::merge(' ', 'not serialized', [1], self::NAME), 'a broken setting is as empty');
    }

    public function testTheRolesAnAdminChoseStay(): void
    {
        $this->assertNull(Access::merge('1', self::WHMCS_1, [1], self::NAME), 'right already');
        $this->assertNull(Access::merge('1,2', self::WHMCS_1_2, [1], self::NAME));
        $this->assertNull(Access::merge('3', 'a:1:{i:3;a:1:{s:6:"iptvos";s:7:"Manager";}}', [1], self::NAME), 'only Support Operator: no Full Administrator added, its name kept');

        // access set without the menu's setting (the E2E install): the menu gets the same roles
        $this->assertSame(['access' => '1', 'perms' => self::WHMCS_1], Access::merge('1', 'a:0:{}', [1], self::NAME));

        // other addons stay; a role only in the menu's setting gets the access too
        $other = serialize([1 => ['project_management' => 'Project Management'], 3 => ['iptvos' => self::NAME, 'staffboard' => 'Staff Noticeboard']]);
        $new = Access::merge('2', $other, [1], self::NAME);
        $this->assertNotNull($new);
        $this->assertSame('2,3', $new['access']);
        $this->assertSame([
            1 => ['project_management' => 'Project Management'],
            3 => ['iptvos' => self::NAME, 'staffboard' => 'Staff Noticeboard'],
            2 => ['iptvos' => self::NAME],
        ], unserialize($new['perms']));
    }

    public function testGrantWritesBothSettings(): void
    {
        Capsule::$tables['tbladmins'] = [['id' => 7, 'roleid' => 2]];
        Capsule::$tables['tbladdonmodules'] = [['module' => 'iptvos', 'setting' => 'version', 'value' => '1.0.0']];
        Setting::$values[Access::PERMS] = 'a:0:{}';
        $this->assertTrue(Access::grant(7, self::NAME));
        $this->assertSame(['module' => 'iptvos', 'setting' => 'access', 'value' => '1,2'], Capsule::$tables['tbladdonmodules'][1], 'the row is added');
        $this->assertSame(self::WHMCS_1_2, Setting::$values[Access::PERMS]);

        // an admin then takes Sales Operator away: it stays away
        Capsule::$tables['tbladdonmodules'][1]['value'] = '1';
        Setting::$values[Access::PERMS] = self::WHMCS_1;
        $this->assertTrue(Access::grant(7, self::NAME));
        $this->assertSame('1', Capsule::$tables['tbladdonmodules'][1]['value']);
        $this->assertSame(self::WHMCS_1, Setting::$values[Access::PERMS]);

        // the E2E's state: access 1, the menu empty
        Setting::$values[Access::PERMS] = 'a:0:{}';
        $this->assertTrue(Access::grant(0, self::NAME));
        $this->assertCount(2, Capsule::$tables['tbladdonmodules'], 'the row is updated, not added again');
        $this->assertSame(self::WHMCS_1, Setting::$values[Access::PERMS]);

        Capsule::$fail = new \RuntimeException('down');
        $this->assertFalse(Access::grant(7, self::NAME), 'no database: the admin saves the Access Control by hand');
    }
}
