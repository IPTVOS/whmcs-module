<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Client;
use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\Module;
use IptvOs\Whmcs\ModuleRelease;
use IptvOs\Whmcs\PanelServer;
use IptvOs\Whmcs\Response;
use IptvOs\Whmcs\Signature;
use IptvOs\Whmcs\UpdatePage;
use IptvOs\Whmcs\Updater;
use IptvOs\Whmcs\Updates;
use PHPUnit\Framework\TestCase;
use WHMCS\Config\Setting;
use WHMCS\Database\Capsule;

/** lib/UpdatePage.php: the banner, the one-click update with its result and Roll back, the widget, the note and the e-mail. */
final class UpdatePageTest extends TestCase
{
    private ModuleTree $tree;
    private FakePanel $panel;
    private ModuleRelease $release;
    private string $zip;
    /** @var list<string> the versions the migrations ran from */
    private array $migrated = [];

    protected function setUp(): void
    {
        if (!TestKey::canSign()) {
            $this->markTestSkipped('this PHP cannot make Ed25519 signatures (neither sodium nor OpenSSL with Ed25519)');
        }
        Setting::$values = [];
        Capsule::reset();
        Capsule::$tables['tbladmins'] = [['id' => 1, 'roleid' => 1, 'language' => ''], ['id' => 2, 'roleid' => 2, 'language' => '']];
        $GLOBALS['iptvos_test_activity'] = [];
        $GLOBALS['iptvos_test_token'] = 'tok3n';
        $GLOBALS['iptvos_test_localapi'] = [];
        $GLOBALS['iptvos_test_localapi_answer'] = ['result' => 'success'];
        $this->tree = new ModuleTree(Module::VERSION);
        $next = self::next();
        [$this->release, $this->zip] = ModuleTree::release($next, ModuleTree::files($next));
        $this->panel = new FakePanel();
        $this->panel->on('GET /ping', 200, ['api_version' => 1, 'whmcs_module' => $this->release->toArray()]);
        Module::$transport = $this->panel;
    }

    protected function tearDown(): void
    {
        Module::$transport = null;
        Setting::$values = [];
        Signature::$backend = null;
        $GLOBALS['iptvos_test_token'] = 'tok3n';
        if (isset($this->tree)) {
            $this->tree->remove();
        }
    }

    /** The version after Module::VERSION. */
    private static function next(): string
    {
        $p = explode('.', (string) preg_replace('/-.*$/', '', Module::VERSION));
        return $p[0] . '.' . ((int) $p[1] + 1) . '.0';
    }

    private function page(int $admin = 1): UpdatePage
    {
        $servers = [new PanelServer(3, 'Main', ['serverhostname' => 'panel.example.com', 'serveraccesshash' => 'ipk_updatekey'])];
        return new UpdatePage(
            Lang::get('en'),
            new Updates(),
            new Updater($this->tree->modules, TestKey::PUBLIC),
            $servers,
            'addonmodules.php?module=iptvos',
            $admin,
            static fn (PanelServer $s): Client => Client::forServer($s->params, Lang::get('en'), 60, 0),
            function (string $from): array {
                $this->migrated[] = $from;
                return ['9.9.9'];
            },
        );
    }

    public function testBannerWithTheUpdateButton(): void
    {
        $html = $this->page()->handle('GET', []);
        $this->assertSame(['GET /api/v1/ping'], array_map(static fn (array $r): string => $r['method'] . ' ' . (string) parse_url($r['url'], PHP_URL_PATH), $this->panel->requests), 'the panel was asked');
        $this->assertStringContainsString('IPTV OS module ' . self::next() . ' is available (you have ' . Module::VERSION . ').', $html);
        $this->assertStringContainsString('<li>New &lt;b&gt;widget&lt;/b&gt;.</li>', $html, 'the changelog, escaped');
        $this->assertStringContainsString('action="addonmodules.php?module=iptvos&amp;update=run"', $html);
        $this->assertStringContainsString('name="token" value="tok3n"', $html);
        $this->assertStringNotContainsString('Update by hand', $html);
        $this->page()->handle('GET', []);
        $this->assertCount(1, $this->panel->requests, 'asked at most every 12 hours');
    }

    public function testNoBannerWhenUpToDate(): void
    {
        Module::$transport = (new FakePanel())->on('GET /ping', 200, ['api_version' => 1, 'whmcs_module' => null]);
        $this->assertSame('', $this->page()->handle('GET', []));
    }

    public function testNotAFullAdminGetsTheStepsByHand(): void
    {
        $html = $this->page(2)->handle('GET', []);
        $this->assertStringNotContainsString('update=run', $html);
        $this->assertStringContainsString('only a Full Administrator may update the module', $html);
        $this->assertStringContainsString('Update by hand', $html);
        $this->assertStringContainsString('download ' . $this->release->file, $html);
        $this->assertStringContainsString($this->release->sha256, $html);
        // and the run is refused even when posted
        $html = $this->page(2)->handle('POST', ['update' => 'run', 'token' => 'tok3n']);
        $this->assertStringContainsString('The update did not run: only a Full Administrator may update the module.', $html);
        $this->assertSame("<?php // server " . Module::VERSION . "\n", $this->tree->read('servers/iptvos/iptvos.php'));
    }

    public function testPanelFirst(): void
    {
        $r = new ModuleRelease($this->release->version, $this->release->file, $this->release->size, $this->release->sha256, [], 2, $this->release->sums, $this->release->signature);
        Module::$transport = (new FakePanel())->on('GET /ping', 200, ['api_version' => 1, 'whmcs_module' => $r->toArray()]);
        $html = $this->page()->handle('GET', []);
        $this->assertStringContainsString('alert-warning', $html);
        $this->assertStringContainsString('needs panel API v2, but your panel speaks v1: update your panel first.', $html);
        $this->assertStringNotContainsString('update=run', $html);
        $this->assertStringNotContainsString('Update by hand', $html);
    }

    public function testOneClickUpdateThenResultThenRollBack(): void
    {
        $this->panel->on('GET /whmcs-module/download', 200, null);
        Module::$transport = new class ($this->panel, $this->zip) implements \IptvOs\Whmcs\Transport {
            public function __construct(private FakePanel $panel, private string $zip)
            {
            }

            public function send(string $method, string $url, array $headers, ?string $body, int $timeout, int $maxBytes = 0): Response
            {
                $r = $this->panel->send($method, $url, $headers, $body, $timeout);
                return str_ends_with($url, '/whmcs-module/download') ? new Response(200, ['content-type' => 'application/zip'], $this->zip) : $r;
            }
        };
        $html = $this->page()->handle('POST', ['update' => 'run', 'token' => 'tok3n']);
        $this->assertStringContainsString('The files of ' . self::next() . ' are in place.', $html);
        $this->assertStringContainsString('<form method="post" action="addonmodules.php?module=iptvos&amp;update=done" id="iptvos-update-finish"><input type="hidden" name="token" value="tok3n">', $html, 'the next page is a POST with the token');
        $this->assertStringContainsString('document.getElementById("iptvos-update-finish").submit()', $html);
        $download = $this->panel->requests[1];
        $this->assertSame('https://panel.example.com/api/v1/whmcs-module/download', $download['url'], 'from the server\'s own address');
        $this->assertSame('Bearer ipk_updatekey', $download['headers']['Authorization']);
        $this->assertSame("<?php // server " . self::next() . "\n", $this->tree->read('servers/iptvos/iptvos.php'));
        $this->assertSame(['IPTV OS module updated from ' . Module::VERSION . ' to ' . self::next() . ' (one-click, backup kept)'], $GLOBALS['iptvos_test_activity']);
        $log = $GLOBALS['iptvos_test_log'][count($GLOBALS['iptvos_test_log']) - 1];
        $this->assertSame('module-download', $log[1]);
        $this->assertStringContainsString(strlen($this->zip) . ' bytes', $log[3], 'the module log has the size, not the zip');

        // the next page runs in the new version: here it is the one the backup was updated to
        $u = new Updater($this->tree->modules, TestKey::PUBLIC);
        $manifest = $this->tree->modules . '/servers/' . Updater::MANIFEST;
        $m = json_decode((string) file_get_contents($manifest), true);
        $this->assertIsArray($m);
        $m['to'] = Module::VERSION;
        file_put_contents($manifest, (string) json_encode($m));
        $html = $this->page()->handle('GET', ['update' => 'done']);
        $this->assertStringContainsString('The IPTV OS module was updated from ' . Module::VERSION . ' to ' . Module::VERSION . '.', $html);
        $this->assertStringContainsString('id="iptvos-update-finish"', $html, 'a GET only offers the finish');
        $this->assertSame([], $this->migrated, 'a GET does not migrate');
        $this->assertStringContainsString('the form has expired', $this->page()->handle('POST', ['update' => 'done', 'token' => 'wrong']));
        $this->assertStringContainsString('only a Full Administrator', $this->page(2)->handle('POST', ['update' => 'done', 'token' => 'tok3n']));
        $this->assertSame([], $this->migrated);
        $html = $this->page()->handle('POST', ['update' => 'done', 'token' => 'tok3n']);
        $this->assertStringContainsString('The addon&#039;s tables were updated (9.9.9).', $html);
        $this->assertStringContainsString('update=rollback', $html);
        $this->assertStringNotContainsString('id="iptvos-update-finish"', $html);
        $this->assertSame([Module::VERSION], $this->migrated);
        $this->page()->handle('POST', ['update' => 'done', 'token' => 'tok3n']);
        $this->assertSame([Module::VERSION], $this->migrated, 'migrated once');
        $this->assertTrue($u->backup()['migrated'] ?? false);
        $this->assertNotNull($this->page()->backupRow());

        $this->assertStringContainsString('Roll back did not run: only a Full Administrator', $this->page(2)->handle('POST', ['update' => 'rollback', 'token' => 'tok3n']));
        $this->assertStringContainsString('the form has expired', $this->page()->handle('POST', ['update' => 'rollback', 'token' => 'wrong']));
        $page = $this->page();
        $this->assertNull($page->installed);
        $html = $page->handle('POST', ['update' => 'rollback', 'token' => 'tok3n']);
        $this->assertStringContainsString('Version ' . Module::VERSION . ' is back.', $html);
        $this->assertSame(Module::VERSION, $page->installed, 'the status table below shows the version on disk, not the constant loaded before the swap');
        $this->assertSame("<?php // server " . Module::VERSION . "\n", $this->tree->read('servers/iptvos/iptvos.php'));
        $this->assertNull($this->page()->backupRow());
        $this->assertStringContainsString('Roll back did not run: there is no backup.', $this->page()->handle('POST', ['update' => 'rollback', 'token' => 'tok3n']));
    }

    public function testTheRunNeedsTheToken(): void
    {
        $html = $this->page()->handle('POST', ['update' => 'run']);
        $this->assertStringContainsString('The update did not run: the form has expired, open the page again.', $html);
        $GLOBALS['iptvos_test_token'] = '';
        $html = $this->page()->handle('POST', ['update' => 'run', 'token' => '']);
        $this->assertStringContainsString('the form has expired', $html, 'no session token: refused');
        $this->assertSame("<?php // server " . Module::VERSION . "\n", $this->tree->read('servers/iptvos/iptvos.php'));
        $this->assertStringContainsString('update=run', $this->page()->handle('GET', ['update' => 'run']), 'a GET does not run it');
    }

    public function testAFailedDownloadChangesNothing(): void
    {
        $this->panel->fail('GET /whmcs-module/download', 'not_found', 'Not found.', 404);
        $html = $this->page()->handle('POST', ['update' => 'run', 'token' => 'tok3n']);
        $this->assertStringContainsString('The update did not run: the panel did not send the zip (Not found. [not_found]). The module is unchanged.', $html);
        $this->assertStringContainsString('update=run', $html, 'the banner again');
        $this->assertStringStartsWith('IPTV OS module: the update to', $GLOBALS['iptvos_test_activity'][0]);
    }

    public function testATamperedZipIsRefused(): void
    {
        $this->panel->on('GET /whmcs-module/download', 200, ['not' => 'the zip']);
        $html = $this->page()->handle('POST', ['update' => 'run', 'token' => 'tok3n']);
        $this->assertStringContainsString('The update did not run: the download does not have the signed SHA-256.', $html);
        $this->assertFalse($this->tree->exists('servers/' . Updater::BACKUP));
    }

    public function testAServerThatIsGone(): void
    {
        (new Updates())->record(8, ['api_version' => 1, 'whmcs_module' => $this->release->toArray()]);
        $p = new UpdatePage(Lang::get('en'), new Updates(), new Updater($this->tree->modules, TestKey::PUBLIC), [], 'addonmodules.php?module=iptvos', 1);
        $this->assertSame('', $p->handle('POST', ['update' => 'run', 'token' => 'tok3n']), 'a server WHMCS no longer has offers nothing');
        $this->assertFalse((new Updates())->checked());
    }

    public function testRollBackOnlyOfTheUpdateToThisVersion(): void
    {
        // a backup of an update to another version (the files were put back by hand, say)
        $u = new Updater($this->tree->modules, TestKey::PUBLIC);
        [$r, $zip] = ModuleTree::release(self::next());
        $u->install($r, $zip, 1, Module::VERSION);
        $this->assertNull($this->page()->backupRow(), 'the page offers no Roll back');
        $this->assertStringContainsString('Roll back did not run: there is no backup.', $this->page()->handle('POST', ['update' => 'rollback', 'token' => 'tok3n']));
        $this->assertSame("<?php // server " . self::next() . "\n", $this->tree->read('servers/iptvos/iptvos.php'), 'nothing moved');
    }

    public function testDoneWithoutAnUpdateIsTheBanner(): void
    {
        $this->assertStringContainsString('update=run', $this->page()->handle('GET', ['update' => 'done']));
    }

    public function testWidgetAndNote(): void
    {
        $l = Lang::get('en');
        $u = new Updates();
        $this->assertStringContainsString('Not checked yet', UpdatePage::widget($l, $u));
        $this->assertSame('', UpdatePage::note($l, $u, 3));
        $u->record(3, ['api_version' => 1, 'whmcs_module' => $this->release->toArray()]);
        $this->assertStringContainsString('IPTV OS module ' . self::next() . ' is available', UpdatePage::widget($l, $u));
        $this->assertStringContainsString('href="addonmodules.php?module=iptvos"', UpdatePage::widget($l, $u));
        $this->assertStringContainsString('is available', UpdatePage::note($l, $u, 3));
        $this->assertSame('', UpdatePage::note($l, $u, 4), 'another server\'s');
        $u->record(3, ['api_version' => 1, 'whmcs_module' => null]);
        $this->assertStringContainsString('The IPTV OS module is up to date (' . Module::VERSION . ').', UpdatePage::widget($l, $u));
        $u->failed(3, 'The panel did not answer (timeout). [network]');
        $this->assertStringContainsString('could not be asked for updates: The panel did not answer (timeout). [network]', UpdatePage::widget($l, $u));
        $first = new ModuleRelease(self::next(), 'iptvos-whmcs-' . self::next() . '.zip', 1, str_repeat('a', 64), [], 2);
        $u->record(5, ['api_version' => 1, 'whmcs_module' => $first->toArray()]);
        $this->assertStringContainsString('update your panel first', UpdatePage::widget($l, $u));
        $this->assertStringContainsString('update your panel first', UpdatePage::note($l, $u, 5));
    }

    public function testOneEmailPerVersion(): void
    {
        $l = Lang::get('en');
        $u = new Updates();
        $this->assertFalse(UpdatePage::mailAdmins($l, $u), 'nothing new');
        $u->record(3, ['api_version' => 1, 'whmcs_module' => $this->release->toArray()]);
        $this->assertTrue(UpdatePage::mailAdmins($l, $u));
        $this->assertFalse(UpdatePage::mailAdmins($l, $u), 'once');
        [$cmd, $values] = $GLOBALS['iptvos_test_localapi'][0];
        $this->assertSame('SendAdminEmail', $cmd);
        $this->assertSame('IPTV OS module ' . self::next() . ' is available', $values['customsubject']);
        $this->assertSame('system', $values['type']);
        $this->assertStringContainsString('<li>Faster sync.</li>', (string) $values['custommessage']);
        $this->assertCount(1, $GLOBALS['iptvos_test_localapi']);
        // WHMCS did not send: tried again next time
        Setting::$values[Updates::MAILED] = '';
        $GLOBALS['iptvos_test_localapi_answer'] = ['result' => 'error', 'message' => 'no'];
        $this->assertFalse(UpdatePage::mailAdmins($l, $u));
        $this->assertSame('', Setting::$values[Updates::MAILED]);
    }
}
