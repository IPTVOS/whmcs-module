<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\ClientContext;
use IptvOs\Whmcs\ClientView;
use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\Module;
use IptvOs\Whmcs\Whmcs;
use PHPUnit\Framework\TestCase;
use WHMCS\Config\Setting;
use WHMCS\Database\Capsule;
use WHMCS\Service\ServiceOnDemandRenewal;

/** The client area's view (lib/ClientView.php) and its template. */
final class ClientViewTest extends TestCase
{
    private const NOW = 1795953600; // 2026-11-29 12:00 UTC
    private const DAY = 86400;
    private const SERVER = 'http://tv.example.net';
    private const M3UP = 'http://tv.example.net/get.php?username=demo4821&password=k7Rp2wQx&type=m3u_plus&output=ts';

    protected function setUp(): void
    {
        Capsule::reset();
    }

    protected function tearDown(): void
    {
        Setting::$values = [];
        ServiceOnDemandRenewal::$renewable = [];
        ServiceOnDemandRenewal::$fail = null;
        $GLOBALS['iptvos_test_routes'] = [];
    }

    /** @return array<string,mixed> Provisioner::clientArea() of an active line */
    private function raw(array $over = []): array
    {
        return array_merge([
            'error' => '', 'kind' => 'line', 'status' => 'active', 'expired' => false, 'is_trial' => false,
            'exp_date' => gmdate('Y-m-d\TH:i:s\Z', self::NOW + 104 * self::DAY), 'created_at' => '2026-03-12T12:00:00Z',
            'package' => 'Family · 12 months', 'max_connections' => 3,
            'server' => self::SERVER, 'username' => 'demo4821', 'password' => 'k7Rp2wQx',
            'm3u' => 'http://tv.example.net/get.php?username=demo4821&password=k7Rp2wQx&type=m3u&output=ts', 'm3u_plus' => self::M3UP,
            'enigma2' => 'http://tv.example.net/get.php?username=demo4821&password=k7Rp2wQx&type=enigma22&output=ts',
            'enigma2_script' => 'http://tv.example.net/get.php?username=demo4821&password=k7Rp2wQx&type=enigma22_script&output=ts',
            'portal' => '', 'macs' => [], 'mac_list' => '', 'qr_svg' => '<svg role="img"></svg>',
        ], $over);
    }

    private function ctx(array $over = []): ClientContext
    {
        return new ClientContext(...array_merge(['serviceId' => 501, 'cycle' => 'Annually', 'renewable' => true], $over));
    }

    /** @return array<string,mixed> */
    private function view(array $raw = [], array $ctx = [], string $lang = 'en'): array
    {
        return ClientView::build($this->raw($raw), Lang::get($lang), $this->ctx($ctx), self::NOW);
    }

    /** @param array<string,mixed> $v */
    private static function keys(array $v): array
    {
        return array_map(static fn (array $t): string => $t['key'], $v['tabs']);
    }

    public function testActiveLine(): void
    {
        $v = $this->view();
        $this->assertSame('active', $v['state']);
        $this->assertSame('Active', $v['state_text']);
        $this->assertSame('in 104 days', $v['expires_rel']);
        $this->assertSame('', $v['term_class']);
        $this->assertSame(72, $v['term_pct'], 'a year\'s term with 104 days left');
        $this->assertSame('72% of the term used', $v['term_label']);
        $this->assertSame('3', $v['connections']);
        $this->assertSame('IPTV line', $v['kind_text']);
        $this->assertSame(['tv', 'm3u', 'mobile', 'e2'], self::keys($v));
        $this->assertSame('tv', $v['tab_first']);
        $this->assertSame('iptvos501', $v['uid']);
        $this->assertSame('modules/servers/iptvos/assets', $v['assets'], 'no System URL: relative to WHMCS\' folder');
        $this->assertSame(Module::VERSION, $v['version']);
        $this->assertFalse($v['powered'], 'no "Powered by IPTV OS" unless the addon setting says so');
        $this->assertSame('', $v['accent']);
        $this->assertSame('index.php?rp=/service-renewals/501', $v['renew_url'], 'WHMCS offers the renewal');
        $this->assertSame('', $v['upgrade_url'], 'no upgrade path');
        $this->assertSame('', $v['invoice_url']);
        $this->assertStringStartsWith('<svg class="iptvos-ca__i"', $v['icons']['copy']);
        $this->assertSame(self::SERVER, $v['server'], 'the raw values stay for own templates');
    }

    public function testTabs(): void
    {
        [$tv, $m3u, $mobile, $e2] = $this->view()['tabs'];
        $this->assertSame(['Server', 'Username', 'Password'], array_column($tv['fields'], 'label'));
        $this->assertSame([false, false, true], array_column($tv['fields'], 'secret'));
        $this->assertSame(['iptvos501-srv', 'iptvos501-usr', 'iptvos501-pwd'], array_column($tv['fields'], 'id'));
        $this->assertSame('Copy Username', $tv['fields'][1]['copy_label']);
        $this->assertSame('Up to 3 devices can watch at the same time.', $tv['steps'][2]);
        $this->assertSame('', $tv['qr'], 'the TV tab has no QR code');
        $this->assertSame(['iptvos501-tab-tv', 'iptvos501-panel-tv'], [$tv['tab_id'], $tv['panel_id']]);
        $this->assertSame('', $tv['no_password']);
        $this->assertSame([self::M3UP, $this->raw()['m3u']], array_column($m3u['fields'], 'value'));
        $this->assertSame('<svg role="img"></svg>', $m3u['qr']);
        $this->assertSame(['iptvos501-msrv', 'iptvos501-musr', 'iptvos501-mpwd'], array_column($mobile['fields'], 'id'), 'own ids per tab');
        $this->assertNotSame('', $mobile['qr']);
        $this->assertSame('wget -qO- "' . $this->raw()['enigma2_script'] . '" | sh', $e2['fields'][0]['value'], 'as the panel shows it');
        // a value that would break out of the quotes is no command at all
        foreach (['http://tv.example.net/x"; rm -rf / #', 'http://tv.example.net/$(id)', 'http://tv.example.net/`id`', "http://tv.example.net/a\nb", 'http://tv.example.net/a b', 'http://tv.example.net/a\\"', "http://tv.example.net/a'b", 'ftp://tv.example.net/x', 'javascript:alert(1)', 'http://"evil"/'] as $bad) {
            $this->assertSame('', ClientView::shellUrl($bad), $bad);
            $bt = array_values(array_filter($this->view(['enigma2_script' => $bad])['tabs'], static fn (array $t): bool => $t['key'] === 'e2'))[0] ?? [];
            $this->assertSame(['iptvos501-e2u'], array_column($bt['fields'] ?? [], 'id'), $bad . ': only the link');
        }
        $this->assertSame('https://tv.example.net:8443/get.php?u=a%20b&p=x!*(1)', ClientView::shellUrl('https://tv.example.net:8443/get.php?u=a%20b&p=x!*(1)'));
        $this->assertSame('Playlist link (for plugins)', $e2['fields'][1]['label']);
    }

    public function testConnectionSteps(): void
    {
        $this->assertSame('One device can watch at a time.', $this->view(['max_connections' => 1])['tabs'][0]['steps'][2]);
        $v = $this->view(['max_connections' => 0]);
        $this->assertSame('Unlimited', $v['connections']);
        $this->assertCount(2, $v['tabs'][0]['steps'], 'no limit, no step about it');
    }

    public function testMissingValuesAreLeftOut(): void
    {
        $v = $this->view(['password' => '']);
        $this->assertSame(['Server', 'Username'], array_column($v['tabs'][0]['fields'], 'label'));
        $this->assertStringContainsString('Reset password', $v['tabs'][0]['no_password']);
        // the panel hides the server address: no Xtream login, the links stay
        $v = $this->view(['server' => '', 'enigma2' => '', 'enigma2_script' => '']);
        $this->assertSame(['m3u', 'mobile'], self::keys($v), 'Android & iOS keeps its QR code');
        $this->assertSame([], $v['tabs'][1]['fields']);
        $v = $this->view(['server' => '', 'm3u' => '', 'm3u_plus' => '', 'enigma2' => '', 'enigma2_script' => '', 'qr_svg' => '']);
        $this->assertSame([], $v['tabs']);
        $this->assertSame('', $v['tab_first']);
    }

    public function testMag(): void
    {
        $v = $this->view(['kind' => 'mag', 'portal' => 'http://tv.example.net/c/', 'mac_list' => '00:1A:79:00:00:01', 'max_connections' => 1]);
        $this->assertSame('MAG box', $v['kind_text']);
        $this->assertSame(['mag'], self::keys($v));
        $mag = $v['tabs'][0];
        $this->assertSame(['Portal URL'], array_column($mag['fields'], 'label'));
        $this->assertSame('00:1A:79:00:00:01', $mag['mac']);
        $this->assertSame('Scan to copy the portal address to your phone.', $mag['qr_text']);
        $this->assertSame('', $mag['no_password']);
    }

    public function testStates(): void
    {
        $this->assertSame('trial', $this->view(['is_trial' => true])['state']);
        $v = $this->view(['status' => 'suspended']);
        $this->assertSame(['suspended', 'Suspended', []], [$v['state'], $v['state_text'], $v['tabs']], 'no access data while paused');
        $v = $this->view(['status' => 'banned']);
        $this->assertSame(['suspended', 'Blocked'], [$v['state'], $v['state_text']]);
        $v = $this->view(['expired' => true, 'exp_date' => gmdate('Y-m-d\TH:i:s\Z', self::NOW - 8 * self::DAY)]);
        $this->assertSame(['expired', 'Expired', []], [$v['state'], $v['state_text'], $v['tabs']]);
        $this->assertSame(['8 days ago', 100, 'over'], [$v['expires_rel'], $v['term_pct'], $v['term_class']]);
        $this->assertSame('terminated', $this->view(['status' => 'deleted'])['state']);
        $this->assertSame('Abgelaufen', $this->view(['expired' => true], [], 'de')['state_text']);
    }

    public function testTerm(): void
    {
        $l = Lang::get('en');
        $at = fn (int $s, array $raw = [], array $ctx = []): array => ClientView::term(
            $this->raw(['exp_date' => gmdate('Y-m-d\TH:i:s\Z', self::NOW + $s)] + $raw),
            $l,
            $this->ctx($ctx),
            self::NOW,
        );
        $soon = $at(6 * self::DAY - 60);
        $this->assertSame(['in 6 days', 'soon'], [$soon['expires_rel'], $soon['term_class']]);
        $this->assertSame('in 1 day', $at(3600)['expires_rel']);
        $this->assertSame('today', $at(-3600)['expires_rel']);
        $this->assertSame('1 day ago', $at(-self::DAY - 60)['expires_rel']);
        $this->assertSame('2026-12-09', $at(10 * self::DAY)['expires_date']);
        $this->assertSame('09/12/2026', $at(10 * self::DAY, [], ['dateFormat' => 'DD/MM/YYYY'])['expires_date']);
        // no recurring cycle: the term runs from the line's start
        $free = $at(10 * self::DAY, ['created_at' => gmdate('Y-m-d\TH:i:s\Z', self::NOW - 30 * self::DAY)], ['cycle' => 'Free Account']);
        $this->assertSame(75, $free['term_pct']);
        $this->assertSame(100, $at(10 * self::DAY, ['created_at' => ''], ['cycle' => 'One Time'])['term_pct']);
        $never = ClientView::term($this->raw(['exp_date' => '']), $l, $this->ctx(), self::NOW);
        $this->assertSame(['never', '', -1], [$never['expires_date'], $never['expires_rel'], $never['term_pct']]);
    }

    public function testDateFormats(): void
    {
        $t = 1797163200; // 2026-12-13 12:00 UTC
        $this->assertSame('13.12.2026', ClientView::date($t, 'DD.MM.YYYY'));
        $this->assertSame('12/13/2026', ClientView::date($t, 'MM/DD/YYYY'));
        $this->assertSame('2026/12/13', ClientView::date($t, 'YYYY/MM/DD'));
        $this->assertSame('2026-12-13', ClientView::date($t, ''));
        $this->assertSame('2026-12-13', ClientView::date($t, 'DD/DD/YYYY'), 'nonsense: the ISO date');
        $this->assertSame('2026-12-13', ClientView::date($t, 'l jS <b>'));
    }

    public function testActions(): void
    {
        $v = $this->view([], ['unpaidInvoiceId' => 77, 'upgradable' => true]);
        $this->assertSame('viewinvoice.php?id=77', $v['invoice_url']);
        $this->assertSame('', $v['renew_url'], 'an open invoice is the renewal');
        $this->assertSame('upgrade.php?type=package&id=501', $v['upgrade_url']);
        $this->assertSame('submitticket.php', $v['support_url']);
        $this->assertSame('', $this->view([], ['renewable' => false])['renew_url'], 'WHMCS does not offer the renewal: no Renew');
        $this->assertSame('', $this->view(['expired' => true], ['renewable' => false])['renew_url'], 'nor in the notice of an expired line');
        $this->assertSame('index.php?rp=/service-renewals/501', $this->view(['expired' => true])['renew_url'], 'Renew now');
        $v = $this->view(['status' => 'suspended'], ['whmcsStatus' => 'Suspended', 'upgradable' => true]);
        $this->assertSame(['', ''], [$v['renew_url'], $v['upgrade_url']], 'WHMCS renews and upgrades active services only');
        $this->assertSame('', $this->view(['expired' => true], ['upgradable' => true])['upgrade_url'], 'renew first');

        // Reset password: a form with the session's token, for an active line with access data
        $v = $this->view();
        $this->assertSame(['clientarea.php?action=productdetails&id=501&modop=custom&a=ResetPassword', $GLOBALS['iptvos_test_token']], [$v['reset_url'], $v['reset_token']]);
        $this->assertSame('', $this->view(['status' => 'suspended'], ['whmcsStatus' => 'Suspended'])['reset_url']);
        $this->assertSame('', $this->view(['kind' => 'mag', 'portal' => 'http://tv.example.net/c/', 'mac_list' => '00:1A:79:00:00:01'])['reset_url'], 'a MAG box has no password');
    }

    public function testRenewUrl(): void
    {
        $this->assertSame('index.php?rp=/service-renewals/501', $this->ctx()->renewUrl(), 'no routePath() answer: WHMCS\' route by hand');
        $GLOBALS['iptvos_test_routes'] = ['service-renewals-service' => '/portal/index.php?rp=/service-renewals/%s'];
        $this->assertSame('/portal/index.php?rp=/service-renewals/982', $this->ctx(['serviceId' => 982])->renewUrl(), 'WHMCS\' routePath(), with its folder');
        $this->assertSame('/portal/index.php?rp=/service-renewals/501', $this->view()['renew_url']);
        $this->assertSame('', $this->view([], ['unpaidInvoiceId' => 77])['renew_url']);
    }

    /** Renew only when WHMCS' own button would show: WHMCS' ServiceOnDemandRenewal decides. */
    public function testRenewable(): void
    {
        ServiceOnDemandRenewal::$renewable = [501 => true, 502 => false];
        $this->assertTrue(Whmcs::renewable(501), 'renewals on, the cycle allowed, inside the renewal period');
        $this->assertFalse(Whmcs::renewable(502), 'renewals off, the cycle not allowed or before the renewal period');
        $this->assertFalse(Whmcs::renewable(503), 'no such service');
        $this->assertFalse(Whmcs::renewable(0));
        ServiceOnDemandRenewal::$fail = new \RuntimeException('database down');
        $this->assertFalse(Whmcs::renewable(501), 'WHMCS fails: no Renew rather than an error page');
    }

    public function testError(): void
    {
        $v = ClientView::build(['error' => 'The line is not set up yet.'], Lang::get('en'), $this->ctx(), self::NOW);
        $this->assertSame('The line is not set up yet.', $v['error']);
        $this->assertArrayNotHasKey('tabs', $v);
        $this->assertArrayHasKey('alert', $v['icons'], 'the error notice has its icon');
    }

    public function testColor(): void
    {
        $this->assertSame('#0f766e', ClientContext::color(' #0F766E '));
        $this->assertSame('#0f7', ClientContext::color('#0f7'));
        foreach (['', 'red', '#12345', '#0f766e;color:red', 'url(x)', '#gggggg'] as $bad) {
            $this->assertSame('', ClientContext::color($bad), $bad);
        }
    }

    public function testContextFromWhmcs(): void
    {
        Setting::$values['SystemURL'] = 'https://billing.example.com/portal/';
        Setting::$values['DateFormat'] = 'DD.MM.YYYY';
        Capsule::$tables = [
            'tblinvoices' => [['id' => 70, 'status' => 'Paid'], ['id' => 77, 'status' => 'Unpaid'], ['id' => 80, 'status' => 'Unpaid']],
            'tblinvoiceitems' => [['invoiceid' => 70, 'relid' => 501, 'type' => 'Hosting'], ['invoiceid' => 77, 'relid' => 501, 'type' => 'Hosting'],
                ['invoiceid' => 80, 'relid' => 502, 'type' => 'Hosting']],
            'tblproduct_upgrade_products' => [['product_id' => 4, 'upgrade_product_id' => 5]],
            'tbladdonmodules' => [['module' => 'iptvos', 'setting' => 'client_accent', 'value' => '#0F766E'],
                ['module' => 'iptvos', 'setting' => 'client_powered', 'value' => 'on'], ['module' => 'other', 'setting' => 'client_accent', 'value' => '#000000']],
        ];
        ServiceOnDemandRenewal::$renewable = [501 => true];
        $c = ClientContext::fromParams(['serviceid' => 501, 'pid' => 4, 'status' => 'Active', 'model' => new FakeModel('Quarterly')]);
        $this->assertSame([501, 'Active', 'Quarterly', 3, 77, true, '/portal', '#0f766e', true, 'DD.MM.YYYY', true],
            [$c->serviceId, $c->whmcsStatus, $c->cycle, $c->months(), $c->unpaidInvoiceId, $c->upgradable, $c->webRoot, $c->accent, $c->powered, $c->dateFormat, $c->renewable]);
        $this->assertSame('/portal/modules/servers/iptvos/assets', ClientView::build($this->raw(), Lang::get('en'), $c, self::NOW)['assets']);

        Setting::$values['SystemURL'] = 'https://billing.example.com';
        Capsule::$tables['tbladdonmodules'] = []; // the addon is not active
        $c = ClientContext::fromParams(['serviceid' => 503, 'pid' => 9, 'billingcycle' => 'Monthly']);
        $this->assertSame([0, false, '', '', false, 'Active', 1, false], [$c->unpaidInvoiceId, $c->upgradable, $c->webRoot, $c->accent, $c->powered, $c->whmcsStatus, $c->months(), $c->renewable]);
        $this->assertSame('/modules/servers/iptvos/assets', ClientView::build($this->raw(), Lang::get('en'), $c, self::NOW)['assets']);

        Capsule::$fail = new \RuntimeException('database down');
        $c = ClientContext::fromParams(['serviceid' => 501, 'pid' => 4]);
        $this->assertSame([0, false, '', false], [$c->unpaidInvoiceId, $c->upgradable, $c->accent, $c->powered], 'the page still shows');
    }

    /** Smarty 4 in WHMCS 9: no PHP in the template, no PHP functions as modifiers, balanced blocks. */
    public function testTemplateIsPlainSmarty(): void
    {
        $tpl = (string) file_get_contents(__DIR__ . '/../modules/servers/iptvos/templates/overview.tpl');
        foreach (['{php', '{include_php', '{fetch', '$smarty.', '<style', 'cdn', 'http://', 'https://', 'onclick'] as $bad) {
            $this->assertStringNotContainsStringIgnoringCase($bad, $tpl);
        }
        preg_match_all('/\|([a-z_]+)/', $tpl, $m);
        $this->assertSame(['escape'], array_values(array_unique($m[1])), 'only Smarty\'s own escape');
        foreach (['if', 'foreach'] as $block) {
            $this->assertSame(preg_match_all('/\{' . $block . '\s/', $tpl), substr_count($tpl, '{/' . $block . '}'), $block);
        }
        $this->assertSame(1, substr_count($tpl, '<script'), 'one script, the module\'s own');
        $this->assertStringContainsString('src="{$assets|escape}/iptvos-client.js', $tpl);
        $this->assertStringNotContainsString('IPTV OS', preg_replace('/\{\*.*?\*\}/s', '', $tpl) ?? '', 'brand-neutral: the name only comes from $lang.powered');
        $this->assertDoesNotMatchRegularExpression('/class="[^"]*\b(btn|card|row|col-|form-control|nav|tab-pane|alert)\b/', $tpl, 'no Bootstrap class: same on BS3, BS4 and Nexus');
    }

    public function testAssets(): void
    {
        $dir = __DIR__ . '/../modules/servers/iptvos/assets/';
        $js = (string) file_get_contents($dir . 'iptvos-client.js');
        $css = (string) file_get_contents($dir . 'iptvos-client.css');
        foreach ([$js, $css] as $f) {
            $this->assertDoesNotMatchRegularExpression('#https?://|@import|fetch\(|XMLHttpRequest#', $f, 'no outside request');
        }
        preg_match_all('/([^{}]+)\{/', preg_replace('#/\*.*?\*/#s', '', $css) ?? '', $m);
        $this->assertGreaterThan(50, count($m[1]));
        foreach (array_filter($m[1], static fn (string $s): bool => !str_starts_with(trim($s), '@')) as $selector) {
            foreach (explode(',', $selector) as $s) {
                $this->assertStringStartsWith('.iptvos-ca', trim($s), 'every rule is scoped: ' . trim($s));
            }
        }
        $this->assertLessThan(8192, strlen($js), 'one small file');
    }
}
