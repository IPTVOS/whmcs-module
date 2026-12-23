<?php
// A small WHMCS for the addon's tests: two servers (panels) of the module,
// three products, clients, services, the "Line ID" field, admins and their
// roles, the addon's tables. Made-up data only (example.* domains).

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Db;
use IptvOs\Whmcs\DbActivityLog;
use IptvOs\Whmcs\Importer;
use IptvOs\Whmcs\Migrations;
use IptvOs\Whmcs\Module;
use IptvOs\Whmcs\Whmcs;
use WHMCS\Config\Setting;
use WHMCS\Database\Capsule;

final class World
{
    public const NOW = '2026-11-29 09:00:00';
    /** @var list<float> the import's pauses between lines (it does not wait in the tests) */
    public static array $slept = [];

    /** A fresh WHMCS with the addon active; the admin (1 = Full Administrator) is logged in. */
    public static function make(int $admin = 1): FakePanel
    {
        $panel = new FakePanel();
        Module::$transport = $panel;
        Capsule::reset();
        DbActivityLog::forget();
        Setting::$values = [];
        Whmcs::$version = '9.1.2';
        Db::$now = new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC'));
        self::$slept = [];
        Importer::$sleep = static function (float $s): void {
            self::$slept[] = $s;
        };
        $_SESSION = ['adminid' => $admin];
        $GLOBALS['iptvos_test_localapi'] = [];
        $GLOBALS['iptvos_test_localapi_answer'] = ['result' => 'success'];
        $GLOBALS['iptvos_test_localapi_answers'] = ['DecryptPassword' => [['result' => 'success', 'password' => 'ipk_eu_key_from_password']]];
        $GLOBALS['iptvos_test_log'] = [];
        (new Migrations(Capsule::schema()))->install();
        Capsule::$tables += [
            'tbladmins' => [
                ['id' => 1, 'roleid' => 1, 'language' => 'english'],
                ['id' => 2, 'roleid' => 2, 'language' => 'english'],
                ['id' => 3, 'roleid' => 3, 'language' => 'english'],
            ],
            'tbladminroles' => [['id' => 1, 'name' => 'Full Administrator'], ['id' => 2, 'name' => 'Sales Operator'], ['id' => 3, 'name' => 'Support Operator']],
            'tbladdonmodules' => [
                ['module' => 'iptvos', 'setting' => 'version', 'value' => '1.0.0'],
                ['module' => 'iptvos', 'setting' => 'access', 'value' => '1,2'],
            ],
            'tblservers' => [
                ['id' => 1, 'name' => 'Main', 'hostname' => 'panel.example.com', 'ipaddress' => '', 'port' => '', 'secure' => 'on', 'type' => 'iptvos', 'accesshash' => 'ipk_main_key_abcdef', 'password' => '', 'disabled' => 0],
                ['id' => 2, 'name' => '', 'hostname' => 'eu.example.org', 'ipaddress' => '', 'port' => '', 'secure' => 'on', 'type' => 'iptvos', 'accesshash' => '', 'password' => 'encrypted', 'disabled' => 0],
                ['id' => 3, 'name' => 'Old', 'hostname' => 'old.example.net', 'ipaddress' => '', 'port' => '', 'secure' => '', 'type' => 'iptvos', 'accesshash' => 'ipk_old', 'password' => '', 'disabled' => 1],
                ['id' => 4, 'name' => 'cPanel', 'hostname' => 'host.example.net', 'type' => 'cpanel', 'accesshash' => 'x', 'password' => '', 'disabled' => 0],
            ],
            'tblproducts' => [
                self::product(10, 'Basic', '7'),
                self::product(11, 'Family', '9', ['configoption5' => '12']),
                self::product(12, 'Box', '7', ['configoption6' => 'mag', 'welcomeemail' => 0]),
                ['id' => 13, 'name' => 'Hosting', 'servertype' => 'cpanel', 'paytype' => 'recurring'],
            ],
            'tblemailtemplates' => [['id' => 5, 'name' => 'IPTV access details']],
            'tblclients' => [
                ['id' => 100, 'firstname' => 'Alex', 'lastname' => 'Moreno', 'companyname' => '', 'email' => 'alex@example.com'],
                ['id' => 101, 'firstname' => '', 'lastname' => '', 'companyname' => 'Example Ltd', 'email' => 'office@example.org'],
            ],
            'tblhosting' => [],
            'tblcustomfields' => [
                ['id' => 50, 'type' => 'product', 'relid' => 10, 'fieldname' => 'Line ID'],
                ['id' => 51, 'type' => 'product', 'relid' => 11, 'fieldname' => 'Line ID|Panel line'],
                ['id' => 52, 'type' => 'product', 'relid' => 11, 'fieldname' => 'Line IDs of friends'],
            ],
            'tblcustomfieldsvalues' => [],
            'tblinvoices' => [],
            'tblinvoiceitems' => [],
        ];
        return $panel;
    }

    public static function done(): void
    {
        Module::$transport = null;
        Whmcs::$version = null;
        Db::$now = null;
        Importer::$sleep = null;
        Setting::$values = [];
        $_SESSION = [];
        $GLOBALS['iptvos_test_localapi_answers'] = [];
        $GLOBALS['iptvos_test_localapi_answer'] = ['result' => 'success'];
    }

    /**
     * @param array<string,mixed> $over
     * @return array<string,mixed>
     */
    public static function product(int $id, string $name, string $package, array $over = []): array
    {
        return array_merge([
            'id' => $id, 'name' => $name, 'servertype' => 'iptvos', 'paytype' => 'recurring', 'welcomeemail' => 5,
            'configoption1' => $package, 'configoption2' => '0', 'configoption3' => '0', 'configoption4' => '0', 'configoption5' => '0',
            'configoption6' => 'line', 'configoption7' => 'whmcs', 'configoption8' => '',
        ], $over);
    }

    /** A service of the module, with its Line ID when given. */
    public static function service(int $id, int $server, string $status, string $username, int $line = 0, string $due = '2026-12-28', int $product = 10, int $client = 100, string $cycle = 'Monthly'): void
    {
        Capsule::$tables['tblhosting'][] = [
            'id' => $id, 'userid' => $client, 'server' => $server, 'packageid' => $product, 'domainstatus' => $status,
            'username' => $username, 'nextduedate' => $due, 'billingcycle' => $cycle,
        ];
        if ($line > 0) {
            Capsule::$tables['tblcustomfieldsvalues'][] = ['fieldid' => $product === 11 ? 51 : 50, 'relid' => $id, 'value' => (string) $line];
        }
    }

    /**
     * The FakePanel's answers for a full reconciliation: one page of lines, the orders.
     *
     * @param list<array<string,mixed>> $lines
     * @param list<array<string,mixed>> $orders
     */
    public static function lines(FakePanel $panel, array $lines, array $orders = []): void
    {
        $panel->on('GET /lines', 200, ['lines' => $lines, 'next_after' => null]);
        $panel->on('GET /lines/panel-orders', 200, ['orders' => $orders, 'next_after' => null]);
    }

    /** @return array<string,mixed> a ping of a key with the WHMCS preset */
    public static function ping(array $over = []): array
    {
        return array_merge([
            'api_version' => 1, 'panel_version' => '1.1.0', 'account_id' => 7, 'username' => 'example-reseller', 'role' => 'reseller', 'credits' => 1240,
            'scopes' => ['lines:read', 'lines:write', 'packages:read', 'credits:read'], 'allowed_ips' => ['203.0.113.24'], 'client_ip' => '203.0.113.24', 'whmcs_module' => null,
        ], $over);
    }

    /** @return list<string> the localAPI commands called, in order (without reading the servers' passwords) */
    public static function commands(): array
    {
        return array_values(array_filter(array_map(static fn (array $c): string => (string) $c[0], $GLOBALS['iptvos_test_localapi']), static fn (string $c): bool => $c !== 'DecryptPassword'));
    }

    /** @return array<string,mixed> the values of the last call of a command */
    public static function call(string $command): array
    {
        foreach (array_reverse($GLOBALS['iptvos_test_localapi']) as [$c, $v]) {
            if ($c === $command) {
                return $v;
            }
        }
        return [];
    }

    /** @param array<string,mixed> ...$answers */
    public static function answer(string $command, array ...$answers): void
    {
        $GLOBALS['iptvos_test_localapi_answers'][$command] = array_values($answers);
    }
}
