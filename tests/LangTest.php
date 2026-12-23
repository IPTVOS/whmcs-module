<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Lang;
use PHPUnit\Framework\TestCase;
use WHMCS\Config\Setting;
use WHMCS\Database\Capsule;

final class LangTest extends TestCase
{
    protected function setUp(): void
    {
        Capsule::reset();
        Setting::$values = [];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        Setting::$values = [];
        $_SESSION = [];
    }

    /** Every language has the keys of English, no more, with the same {placeholders}. */
    public function testEveryLanguageHasEveryKey(): void
    {
        $en = Lang::file('en');
        $this->assertGreaterThan(50, count($en));
        foreach (Lang::CODES as $code) {
            $file = Lang::file($code);
            $this->assertSame([], array_values(array_diff(array_keys($en), array_keys($file))), $code . ' lacks these keys');
            $this->assertSame([], array_values(array_diff(array_keys($file), array_keys($en))), $code . ' has keys English does not');
            foreach ($en as $k => $text) {
                preg_match_all('/\{[a-z_]+\}/', $text, $want);
                preg_match_all('/\{[a-z_]+\}/', $file[$k], $got);
                sort($want[0]);
                sort($got[0]);
                $this->assertSame($want[0], $got[0], $code . ' ' . $k);
                $this->assertNotSame('', trim($file[$k]), $code . ' ' . $k);
            }
        }
    }

    /** The client area template only uses texts that exist. */
    public function testTemplateTextsExist(): void
    {
        $tpl = (string) file_get_contents(__DIR__ . '/../modules/servers/iptvos/templates/overview.tpl');
        preg_match_all('/\$lang\.([a-z0-9_]+)/', $tpl, $m);
        $this->assertNotEmpty($m[1]);
        $client = Lang::get('en')->section('client.');
        foreach (array_unique($m[1]) as $key) {
            $this->assertArrayHasKey($key, $client, 'overview.tpl uses $lang.' . $key);
        }
    }

    public function testNormalize(): void
    {
        foreach ([
            'english' => 'en', 'German' => 'de', 'deutsch' => 'de', 'de_DE' => 'de', 'tr-TR' => 'tr', 'turkish' => 'tr',
            'french' => 'fr', 'fr' => 'fr', 'spanish' => 'es', 'castellano' => 'es', 'español' => 'es',
            'esperanto' => 'en', 'portuguese-br' => 'en', '' => 'en', 'xx' => 'en',
        ] as $in => $want) {
            $this->assertSame($want, Lang::normalize((string) $in), (string) $in);
        }
    }

    public function testTextsAndPlaceholders(): void
    {
        $de = Lang::get('german');
        $this->assertSame('de', $de->code);
        $this->assertSame('Paket (monatlich)', $de->t('opt.package_monthly'));
        $this->assertSame('3 Verbindungen', $de->t('pkg.conn_n', ['n' => 3]));
        $this->assertSame('no.such.key', $de->t('no.such.key'), 'an unknown key shows itself');
        $tr = Lang::get('tr')->section('client.');
        $this->assertSame('Kopyala', $tr['copy']);
        $this->assertArrayNotHasKey('client.copy', $tr);
    }

    public function testClientLanguage(): void
    {
        $this->assertSame('en', Lang::forClient()->code, 'nothing set: English');
        Setting::$values['Language'] = 'french';
        $this->assertSame('fr', Lang::forClient()->code, 'WHMCS\' default');
        $_SESSION['Language'] = 'spanish';
        $this->assertSame('es', Lang::forClient()->code, 'the visitor\'s choice');
        $this->assertSame('tr', Lang::forClient(['clientsdetails' => ['language' => 'turkish']])->code, 'the client\'s own');
        $this->assertSame('es', Lang::forClient(['clientsdetails' => ['language' => '']])->code);
    }

    public function testTheManagerCanFixTheClientsLanguage(): void
    {
        Capsule::$tables['tbladdonmodules'] = [['module' => 'iptvos', 'setting' => 'mgr_client_language', 'value' => 'fr']];
        $this->assertSame('fr', Lang::forClient(['clientsdetails' => ['language' => 'turkish']])->code, 'IPTV OS Manager › Settings');
        Capsule::$tables['tbladdonmodules'] = [['module' => 'iptvos', 'setting' => 'mgr_client_language', 'value' => '']];
        $this->assertSame('tr', Lang::forClient(['clientsdetails' => ['language' => 'turkish']])->code, '"" = the client\'s own');
    }

    /** The manager's texts are their own files (lang/manager/), merged with the module's. */
    public function testManagerTexts(): void
    {
        $this->assertSame('Panel charge on WHMCS line', Lang::get('en')->t('mgr.kind_charge'));
        $this->assertSame('WHMCS hattında panel ödemesi', Lang::get('tr')->t('mgr.kind_charge'));
        $this->assertSame('Your TV access', Lang::get('en')->t('client.title'), 'the module\'s own texts are still there');
    }

    public function testAdminLanguage(): void
    {
        $this->assertSame('en', Lang::forAdmin()->code);
        Setting::$values['Language'] = 'german';
        $this->assertSame('de', Lang::forAdmin()->code, 'WHMCS\' default');
        Capsule::$tables['tbladmins'] = [['id' => 3, 'language' => 'turkish'], ['id' => 4, 'language' => 'spanish']];
        $_SESSION['adminid'] = 4;
        $this->assertSame('es', Lang::forAdmin()->code, 'the admin\'s own');
        $_SESSION['adminlang'] = 'french';
        $this->assertSame('fr', Lang::forAdmin()->code, 'the one chosen at the login');
        unset($_SESSION['adminlang']);
        Capsule::$fail = new \RuntimeException('database down');
        $this->assertSame('de', Lang::forAdmin()->code, 'no database: the default');
    }
}
