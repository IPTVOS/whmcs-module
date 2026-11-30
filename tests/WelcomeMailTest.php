<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Client;
use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\WelcomeMail;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

/** The welcome e-mail "IPTV access details" and the merge fields hooks.php adds to it. */
final class WelcomeMailTest extends TestCase
{
    private FakePanel $panel;

    protected function setUp(): void
    {
        Capsule::reset();
        $GLOBALS['iptvos_test_localapi_answers'] = ['DecryptPassword' => [['result' => 'success', 'password' => 'ipk_k']]];
        $this->panel = new FakePanel();
        Capsule::$tables['tblhosting'] = [['id' => 2311, 'packageid' => 11, 'server' => 1, 'username' => 'demo4821']];
        Capsule::$tables['tblproducts'] = [['id' => 11, 'servertype' => 'iptvos'], ['id' => 12, 'servertype' => 'cpanel']];
        Capsule::$tables['tblservers'] = [['id' => 1, 'type' => 'iptvos', 'name' => 'IPTV OS – panel.example.com', 'hostname' => 'panel.example.com', 'secure' => 'on', 'port' => 0, 'password' => 'ENCRYPTED==', 'accesshash' => '']]; // WHMCS keeps an empty Port as 0
        Capsule::$tables['tblcustomfields'] = [['id' => 5, 'type' => 'product', 'relid' => 11, 'fieldname' => 'Line ID|Line']];
        Capsule::$tables['tblcustomfieldsvalues'] = [['fieldid' => 5, 'relid' => 2311, 'value' => '8812']];
    }

    protected function tearDown(): void
    {
        $GLOBALS['iptvos_test_localapi_answers'] = [];
    }

    /** @return array<string,string> */
    private function fields(array $vars): array
    {
        return WelcomeMail::mergeFields($vars, function (string $base, string $key): Client {
            $this->assertSame(['https://panel.example.com', 'ipk_k'], [$base, $key]);
            return new Client($base, $key, $this->panel, null, 30, 0, static function (int $s): void {
            });
        });
    }

    public function testTheTextInEveryLanguage(): void
    {
        foreach (['en' => 'Your TV access details', 'de' => 'Ihre TV-Zugangsdaten', 'tr' => 'TV erişim bilgileriniz', 'fr' => 'Vos accès TV', 'es' => 'Sus datos de acceso a la TV'] as $code => $subject) {
            $t = WelcomeMail::texts()[$code];
            $this->assertSame($subject, $t['subject']);
            foreach (['{$client_first_name}', '<strong>{$service_product_name}</strong>', '{$service_username}', '{if $iptv_line_type eq "mag"}', '{if $iptv_server}<tr>', '{$signature}', '{$whmcs_url}clientarea.php?action=productdetails&amp;id={$service_id}'] as $part) {
                $this->assertStringContainsString($part, $t['message'], $code);
            }
            $this->assertStringNotContainsString('{$service_password}', $t['message'], $code . ': no password in the e-mail');
            $this->assertStringNotContainsString('{$iptv_m3u}', $t['message'], $code . ': no playlist (it holds the login)');
        }
        $preview = WelcomeMail::preview(Lang::get('en'));
        $this->assertStringContainsString('<p>Dear Alex,</p><p>your service <strong>Family · 12 months</strong> is ready.</p><p>Use these details', $preview);
        $this->assertStringContainsString('<code>http://tv.example.net</code>', $preview);
        $this->assertStringNotContainsString('{', $preview, 'no Smarty left in the preview');
        $this->assertStringNotContainsString('MAG box', $preview);
    }

    public function testMergeFieldsOfALine(): void
    {
        $this->panel->on('GET /lines/8812/access', 200, [
            'kind' => 'line', 'server' => 'http://tv.example.net', 'username' => 'demo4821', 'password' => 'secret12',
            'm3u' => 'http://tv.example.net/get.php?username=demo4821&password=secret12&type=m3u', 'm3u_plus' => 'http://tv.example.net/get.php?username=demo4821&password=secret12&type=m3u_plus',
            'portal' => null,
        ]);
        $this->assertSame([
            'iptv_server' => 'http://tv.example.net', 'iptv_line_type' => 'line',
            'iptv_m3u' => 'http://tv.example.net/get.php?username=demo4821&password=secret12&type=m3u_plus', 'iptv_portal' => '',
        ], $this->fields(['messagename' => 'IPTV access details', 'relid' => 2311]));
        $this->assertSame('https://panel.example.com/api/v1/lines/8812/access', $this->panel->requests[0]['url'], 'Port 0 is no port');
    }

    public function testMergeFieldsOfAMagBox(): void
    {
        $this->panel->on('GET /lines/8812/access', 200, ['kind' => 'mag', 'server' => 'http://tv.example.net', 'password' => null, 'portal' => null, 'portal_shared' => 'http://tv.example.net/c/']);
        $f = $this->fields(['messagename' => 'IPTV access details', 'relid' => 2311]);
        $this->assertSame(['mag', 'http://tv.example.net/c/', ''], [$f['iptv_line_type'], $f['iptv_portal'], $f['iptv_m3u']]);
    }

    public function testOtherEmailsAndBrokenServicesGetNothing(): void
    {
        $this->assertSame([], $this->fields(['messagename' => 'Hosting Account Welcome Email', 'relid' => 2311]), 'another e-mail: untouched');
        $empty = ['iptv_server' => '', 'iptv_line_type' => '', 'iptv_m3u' => '', 'iptv_portal' => ''];
        Capsule::$tables['tblhosting'][] = ['id' => 2312, 'packageid' => 12, 'server' => 1];
        $this->assertSame($empty, $this->fields(['messagename' => 'IPTV access details', 'relid' => 2312]), 'not an IPTV OS product');
        $this->assertSame($empty, $this->fields(['messagename' => 'IPTV access details', 'relid' => 9999]), 'no such service');
        $this->panel->fail('GET /lines/8812/access', 'not_found', 'Line not found.', 404);
        $this->assertSame($empty, $this->fields(['messagename' => 'IPTV access details', 'relid' => 2311]), 'the panel fails: the e-mail still goes');
        Capsule::$tables['tblcustomfieldsvalues'] = [];
        $this->assertSame($empty, $this->fields(['messagename' => 'IPTV access details', 'relid' => 2311]), 'no line yet');
    }

    public function testTheHookIsRegistered(): void
    {
        $hooks = $GLOBALS['iptvos_test_hooks']['EmailPreSend'] ?? [];
        $this->assertCount(2, $hooks, 'the addon\'s (the import) and the server module\'s');
        $this->assertSame([], $hooks[0](['messagename' => 'New Order Notification', 'relid' => 1]), 'no import runs');
        $this->assertSame([], $hooks[1](['messagename' => 'Invoice Created', 'relid' => 1]));
    }
}
