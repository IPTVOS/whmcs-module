<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\Requirements;
use IptvOs\Whmcs\Whmcs;
use PHPUnit\Framework\TestCase;
use WHMCS\Config\Setting;

final class RequirementsTest extends TestCase
{
    protected function tearDown(): void
    {
        Whmcs::$version = null;
        \WHMCS\Application::$canonical = '';
        Setting::$values = [];
        unset($GLOBALS['CONFIG']);
    }

    public function testWhmcs9OnPhp82AndNewer(): void
    {
        $en = Lang::get('en');
        foreach (['9.0.0', '9.0.1-release.1', '9.1.2', '10.0'] as $w) {
            foreach (['8.2.0', '8.3.6', '8.4.23'] as $php) {
                $this->assertNull(Requirements::problem($en, $w, $php), $w . ' / ' . $php);
            }
        }
    }

    public function testOlderWhmcsIsRefused(): void
    {
        $this->assertSame(
            'The IPTV OS module needs WHMCS 9.0 or newer; this is WHMCS 8.13.6-release.1.',
            Requirements::problem(Lang::get('en'), '8.13.6-release.1', '8.3.0'),
        );
        $this->assertSame(
            'Das IPTV-OS-Modul braucht WHMCS 9.0 oder neuer; das hier ist WHMCS 8.13.',
            Requirements::problem(Lang::get('de'), '8.13', '8.3.0'),
        );
    }

    public function testOlderPhpIsRefused(): void
    {
        $this->assertSame(
            'The IPTV OS module needs PHP 8.2 or newer; this server runs PHP 8.1.27.',
            Requirements::problem(Lang::get('en'), '9.0.0', '8.1.27'),
        );
    }

    public function testUnknownWhmcsVersionIsNotRefused(): void
    {
        $this->assertNull(Requirements::problem(Lang::get('en'), '', '8.3.0'));
        $this->assertNull(Requirements::problem(Lang::get('en'), 'unknown', '8.3.0'));
    }

    public function testNumeric(): void
    {
        $this->assertSame('9.0.1', Requirements::numeric('9.0.1-release.1'));
        $this->assertSame('8.13', Requirements::numeric('8.13'));
        $this->assertSame('9.1.2', Requirements::numeric(' v9.1.2.4'));
        $this->assertSame('', Requirements::numeric('release'));
    }

    /** WHMCS' version: from the application, else its settings, else $CONFIG; the tests' override first. */
    public function testWhmcsVersion(): void
    {
        $this->assertSame('', Whmcs::version());
        $GLOBALS['CONFIG'] = ['Version' => '8.13.1-release.1'];
        $this->assertSame('8.13.1-release.1', Whmcs::version(), 'no setting: $CONFIG');
        Setting::$values['Version'] = '9.0.2-release.1';
        $this->assertSame('9.0.2-release.1', Whmcs::version(), 'the setting first');
        \WHMCS\Application::$canonical = '9.0.3';
        $this->assertSame('9.0.3', Whmcs::version(), 'WHMCS\' application first');
        Whmcs::$version = '9.1.0';
        $this->assertSame('9.1.0', Whmcs::version());
        $this->assertNull(Requirements::problem(Lang::get('en')));
        Whmcs::$version = '8.13.0';
        $this->assertNotNull(Requirements::problem(Lang::get('en')));
    }
}
