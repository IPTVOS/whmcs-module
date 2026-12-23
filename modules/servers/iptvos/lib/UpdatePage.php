<?php
// What the admin sees of updates: the banner on the addon's pages with the
// one-click update (or the steps by hand), its result with Roll back, the
// note of the dashboard widget and the service tab, and the e-mail per new
// version. Plain Bootstrap 3, as WHMCS' admin area.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class UpdatePage
{
    /** The addon's page, from the admin area's folder. */
    public const ADDON_LINK = 'addonmodules.php?module=iptvos';

    /** @var callable(PanelServer):Client */
    private $client;
    /** @var callable(string):list<string> */
    private $migrate;

    /**
     * @param list<PanelServer> $servers WHMCS' IPTV OS servers
     * @param callable(PanelServer):Client|null $client
     * @param callable(string):list<string>|null $migrate the addon's migrations from a version, the versions that ran
     */
    public function __construct(
        private Lang $l,
        private Updates $updates,
        private Updater $updater,
        private array $servers,
        private string $link = self::ADDON_LINK,
        private int $adminId = 0,
        ?callable $client = null,
        ?callable $migrate = null,
    ) {
        $this->client = $client ?? static fn (PanelServer $s): Client => Client::forServer($s->params, Lang::forAdmin(), 60, 0);
        $this->migrate = $migrate ?? static fn (string $from): array => (new Migrations(\WHMCS\Database\Capsule::schema()))->upgrade($from);
    }

    /** The client for asking a panel (short, without retries: an admin page waits for it). */
    public static function pingClient(PanelServer $s): Client
    {
        return Client::forServer($s->params, Lang::forAdmin(), 10, 0);
    }

    /**
     * The version the module's files are now when this request swapped them
     * (an update or a roll-back), null = Module::VERSION: this request still
     * has the classes of before loaded, so the constant is the old one.
     */
    public ?string $installed = null;

    /**
     * The top of the addon's pages: the update banner, or with ?update=run
     * (POST), done or rollback (POST) that step's result, status (the
     * sidebar's Updates) the banner or that this is the newest version.
     *
     * @param array<string,mixed> $request $_REQUEST
     */
    public function handle(string $method, array $request): string
    {
        $this->updates->refresh($this->servers, self::pingClient(...));
        $step = Value::str($request['update'] ?? null);
        $post = strtoupper($method) === 'POST';
        if ($step === 'run' && $post) {
            return Whmcs::tokenOk($request['token'] ?? null) ? $this->run() : $this->alert('danger', $this->l->t('update.failed', ['reason' => $this->l->t('update.token')]));
        }
        if ($step === 'rollback' && $post) {
            return Whmcs::tokenOk($request['token'] ?? null) ? $this->rollback() : $this->alert('danger', $this->l->t('update.rollback_failed', ['reason' => $this->l->t('update.token')]));
        }
        if ($step === 'done') {
            $done = $this->done($post, $request);
            if ($done !== '') {
                return $done;
            }
        }
        if ($step === 'status') {
            // the sidebar's Updates: the notice, else whether this is the newest version
            $banner = $this->banner();
            return '<h2>' . self::h($this->l->t('mgr.side_updates')) . '</h2>' . ($banner !== '' ? $banner : self::widget($this->l, $this->updates, $this->link));
        }
        return $this->banner();
    }

    /** The banner: a newer version, what is new, and Update or the steps by hand. "" when there is none. */
    public function banner(): string
    {
        $a = $this->updates->available();
        if ($a === null) {
            return '';
        }
        $l = $this->l;
        $r = $a->release;
        $out = '<div class="alert alert-' . ($a->panelFirst() ? 'warning' : 'info') . ' iptvos-update">'
            . '<p><strong>' . self::h($l->t('update.available', ['new' => $r->version, 'have' => Module::VERSION])) . '</strong></p>'
            . $this->notes($r);
        $blockers = $this->updater->blockers($a, Whmcs::isFullAdmin($this->adminId));
        if ($blockers === []) {
            $out .= '<form method="post" action="' . self::h($this->link . '&update=run') . '" style="margin-top:10px">'
                . '<input type="hidden" name="token" value="' . self::h(Whmcs::token()) . '">'
                . '<button type="submit" class="btn btn-primary btn-sm" onclick="return confirm(' . self::h((string) json_encode($l->t('update.confirm', ['new' => $r->version]))) . ')">'
                . '<i class="fas fa-download"></i> ' . self::h($l->t('update.now', ['new' => $r->version])) . '</button> '
                . '<span class="text-muted">' . self::h($l->t('update.now_hint')) . '</span></form>';
        } elseif ($a->panelFirst()) {
            $out .= '<p>' . self::h($blockers[0]->text($l)) . '</p>';
        } else {
            $out .= '<p style="margin-top:10px">' . self::h($l->t('update.why_manual')) . '</p><ul>';
            foreach ($blockers as $b) {
                $out .= '<li>' . self::h($b->text($l)) . '</li>';
            }
            $out .= '</ul>' . $this->manual($r);
        }
        return $out . '</div>';
    }

    /** The steps by hand. */
    public function manual(ModuleRelease $r): string
    {
        $l = $this->l;
        $out = '<p><strong>' . self::h($l->t('update.manual_title')) . '</strong></p><ol>';
        foreach (['update.step_download', 'update.step_check', 'update.step_backup', 'update.step_unpack', 'update.step_finish'] as $k) {
            $out .= '<li>' . self::h($l->t($k, ['file' => $r->file, 'sha256' => $r->sha256])) . '</li>';
        }
        return $out . '</ol>';
    }

    /**
     * The status table's row of the backup: the version in it and Roll back,
     * while the installed version is the one it was updated to; null otherwise.
     *
     * @return array{string,string}|null label, HTML
     */
    public function backupRow(): ?array
    {
        $b = $this->updater->backup();
        if ($b === null || $b['to'] !== Module::VERSION) {
            return null;
        }
        $at = $b['at'] > 0 ? gmdate('Y-m-d H:i', $b['at']) . ' UTC' : '?';
        return [$this->l->t('update.backup'), self::h($this->l->t('update.backup_of', ['version' => $b['from'], 'at' => $at])) . ' ' . $this->rollbackForm($b['from'])];
    }

    /** The widget's text: a newer version, up to date, or not asked yet. */
    public static function widget(Lang $l, Updates $u, string $link = self::ADDON_LINK): string
    {
        $a = $u->available();
        if ($a !== null) {
            return '<div class="iptvos-widget-update"><p><strong>' . self::h($l->t('update.available', ['new' => $a->release->version, 'have' => Module::VERSION])) . '</strong></p>'
                . ($a->panelFirst() ? '<p>' . self::h($l->t('update.panel_first', ['new' => $a->release->version, 'need' => $a->release->minApiVersion, 'api' => $a->apiVersion])) . '</p>' : '')
                . '<p><a href="' . self::h($link) . '" class="btn btn-default btn-sm">' . self::h($l->t('update.whats_new')) . '</a></p></div>';
        }
        $error = $u->lastError();
        if ($error !== '') {
            return '<p class="text-muted">' . self::h($l->t('update.check_failed', ['error' => $error])) . '</p>';
        }
        return '<p class="text-muted">' . self::h($l->t($u->checked() ? 'update.up_to_date' : 'update.unchecked', ['have' => Module::VERSION])) . '</p>';
    }

    /** The service tab's note of a newer version (HTML); "" when there is none. */
    public static function note(Lang $l, Updates $u, int $serverId, string $link = self::ADDON_LINK): string
    {
        $a = $u->available(Module::VERSION, $serverId);
        if ($a === null) {
            return '';
        }
        $text = $a->panelFirst()
            ? $l->t('update.panel_first', ['new' => $a->release->version, 'need' => $a->release->minApiVersion, 'api' => $a->apiVersion])
            : $l->t('update.available', ['new' => $a->release->version, 'have' => Module::VERSION]);
        return '<span style="color:#c60">' . self::h($text) . '</span> <a href="' . self::h($link) . '">' . self::h($l->t('update.whats_new')) . '</a>';
    }

    /**
     * One e-mail to the admins (WHMCS' system e-mails) per new version.
     *
     * @return bool whether one was sent
     */
    public static function mailAdmins(Lang $l, Updates $u): bool
    {
        $a = $u->available();
        if ($a === null || Whmcs::setting(Updates::MAILED) === $a->release->version || !function_exists('localAPI')) {
            return false;
        }
        $r = $a->release;
        $notes = '';
        foreach ($r->changelog as $c) {
            $notes .= '<li>' . self::h($c) . '</li>';
        }
        $body = '<p>' . self::h($l->t('update.available', ['new' => $r->version, 'have' => Module::VERSION])) . '</p>'
            . ($notes !== '' ? '<p>' . self::h($l->t('update.whats_new')) . ':</p><ul>' . $notes . '</ul>' : '')
            . '<p>' . self::h($l->t('update.mail_where')) . '</p>';
        $res = Value::map(\localAPI('SendAdminEmail', [
            'customsubject' => $l->t('update.mail_subject', ['new' => $r->version]),
            'custommessage' => $body,
            'type' => 'system',
        ]));
        if (Value::str($res['result'] ?? null) !== 'success') {
            return false;
        }
        Whmcs::saveSetting(Updates::MAILED, $r->version);
        return true;
    }

    private function run(): string
    {
        $l = $this->l;
        $a = $this->updates->available();
        if ($a === null) {
            return $this->banner();
        }
        $blockers = $this->updater->blockers($a, Whmcs::isFullAdmin($this->adminId));
        if ($blockers !== []) {
            return $this->alert('danger', $l->t('update.failed', ['reason' => $blockers[0]->text($l)])) . $this->banner();
        }
        $server = null;
        foreach ($this->servers as $s) {
            if ($s->id === $a->serverId) {
                $server = $s;
            }
        }
        try {
            if ($server === null) {
                throw new UpdateError('update.no_panel');
            }
            try {
                $zip = ($this->client)($server)->downloadModule();
            } catch (ApiError $e) {
                throw new UpdateError('update.download_failed', ['error' => $e->forWhmcs()]);
            }
            $this->updater->install($a->release, $zip, $this->adminId);
        } catch (UpdateError $e) {
            Whmcs::logActivity('IPTV OS module: the update to ' . $a->release->version . ' did not run: ' . $e->text(Lang::get('en')));
            return $this->alert('danger', $e->key === 'update.stuck' ? $e->text($l) : $l->t('update.failed', ['reason' => $e->text($l)])) . $this->banner();
        }
        Whmcs::logActivity('IPTV OS module updated from ' . Module::VERSION . ' to ' . $a->release->version . ' (one-click, backup kept)');
        $this->installed = $a->release->version;
        // this request has the old classes loaded: the new code migrates on the next page (a POST with the token)
        return $this->alert('success', $l->t('update.files_replaced', ['new' => $a->release->version]))
            . $this->finishForm('iptvos-update-finish')
            . '<script>document.getElementById("iptvos-update-finish").submit();</script>';
    }

    /**
     * The result page, in the new version: the migrations (once, on the
     * finish form's POST with the token, by a Full Administrator), and Roll back.
     *
     * @param array<string,mixed> $request
     */
    private function done(bool $post, array $request): string
    {
        $b = $this->updater->backup();
        if ($b === null || $b['to'] !== Module::VERSION) {
            return '';
        }
        $l = $this->l;
        $out = '<div class="alert alert-success iptvos-update"><p><strong>' . self::h($l->t('update.done', ['from' => $b['from'], 'to' => $b['to']])) . '</strong></p>';
        if (!$b['migrated']) {
            $refused = match (true) {
                !$post => null,
                !Whmcs::tokenOk($request['token'] ?? null) => $l->t('update.token'),
                !Whmcs::isFullAdmin($this->adminId) => $l->t('update.need_full_admin'),
                default => '',
            };
            if ($refused === '') {
                try {
                    $ran = ($this->migrate)($b['from']);
                    $this->updater->markMigrated();
                    $out .= '<p>' . self::h($ran === [] ? $l->t('update.migrated_none') : $l->t('update.migrated', ['steps' => implode(', ', $ran)])) . '</p>';
                } catch (UpdateError $e) {
                    $out .= '<p class="text-danger">' . self::h($l->t('update.migrate_failed', ['error' => $e->text($l)])) . '</p>';
                } catch (\Throwable $e) {
                    $out .= '<p class="text-danger">' . self::h($l->t('update.migrate_failed', ['error' => $e->getMessage()])) . '</p>';
                }
            } else {
                $out .= ($refused !== null ? '<p class="text-danger">' . self::h($l->t('update.migrate_failed', ['error' => $refused])) . '</p>' : '')
                    . $this->finishForm('iptvos-update-finish');
            }
        }
        return $out . '<p>' . self::h($l->t('update.rollback_note')) . '</p>' . $this->rollbackForm($b['from']) . '</div>';
    }

    /** "Finish the update": the result page's POST, which migrates the tables. */
    private function finishForm(string $id): string
    {
        return '<form method="post" action="' . self::h($this->link . '&update=done') . '" id="' . self::h($id) . '">'
            . '<input type="hidden" name="token" value="' . self::h(Whmcs::token()) . '">'
            . '<button type="submit" class="btn btn-primary">' . self::h($this->l->t('update.finish')) . '</button></form>';
    }

    private function rollback(): string
    {
        $l = $this->l;
        if (!Whmcs::isFullAdmin($this->adminId)) {
            return $this->alert('danger', $l->t('update.rollback_failed', ['reason' => $l->t('update.need_full_admin')]));
        }
        $b = $this->updater->backup();
        if ($b === null || $b['to'] !== Module::VERSION) { // as the page: only the backup of the update to this version
            return $this->alert('danger', $l->t('update.rollback_failed', ['reason' => $l->t('update.no_backup')]));
        }
        try {
            $version = $this->updater->rollback();
        } catch (UpdateError $e) {
            return $this->alert('danger', $e->key === 'update.stuck' ? $e->text($l) : $l->t('update.rollback_failed', ['reason' => $e->text($l)]));
        }
        Whmcs::logActivity('IPTV OS module rolled back from ' . Module::VERSION . ' to ' . $version);
        $this->installed = $version;
        return $this->alert('success', $l->t('update.rolled_back', ['version' => $version]));
    }

    private function rollbackForm(string $from): string
    {
        $l = $this->l;
        return '<form method="post" action="' . self::h($this->link . '&update=rollback') . '" style="display:inline">'
            . '<input type="hidden" name="token" value="' . self::h(Whmcs::token()) . '">'
            . '<button type="submit" class="btn btn-default btn-sm" onclick="return confirm(' . self::h((string) json_encode($l->t('update.rollback_confirm', ['from' => $from]))) . ')">'
            . '<i class="fas fa-undo"></i> ' . self::h($l->t('update.rollback', ['from' => $from])) . '</button></form>';
    }

    private function notes(ModuleRelease $r): string
    {
        $l = $this->l;
        $items = '';
        foreach ($r->changelog as $c) {
            $items .= '<li>' . self::h($c) . '</li>';
        }
        return '<details><summary style="cursor:pointer">' . self::h($l->t('update.whats_new')) . '</summary>'
            . ($items !== '' ? '<ul style="margin-top:6px">' . $items . '</ul>' : '<p>' . self::h($l->t('update.no_notes')) . '</p>')
            . '</details>';
    }

    private function alert(string $kind, string $text): string
    {
        return '<div class="alert alert-' . $kind . ' iptvos-update">' . self::h($text) . '</div>';
    }

    private static function h(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    }
}
