<?php
// The addon's pages (Addons › IPTV OS Manager): Dashboard, Reconciliation,
// Import, Activity and Settings, and their actions. handle() takes the
// request and answers a Page – HTML, a redirect or a download – so it runs
// without WHMCS in the tests; iptvos_output sends it. WHMCS lets only the
// roles of the addon's Access Control onto the page; every POST also needs
// the CSRF token and the role the addon's settings give the action.

declare(strict_types=1);

namespace IptvOs\Whmcs;

/** What a request answers. */
final class Page
{
    public function __construct(
        public readonly string $html = '',
        public readonly string $redirect = '',
        /** @var array{name:string,type:string,body:string}|null */
        public readonly ?array $download = null,
    ) {
    }
}

/** Where later parts of the addon plug in: more tabs (the setup wizard). */
final class Slots
{
    /** @var array<string,array{label:string,icon:string,render:callable(Manager,array<string,mixed>):string,after:string}> page → tab */
    public static array $tabs = [];
}

final class Manager
{
    public const PAGES = ['dashboard', 'reconcile', 'import', 'activity', 'settings'];
    private const ICONS = ['dashboard' => 'tachometer-alt', 'reconcile' => 'balance-scale', 'import' => 'file-import', 'activity' => 'history', 'settings' => 'cog'];
    /** The manual's page on WHMCS (also the Apps & Integrations card's docs link, whmcs.json). */
    public const DOCS = 'https://docs.iptv-os.com/api-and-whmcs';
    /** WHMCS' addon list at IPTV OS Manager's row (Configure › Access Control). */
    public const ACCESS_CONTROL = 'configaddonmods.php#iptvos';

    public readonly Lang $l;
    private ManagerSettings $s;
    private int $role;
    /** @var callable(Panel):Client */
    private $client;

    /**
     * @param string $link WHMCS' modulelink ("addonmodules.php?module=iptvos")
     * @param callable(Panel):Client|null $client the tests' clients
     */
    public function __construct(
        public readonly string $link,
        private int $adminId,
        ?Lang $lang = null,
        ?callable $client = null,
        ?ManagerSettings $settings = null,
        /** The update notice (UpdatePage::handle), between the header and the tabs. */
        private string $banner = '',
    ) {
        $this->l = $lang ?? Lang::forAdmin();
        $this->s = $settings ?? ManagerSettings::load();
        $this->role = Roles::of($adminId);
        $this->client = $client ?? fn (Panel $p): Client => Panels::client($p, $this->l);
    }

    public function settings(): ManagerSettings
    {
        return $this->s;
    }

    public function may(string $what): bool
    {
        return Roles::may($this->s, $what, $this->role);
    }

    /**
     * @param array<string,mixed> $get
     * @param array<string,mixed> $post
     */
    public function handle(array $get, array $post, string $method = 'GET'): Page
    {
        $page = Value::str($get['page'] ?? null, 'dashboard');
        if (!in_array($page, self::PAGES, true) && !isset(Slots::$tabs[$page])) {
            $page = 'dashboard';
        }
        if (strtoupper($method) === 'POST') {
            if (!Csrf::valid($post)) {
                return $this->back($page, 'danger', $this->l->t('mgr.csrf'));
            }
            return $this->act($page, $get, $post);
        }
        if ($page === 'activity' && Value::str($get['export'] ?? null) === 'csv') {
            $names = [];
            foreach (Panels::all() as $p) {
                $names[$p->id] = $p->label();
            }
            return new Page(download: ['name' => 'iptvos-activity-' . Db::now()->format('Ymd-His') . '.csv', 'type' => 'text/csv; charset=utf-8', 'body' => (new ActivitySearch($get))->csv($names)]);
        }
        $body = match ($page) {
            'reconcile' => $this->reconcilePage($get),
            'import' => $this->importPage($get),
            'activity' => $this->activityPage($get),
            'settings' => $this->settingsPage(),
            'dashboard' => $this->dashboard($get),
            default => (Slots::$tabs[$page]['render'])($this, $get),
        };
        return new Page($this->chrome($page, $body));
    }

    // ---- actions ------------------------------------------------------------

    /**
     * @param array<string,mixed> $get
     * @param array<string,mixed> $post
     */
    private function act(string $page, array $get, array $post): Page
    {
        $l = $this->l;
        $do = Value::str($post['do'] ?? null);
        $id = 0;
        if (preg_match('/^(fix|review):(\d+)$/', $do, $m)) {
            [$do, $id] = [$m[1], (int) $m[2]];
        }
        $fixing = ['run', 'fix', 'fix_selected', 'review', 'review_selected', 'test', 'bulk', 'sso'];
        if (in_array($do, $fixing, true) && !$this->may('fix')) {
            return $this->back($page, 'danger', $l->t('mgr.no_right_fix'));
        }
        if (str_starts_with($do, 'import_') && !$this->may('import')) {
            return $this->back($page, 'danger', $l->t('mgr.no_right_import'));
        }
        switch ($do) {
            case 'run':
                $run = Reconciler::runAll($this->s, $this->client);
                $failed = array_filter(Value::maps(array_values(Value::map($run['panels'] ?? null))), static fn (array $r): bool => empty($r['ok']));
                return $failed !== []
                    ? $this->back($page, 'warning', $l->t('mgr.run_failed', ['errors' => implode('; ', array_map(static fn (array $r): string => Value::str($r['name'] ?? null) . ': ' . Value::str($r['error'] ?? null), $failed))]))
                    : $this->back($page, 'success', $l->t('mgr.run_done', ['n' => Value::int(Value::map($run['open'] ?? null)['all'] ?? null)]));
            case 'test':
                $p = Panels::find(Value::int($post['server'] ?? null));
                if ($p === null) {
                    return $this->back($page, 'danger', $l->t('mgr.no_panel'));
                }
                $h = Health::of($p, true, ($this->client)($p));
                return !empty($h['ok'])
                    ? $this->back($page, 'success', $l->t('mgr.test_ok', ['panel' => $p->label(), 'ms' => Value::int($h['latency_ms'] ?? null)]))
                    : $this->back($page, 'danger', $l->t('mgr.test_failed', ['panel' => $p->label(), 'error' => Value::str($h['error'] ?? null)]));
            case 'fix':
                return $this->fix([$id], $page, $get);
            case 'fix_selected':
                return $this->fix(array_map([Value::class, 'int'], is_array($post['ids'] ?? null) ? array_values($post['ids']) : []), $page, $get);
            case 'review':
            case 'review_selected':
                $ids = $do === 'review' ? [$id] : array_values(array_filter(array_map([Value::class, 'int'], is_array($post['ids'] ?? null) ? array_values($post['ids']) : []), static fn (int $i): bool => $i > 0));
                foreach ($ids as $id) {
                    Mismatches::review($id, $this->adminId);
                }
                return $this->back($page, 'success', $l->t('mgr.reviewed', ['n' => count($ids)]), $get);
            case 'bulk':
                return $this->bulk($post);
            case 'sso':
                return $this->sso(Value::int($post['service'] ?? null));
            case 'import_scan':
                return $this->importScan($post);
            case 'import_run':
                return $this->importRun(Value::str($post['batch'] ?? null));
            case 'import_discard':
                ManagerSettings::setState('import_batch', '');
                return $this->back('import', 'info', $l->t('mgr.import_discarded'));
            case 'settings':
                if ($this->role !== Roles::FULL_ADMIN) {
                    return $this->back('settings', 'danger', $l->t('mgr.no_right_settings'));
                }
                $bad = $this->s->update($post);
                return $bad === []
                    ? $this->back('settings', 'success', $l->t('mgr.settings_saved'))
                    : $this->back('settings', 'warning', $l->t('mgr.settings_bad', ['fields' => implode(', ', array_map(fn (string $f): string => $l->t('mgr.set_' . $f), $bad))]));
        }
        return $this->back($page, 'danger', $l->t('mgr.unknown_action'));
    }

    /**
     * @param list<int> $ids
     * @param array<string,mixed> $get
     */
    private function fix(array $ids, string $page, array $get): Page
    {
        $l = $this->l;
        $rows = array_values(array_filter(array_map([Mismatches::class, 'find'], array_values(array_filter($ids, static fn (int $i): bool => $i > 0)))));
        if ($rows === []) {
            return $this->back($page, 'warning', $l->t('mgr.fix_nothing'), $get);
        }
        $fixes = array_unique(array_map(static fn (array $r): string => Value::str($r['fix'] ?? null), $rows));
        if (count($fixes) > 1) {
            return $this->back($page, 'warning', $l->t('mgr.fix_mixed'), $get);
        }
        if (reset($fixes) === 'import') {
            return new Page(redirect: Html::link($this->link, ['page' => 'import']));
        }
        $fixer = new Fixer(new DbActivityLog(), $this->adminId, $l);
        $ok = 0;
        $errors = [];
        foreach ($rows as $r) {
            $p = Panels::find(Value::int($r['server_id'] ?? null));
            if ($p === null) {
                $errors[] = $l->t('mgr.no_panel');
                continue;
            }
            $res = $fixer->apply($r, $p, ($this->client)($p));
            if ($res === 'success') {
                Mismatches::resolve(Value::int($r['id'] ?? null));
                $ok++;
            } else {
                $errors[] = '#' . Value::int($r['service_id'] ?? null) . ': ' . $res;
            }
        }
        return $errors === []
            ? $this->back($page, 'success', $l->t('mgr.fixed', ['n' => $ok]), $get)
            : $this->back($page, 'danger', $l->t('mgr.fix_failed', ['n' => $ok, 'errors' => implode('; ', array_slice($errors, 0, 5))]), $get);
    }

    /** @param array<string,mixed> $post */
    private function bulk(array $post): Page
    {
        $l = $this->l;
        $action = Value::str($post['action'] ?? null);
        $ids = array_values(array_filter(array_map([Value::class, 'int'], is_array($post['services'] ?? null) ? array_values($post['services']) : []), static fn (int $i): bool => $i > 0));
        if (!in_array($action, Bulk::ACTIONS, true) || $ids === []) {
            return $this->back('reconcile', 'warning', $l->t('mgr.bulk_nothing'));
        }
        $res = (new Bulk(new DbActivityLog(), $this->adminId))->run($action, Services::load(0, array_slice($ids, 0, 200)));
        $failed = array_filter($res, static fn (string $r): bool => $r !== 'success');
        $msg = $l->t('mgr.bulk_done', ['action' => $l->t('mgr.bulk_' . $action), 'ok' => count($res) - count($failed), 'n' => count($res)]);
        if ($failed !== []) {
            $msg .= ' ' . implode('; ', array_slice(array_map(static fn (int $id, string $e): string => '#' . $id . ': ' . $e, array_keys($failed), $failed), 0, 5));
        }
        return $this->back('reconcile', $failed === [] ? 'success' : 'warning', $msg);
    }

    /** "Open in panel": a one-time sign-in link to the service's line. */
    private function sso(int $serviceId): Page
    {
        $l = $this->l;
        $s = Services::load(0, [$serviceId])[0] ?? null;
        $p = $s !== null ? Panels::find($s->serverId) : null;
        if ($s === null || $p === null) {
            return $this->back('dashboard', 'danger', $l->t('mgr.sso_no_service'));
        }
        $c = ($this->client)($p);
        try {
            $line = $s->lineId;
            if ($line <= 0) {
                $line = Value::int($c->findLineByRef((string) $s->id)['id'] ?? null);
            }
            if ($line <= 0) {
                return $this->back('reconcile', 'danger', $l->t('mgr.sso_no_line', ['service' => $s->id]));
            }
            $link = $c->sso($line);
        } catch (ApiError $e) {
            return $this->back('reconcile', 'danger', $l->t('mgr.sso_failed', ['service' => $s->id, 'error' => $e->errorCode === 'scope_missing' ? $l->t('mgr.st_sso_scope') : $e->forWhmcs()]));
        }
        (new DbActivityLog())->record(new Activity('sso', $s->id, true, '', '', '', $p->id, $this->adminId));
        return new Page(redirect: $link['url']);
    }

    /** @param array<string,mixed> $post */
    private function importScan(array $post): Page
    {
        $p = Panels::find(Value::int($post['server'] ?? null));
        if ($p === null) {
            return $this->back('import', 'danger', $this->l->t('mgr.no_panel'));
        }
        try {
            $batch = Importer::scan($p, ($this->client)($p), Importer::options($post));
        } catch (ApiError $e) {
            return $this->back('import', 'danger', $e->forWhmcs());
        }
        $n = Importer::counts($batch);
        return $this->back('import', 'info', $this->l->t('mgr.import_planned', ['planned' => $n['planned'], 'skipped' => $n['skipped']]));
    }

    private function importRun(string $batch): Page
    {
        $rows = Importer::batch($batch);
        if ($rows === [] || $batch !== Value::str(ManagerSettings::state('import_batch'))) {
            return $this->back('import', 'warning', $this->l->t('mgr.import_no_batch'));
        }
        $p = Panels::find(Value::int($rows[0]['server_id'] ?? null));
        if ($p === null) {
            return $this->back('import', 'danger', $this->l->t('mgr.no_panel'));
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        // during the wait for the panel's rate limit (a click on Continue too) nothing is sent
        Importer::next($batch, $p, ($this->client)($p), new DbActivityLog(), $this->adminId);
        $n = Importer::counts($batch);
        if ($n['planned'] > 0) {
            // the next chunk: the page sends itself again
            return new Page($this->chrome('import', $this->continueImport($batch, $n)));
        }
        return $this->back('import', $n['failed'] > 0 ? 'warning' : 'success', $this->l->t('mgr.import_done', ['done' => $n['done'], 'failed' => $n['failed'], 'skipped' => $n['skipped']]));
    }

    /** @param array<string,mixed> $get */
    private function back(string $page, string $tone, string $text, array $get = []): Page
    {
        $q = ['page' => $page];
        foreach (['kind', 'reviewed'] as $k) {
            if (Value::str($get[$k] ?? null) !== '') {
                $q[$k] = Value::str($get[$k]);
            }
        }
        return $this->flashTo(Html::link($this->link, $q), $tone, $text);
    }

    private function flashTo(string $url, string $tone, string $text): Page
    {
        if (!isset($_SESSION)) {
            $_SESSION = [];
        }
        $_SESSION['iptvos_flash'] = [$tone, $text];
        return new Page(redirect: $url);
    }

    private function flash(): string
    {
        $f = isset($_SESSION) ? $_SESSION['iptvos_flash'] ?? null : null;
        unset($_SESSION['iptvos_flash']);
        if (!is_array($f) || count($f) !== 2) {
            return '';
        }
        $tone = in_array($f[0], ['success', 'info', 'warning', 'danger'], true) ? $f[0] : 'info';
        return '<div class="alert alert-' . $tone . '" role="status">' . Html::e(Value::str($f[1])) . '</div>';
    }

    // ---- the frame --------------------------------------------------------------

    private function chrome(string $page, string $body): string
    {
        $l = $this->l;
        $panels = count(Panels::all());
        $open = Mismatches::counts()['all'];
        $mark = '<svg class="iptvos-header__mark" viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="8" fill="#0b1220"/><rect x="8" y="9" width="3.6" height="14" rx="1.2" fill="#fff"/><path d="M14.4 10.3c0-1 1.1-1.6 1.9-1.1l8.3 5.7c.8.5.8 1.7 0 2.2l-8.3 5.7c-.8.5-1.9-.1-1.9-1.1z" fill="#fff"/></svg>';
        $out = '<link rel="stylesheet" href="../modules/addons/iptvos/assets/iptvos-admin.css?v=' . Html::e(Module::VERSION) . '">'
            . '<div class="iptvos-admin"><div class="iptvos-header">' . $mark . '<div><h1 class="iptvos-header__title">' . Html::e($l->t('addon.name')) . '</h1>'
            . '<div class="iptvos-header__version">' . Html::e($l->t($panels === 1 ? 'mgr.header_version_one' : 'mgr.header_version', ['version' => Module::VERSION, 'n' => $panels])) . '</div></div>'
            . '<div class="iptvos-header__aside"><a class="btn btn-default btn-sm" href="' . Html::e(Html::link($this->link, ['page' => 'setup'])) . '"><i class="fas fa-magic"></i> ' . Html::e($l->t('setup.open')) . '</a>'
            . '<a class="btn btn-default btn-sm" href="https://docs.iptv-os.com/" target="_blank" rel="noopener noreferrer"><i class="fas fa-book"></i> ' . Html::e($l->t('mgr.docs')) . '</a></div></div>';
        $out .= $this->banner;
        $tabs = [];
        foreach (self::PAGES as $p) {
            $tabs[$p] = [$l->t('mgr.tab_' . $p), self::ICONS[$p]];
            foreach (Slots::$tabs as $key => $t) {
                if ($t['after'] === $p) {
                    $tabs[$key] = [$t['label'], $t['icon']];
                }
            }
        }
        $out .= '<ul class="nav nav-tabs">';
        foreach ($tabs as $key => [$label, $icon]) {
            $badge = $key === 'reconcile' && $open > 0 ? ' <span class="badge">' . $open . '</span>' : '';
            $out .= '<li' . ($key === $page ? ' class="active"' : '') . '><a href="' . Html::e(Html::link($this->link, ['page' => $key])) . '"><i class="fas fa-' . Html::e($icon) . '"></i>' . Html::e($label) . $badge . '</a></li>';
        }
        return $out . '</ul>' . $this->flash() . $body . '</div>';
    }

    /**
     * The addon's links in WHMCS' sidebar (iptvos_sidebar): the pages, the
     * setup (Full Administrator) and the updates, Import for the roles that
     * may import. $current: a page, "setup" or "updates".
     */
    public function sidebar(string $current): string
    {
        $l = $this->l;
        $open = Mismatches::counts()['all'];
        $links = [];
        foreach (self::PAGES as $p) {
            if ($p !== 'import' || $this->may('import')) {
                $links[$p] = [$l->t('mgr.tab_' . $p), self::ICONS[$p], Html::link($this->link, ['page' => $p])];
            }
        }
        if ($this->role === Roles::FULL_ADMIN) {
            $links['setup'] = [$l->t('setup.open'), 'magic', Html::link($this->link, ['page' => 'setup'])];
        }
        $links['updates'] = [$l->t('mgr.side_updates'), 'cloud-download-alt', Html::link($this->link, ['update' => 'status'])];
        $links['docs'] = [$l->t('mgr.docs'), 'book', self::DOCS];
        $out = '<div class="sidebar-header"><i class="fas fa-tv"></i> ' . Html::e($l->t('addon.name')) . '</div><ul class="menu iptvos-sidebar">';
        foreach ($links as $key => [$label, $icon, $href]) {
            $badge = $key === 'reconcile' && $open > 0 ? ' <span class="badge">' . $open . '</span>' : '';
            $external = $key === 'docs' ? ' target="_blank" rel="noopener noreferrer"' : '';
            // the page's own CSS is not on every addon page (an update's step): bold inline
            $out .= '<li' . ($key === $current ? ' class="active"' : '') . '><a href="' . Html::e($href) . '"' . $external . ($key === $current ? ' style="font-weight:700"' : '') . '><i class="fas fa-fw fa-' . $icon . '"></i> ' . Html::e($label) . $badge . '</a></li>';
        }
        return $out . '</ul>';
    }

    private function form(string $do, string $inner, string $page = '', string $class = ''): string
    {
        $action = Html::link($this->link, $page !== '' ? ['page' => $page] : []);
        return '<form method="post" action="' . Html::e($action) . '"' . ($class !== '' ? ' class="' . $class . '"' : '') . '>' . Csrf::fields()
            . ($do !== '' ? '<input type="hidden" name="do" value="' . Html::e($do) . '">' : '') . $inner . '</form>';
    }

    // ---- dashboard --------------------------------------------------------------

    /** @param array<string,mixed> $get */
    private function dashboard(array $get): string
    {
        $l = $this->l;
        $panels = Panels::all();
        $health = [];
        foreach ($panels as $p) {
            $health[$p->id] = $p->disabled ? null : Health::of($p, false, ($this->client)($p));
        }
        $up = array_filter($health, static fn (?array $h): bool => $h !== null && !empty($h['ok']));
        $slowest = $up === [] ? 0 : max(array_map(static fn (array $h): int => Value::int($h['latency_ms'] ?? null), $up));
        $lowest = null;
        foreach ($panels as $p) {
            $h = $health[$p->id];
            if ($h !== null && ($h['credits'] ?? null) !== null && ($lowest === null || Credits::of($h['credits']) < $lowest[1])) {
                $lowest = [$p, Credits::of($h['credits']), $h];
            }
        }
        $counts = Mismatches::counts();
        $last = Value::map(ManagerSettings::state('last_run'));
        $services = Services::load();
        $active = count(array_filter($services, static fn (ServiceRow $s): bool => $s->status === 'Active'));
        $suspended = count(array_filter($services, static fn (ServiceRow $s): bool => $s->status === 'Suspended'));
        $kpi = static fn (string $tone, string $label, string $value, string $hint): string => '<div class="iptvos-kpi' . ($tone !== '' ? ' iptvos-kpi--' . $tone : '') . '"><div class="iptvos-kpi__label">'
            . Html::e($label) . '</div><div class="iptvos-kpi__value">' . Html::e($value) . '</div><div class="iptvos-kpi__hint">' . Html::e($hint) . '</div></div>';
        $live = count(array_filter($health, static fn (?array $h): bool => $h !== null));
        $out = '<div class="iptvos-kpis">'
            . $kpi(count($up) < $live ? 'danger' : '', $l->t('mgr.kpi_reachable'), count($up) . ' / ' . $live, $up === [] ? '–' : $l->t('mgr.kpi_slowest', ['ms' => $slowest]))
            . $kpi($lowest !== null && Health::low($this->s, $lowest[2]) ? 'warn' : '', $l->t('mgr.kpi_lowest'), $lowest === null ? '–' : Credits::format($lowest[1]),
                $lowest === null ? $l->t('mgr.kpi_no_credits') : $lowest[0]->label() . (Health::threshold($this->s, $lowest[2]) > 0 ? ' · ' . $l->t('mgr.alert_below', ['n' => Credits::format(Health::threshold($this->s, $lowest[2]))]) : ''))
            . $kpi($counts['all'] > 0 ? 'danger' : '', $l->t('mgr.kpi_open'), (string) $counts['all'], isset($last['at']) ? $l->t('mgr.kpi_last_check', ['when' => Html::when(Value::str($last['at']))]) : $l->t('mgr.kpi_never'))
            . $kpi('', $l->t('mgr.kpi_active'), number_format($active), $l->t('mgr.kpi_suspended', ['n' => $suspended]))
            . '</div>';
        $inHash = array_map(static fn (Panel $p): string => $p->label(), array_values(array_filter($panels, static fn (Panel $p): bool => $p->keyInAccessHash)));
        if ($inHash !== []) {
            $out .= '<div class="alert alert-warning" role="status">' . Html::e($l->t('mgr.key_in_hash', ['servers' => implode(', ', $inHash)])) . '</div>';
        }
        $out .= $this->panelsTable($panels, $health);
        $out .= $this->reconcilePanel(Value::str($get['kind'] ?? null), false, 10);
        $out .= $this->recentActivity();
        return $out;
    }

    /**
     * @param list<Panel> $panels
     * @param array<int,array<string,mixed>|null> $health
     */
    private function panelsTable(array $panels, array $health): string
    {
        $l = $this->l;
        $out = '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title"><i class="fas fa-server iptvos-muted"></i> ' . Html::e($l->t('mgr.panels')) . '</h3>'
            . '<span class="iptvos-aside"><a class="btn btn-default btn-xs" href="configservers.php"><i class="fas fa-plus"></i> ' . Html::e($l->t('mgr.add_panel')) . '</a></span></div>';
        if ($panels === []) {
            return $out . '<div class="panel-body iptvos-empty">' . Html::e($l->t('mgr.no_panels')) . '</div></div>';
        }
        $out .= '<div class="table-responsive"><table class="table" style="margin:0"><thead><tr><th>' . Html::e($l->t('mgr.col_panel')) . '</th><th>' . Html::e($l->t('mgr.col_status')) . '</th><th class="iptvos-num">'
            . Html::e($l->t('mgr.col_latency')) . '</th><th>API</th><th>' . Html::e($l->t('mgr.col_key')) . '</th><th>' . Html::e($l->t('mgr.col_ips')) . '</th><th style="width:190px">'
            . Html::e($l->t('mgr.col_credits')) . '</th><th>' . Html::e($l->t('mgr.col_last_error')) . '</th><th></th></tr></thead><tbody>';
        foreach ($panels as $p) {
            $h = $health[$p->id] ?? null;
            $out .= '<tr><td><strong>' . Html::e($p->label()) . '</strong><span class="iptvos-sub">' . Html::e($p->host()) . ($h !== null && Value::str($h['account'] ?? null) !== '' ? ' · ' . Html::e(Value::str($h['account']) . ' · ' . Value::str($h['role'] ?? null)) : '') . '</span></td>';
            if ($h === null) {
                $out .= '<td colspan="7">' . Html::chip('neutral', $l->t('mgr.disabled')) . '</td>';
            } elseif (empty($h['ok'])) {
                $out .= '<td>' . Html::chip('danger', $l->t('mgr.unreachable')) . '</td><td class="iptvos-num">' . Value::int($h['latency_ms'] ?? null) . ' ms</td><td colspan="5">'
                    . Html::chip('danger', Value::str($h['error_code'] ?? null), true) . '<span class="iptvos-sub">' . Html::e(Value::str($h['error'] ?? null)) . '</span></td>';
            } else {
                $api = Value::int($h['api_version'] ?? null);
                $out .= '<td>' . Html::chip('ok', $l->t('mgr.reachable')) . '</td><td class="iptvos-num">' . Value::int($h['latency_ms'] ?? null) . ' ms</td>'
                    . '<td>v' . $api . ($api < Module::MIN_API_VERSION ? ' ' . Html::chip('danger', $l->t('mgr.api_old'), true) : '') . '</td><td>' . $this->keyChip($h) . '</td><td>' . $this->ipsCell($h) . '</td>'
                    . '<td>' . $this->creditsCell($h) . '</td><td>' . $this->lastError($p) . '</td>';
            }
            $out .= '<td class="text-right">' . ($this->may('fix') ? $this->form('test', '<input type="hidden" name="server" value="' . $p->id . '"><button class="btn btn-default btn-xs">' . Html::e($l->t('mgr.test')) . '</button>') : '') . '</td></tr>';
        }
        return $out . '</tbody></table></div></div>';
    }

    /** @param array<string,mixed> $h */
    private function keyChip(array $h): string
    {
        $l = $this->l;
        $missing = Value::strings($h['missing_scopes'] ?? null);
        $extra = Value::strings($h['extra_scopes'] ?? null);
        if ($missing !== []) {
            return Html::chip('danger', $l->t('mgr.scopes_missing', ['scopes' => implode(', ', $missing)]), true);
        }
        if ($extra !== []) {
            return Html::chip('warn', $l->t(count($extra) === 1 ? 'mgr.scopes_extra_one' : 'mgr.scopes_extra', ['n' => count($extra)]), true, $l->t('mgr.scopes_extra_title', ['scopes' => implode(', ', $extra)]));
        }
        return Html::chip('ok', $l->t('mgr.scopes_ok'), true);
    }

    /** @param array<string,mixed> $h */
    private function ipsCell(array $h): string
    {
        $ips = Value::strings($h['allowed_ips'] ?? null);
        if ($ips === []) {
            return Html::chip('warn', $this->l->t('mgr.ips_any'), true, $this->l->t('mgr.ips_any_title', ['ip' => Value::str($h['client_ip'] ?? null)]));
        }
        return '<span class="iptvos-mono">' . Html::e(implode(', ', array_slice($ips, 0, 3)) . (count($ips) > 3 ? ' …' : '')) . '</span>';
    }

    /** @param array<string,mixed> $h */
    private function creditsCell(array $h): string
    {
        if (($h['credits'] ?? null) === null) {
            return '<span class="iptvos-muted">' . Html::e($this->l->t('mgr.no_credits')) . '</span>';
        }
        $c = Credits::of($h['credits']);
        $at = Health::threshold($this->s, $h);
        $low = Health::low($this->s, $h);
        $scale = max($c, $at * 5, 1.0);
        return '<span class="iptvos-num" style="display:block;text-align:left"><strong' . ($low ? ' style="color:#93400d"' : '') . '>' . Credits::format($c) . '</strong>'
            . ($at > 0 ? ' <span class="iptvos-muted">· ' . Html::e($this->l->t('mgr.alert_below', ['n' => Credits::format($at)])) . '</span>' : '') . '</span>'
            . '<div class="iptvos-meter' . ($low ? ' iptvos-meter--low' : '') . '" role="img" aria-label="' . Html::e($this->l->t($low ? 'mgr.credits_low' : 'mgr.credits_ok')) . '"><span style="width:' . min(100, (int) round(100 * $c / $scale)) . '%"></span>'
            . ($at > 0 ? '<i class="iptvos-meter__mark" style="left:' . min(100, (int) round(100 * $at / $scale)) . '%"></i>' : '') . '</div>';
    }

    private function lastError(Panel $p): string
    {
        $e = Health::lastErrors($p->id, 1)[0] ?? null;
        if ($e === null) {
            return '<span class="iptvos-muted">' . Html::e($this->l->t('mgr.no_errors')) . '</span>';
        }
        $code = Value::str($e['error_code'] ?? null);
        return Html::chip('danger', $code !== '' ? $code : $this->l->t('mgr.error'), true, Value::str($e['message'] ?? null))
            . '<span class="iptvos-sub">' . Html::e(Html::when(Value::str($e['created_at'] ?? null))) . (Value::int($e['service_id'] ?? null) > 0 ? ' · #' . Value::int($e['service_id']) : '') . '</span>';
    }

    private function recentActivity(): string
    {
        $l = $this->l;
        $rows = (new ActivitySearch())->page(1, 5);
        $out = '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title"><i class="fas fa-history iptvos-muted"></i> ' . Html::e($l->t('mgr.recent')) . '</h3><span class="iptvos-aside"><a href="'
            . Html::e(Html::link($this->link, ['page' => 'activity'])) . '">' . Html::e($l->t('mgr.all_activity')) . '</a> · <a href="' . Html::e(Html::link($this->link, ['page' => 'activity', 'export' => 'csv'])) . '"><i class="fas fa-file-csv"></i> CSV</a></span></div>';
        return $out . $this->activityTable($rows, true) . '</div>';
    }

    // ---- reconciliation -----------------------------------------------------------

    /** @param array<string,mixed> $get */
    private function reconcilePage(array $get): string
    {
        $l = $this->l;
        $out = '';
        $last = Value::map(ManagerSettings::state('last_run'));
        foreach (Value::map($last['panels'] ?? null) as $raw) {
            $r = Value::map($raw);
            if (empty($r['ok'])) {
                $out .= '<div class="alert alert-warning">' . Html::e($l->t('mgr.run_panel_failed', ['panel' => Value::str($r['name'] ?? null), 'error' => Value::str($r['error'] ?? null)])) . '</div>';
            }
        }
        $out .= $this->reconcilePanel(Value::str($get['kind'] ?? null), Value::bool($get['reviewed'] ?? null), 0);
        return $out . $this->servicesPanel($get);
    }

    private function reconcilePanel(string $kind, bool $reviewed, int $limit): string
    {
        $l = $this->l;
        if (!in_array($kind, Mismatch::KINDS, true)) {
            $kind = '';
        }
        $counts = Mismatches::counts();
        $rows = Mismatches::list($kind, $reviewed);
        $more = $limit > 0 && count($rows) > $limit;
        if ($limit > 0) {
            $rows = array_slice($rows, 0, $limit);
        }
        $last = Value::map(ManagerSettings::state('last_run'));
        $schedule = $this->s->get('schedule') === 'daily' ? $l->t('mgr.schedule_daily') : $l->t('mgr.schedule_off');
        $page = $limit > 0 ? 'dashboard' : 'reconcile';
        $head = '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title"><i class="fas fa-balance-scale iptvos-muted"></i> ' . Html::e($l->t('mgr.reconciliation')) . '</h3><span class="iptvos-aside">'
            . Html::e($schedule) . (isset($last['at']) ? ' · ' . Html::e($l->t('mgr.kpi_last_check', ['when' => Html::when(Value::str($last['at']))])) : '')
            . ($this->may('fix') ? ' ' . $this->form('run', '<button class="btn btn-default btn-xs"><i class="fas fa-sync-alt"></i> ' . Html::e($l->t('mgr.run_now')) . '</button>', $page, 'iptvos-inline') : '') . '</span></div>';
        $filters = '<div class="panel-body" style="padding-bottom:0"><div class="iptvos-filters" role="group" aria-label="' . Html::e($l->t('mgr.filter')) . '">';
        $filters .= '<a class="btn btn-' . ($kind === '' ? 'primary' : 'default') . ' btn-sm" href="' . Html::e(Html::link($this->link, ['page' => $page])) . '">' . Html::e($l->t('mgr.kind_all')) . ' <span class="badge">' . $counts['all'] . '</span></a>';
        foreach (Mismatch::KINDS as $k) {
            if (($counts[$k] ?? 0) > 0 || $k === $kind) {
                $filters .= '<a class="btn btn-' . ($k === $kind ? 'primary' : 'default') . ' btn-sm" href="' . Html::e(Html::link($this->link, ['page' => $page, 'kind' => $k])) . '">' . Html::e($l->t('mgr.kind_' . $k)) . ' <span class="badge">' . ($counts[$k] ?? 0) . '</span></a>';
            }
        }
        if ($limit === 0) {
            $filters .= '<a class="btn btn-link btn-sm" href="' . Html::e(Html::link($this->link, array_filter(['page' => 'reconcile', 'kind' => $kind, 'reviewed' => $reviewed ? '' : '1']))) . '">' . Html::e($l->t($reviewed ? 'mgr.hide_reviewed' : 'mgr.show_reviewed')) . '</a>';
        }
        if ($this->may('fix') && $rows !== []) {
            $filters .= '<span style="margin-left:auto"></span><button class="btn btn-default btn-sm" name="do" value="fix_selected" title="' . Html::e($l->t('mgr.fix_selected_hint')) . '"><i class="fas fa-magic"></i> ' . Html::e($l->t('mgr.fix_selected')) . '</button>'
                . '<button class="btn btn-default btn-sm" name="do" value="review_selected"><i class="fas fa-check"></i> ' . Html::e($l->t('mgr.review_selected')) . '</button>';
        }
        $filters .= '</div></div>';
        if ($rows === []) {
            return $head . $filters . '<div class="iptvos-empty"><i class="fas fa-check-circle" aria-hidden="true"></i>' . Html::e($l->t(isset($last['at']) ? 'mgr.all_in_sync' : 'mgr.not_run_yet')) . '</div></div>';
        }
        $table = '<div class="table-responsive"><table class="table table-hover" style="margin:0"><thead><tr><th style="width:32px"><span class="sr-only">' . Html::e($l->t('mgr.select')) . '</span></th><th>'
            . Html::e($l->t('mgr.col_problem')) . '</th><th>' . Html::e($l->t('mgr.col_service')) . '</th><th>' . Html::e($l->t('mgr.col_line')) . '</th><th>' . Html::e($l->t('mgr.col_difference')) . '</th><th class="text-right">' . Html::e($l->t('mgr.col_fix')) . '</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $table .= $this->mismatchRow($r);
        }
        $table .= '</tbody></table></div>';
        if ($more) {
            $table .= '<div class="panel-footer"><a href="' . Html::e(Html::link($this->link, ['page' => 'reconcile'])) . '">' . Html::e($l->t('mgr.all_mismatches', ['n' => $counts['all']])) . '</a></div>';
        }
        // the per-row buttons and the checkboxes post one form (no nested forms)
        $form = $this->may('fix') ? $this->form('', $filters . $table, $page) : $filters . $table;
        return $head . $form . '</div>';
    }

    /** @param array<string,mixed> $r */
    private function mismatchRow(array $r): string
    {
        $l = $this->l;
        $d = Value::map($r['detail'] ?? null);
        $kind = Value::str($r['kind'] ?? null);
        $fix = Value::str($r['fix'] ?? null);
        $sid = Value::int($r['service_id'] ?? null);
        $tone = match ($kind) {
            'no_line', 'charge' => 'danger',
            'no_service', 'status', 'link' => 'warn',
            default => 'info',
        };
        $reviewed = ($r['reviewed_at'] ?? null) !== null;
        $panel = Panels::find(Value::int($r['server_id'] ?? null));
        $service = $sid > 0
            ? '<a href="clientsservices.php?id=' . $sid . '">' . Html::e(Value::str($d['service'] ?? null, '#' . $sid)) . '</a><span class="iptvos-sub">' . Html::e(Value::str($d['product'] ?? null)) . '</span>'
            : '<span class="iptvos-muted">—</span>';
        $lineId = Value::int($r['line_id'] ?? null);
        $line = $lineId > 0 ? Html::e($l->t('mgr.line_n', ['id' => $lineId])) . (Value::str($d['username'] ?? null) !== '' ? ' · <span class="iptvos-mono">' . Html::e(Value::str($d['username'])) . '</span>' : '')
            . '<span class="iptvos-sub">' . Html::e($panel?->label() ?? '') . '</span>' : '<span class="iptvos-muted">—</span>';
        $out = '<tr' . ($reviewed ? ' class="iptvos-muted"' : '') . '><td>' . ($this->may('fix') ? '<input type="checkbox" name="ids[]" value="' . Value::int($r['id'] ?? null) . '" aria-label="' . Html::e($l->t('mgr.select_row')) . '">' : '') . '</td>'
            . '<td>' . Html::chip($tone, $l->t('mgr.kind_' . $kind)) . ($reviewed ? ' ' . Html::chip('neutral', $l->t('mgr.reviewed_mark'), true) : '') . '</td><td>' . $service . '</td><td>' . $line . '</td><td>' . $this->difference($kind, $d) . '</td><td class="text-right" style="white-space:nowrap">';
        if ($this->may('fix')) {
            if ($fix !== '') {
                $confirm = in_array($fix, Mismatch::CONFIRM, true) ? ' onclick="return confirm(' . Html::e((string) json_encode($l->t('mgr.confirm_' . $fix, ['service' => $sid, 'line' => $lineId]))) . ')"' : '';
                $out .= '<button class="btn btn-default btn-xs" name="do" value="fix:' . Value::int($r['id'] ?? null) . '"' . $confirm . '>'
                    . '<i class="fas fa-' . self::fixIcon($fix) . '"></i> ' . Html::e($l->t('mgr.fix_' . $fix) . (in_array($fix, Mismatch::CONFIRM, true) ? '…' : '')) . '</button> ';
            }
            if (!$reviewed) {
                $out .= '<button class="btn btn-link btn-xs" name="do" value="review:' . Value::int($r['id'] ?? null) . '">' . Html::e($l->t('mgr.mark_reviewed')) . '</button>';
            }
        }
        return $out . '</td></tr>';
    }

    private static function fixIcon(string $fix): string
    {
        return ['relink' => 'link', 'sync' => 'sync-alt', 'create' => 'plus', 'import' => 'file-import', 'suspend' => 'pause', 'unsuspend' => 'play', 'renew' => 'redo', 'change_package' => 'exchange-alt'][$fix] ?? 'wrench';
    }

    /** @param array<string,mixed> $d */
    private function difference(string $kind, array $d): string
    {
        $l = $this->l;
        $side = static fn (string $label): string => '<span class="iptvos-diff__side">' . Html::e($label) . '</span>';
        $diff = static fn (string $a, string $av, string $b, string $bv): string => '<span class="iptvos-diff">' . $side($a) . ' ' . Html::e($av) . ' <i class="fas fa-arrow-right" aria-hidden="true"></i> ' . $side($b) . ' ' . Html::e($bv) . '</span>';
        return match ($kind) {
            'status' => $diff('WHMCS', Value::str($d['whmcs'] ?? null), $l->t('mgr.side_panel'), $l->t('status.' . Value::str($d['panel'] ?? null))),
            'expiry' => $diff($l->t('mgr.side_due'), Value::str($d['due'] ?? null), $l->t('mgr.side_expires'), Value::str($d['expires'] ?? null)),
            'package' => $diff($l->t('mgr.side_product'), $l->t('mgr.package_n', ['id' => Value::int($d['want'] ?? null)]), $l->t('mgr.side_panel'), Value::str($d['have_name'] ?? null, $l->t('mgr.package_n', ['id' => Value::int($d['have'] ?? null)]))),
            'charge' => Html::e($l->t('mgr.charge_text', [
                'order' => Value::int($d['order'] ?? null), 'status' => Value::str($d['order_status'] ?? null), 'amount' => number_format(Value::int($d['amount'] ?? null) / 100, 2),
                'currency' => Value::str($d['currency'] ?? null), 'date' => Value::str($d['at'] ?? null), 'method' => Value::str($d['method'] ?? null),
            ])),
            'no_service' => Html::e($l->t('mgr.why_' . Value::str($d['why'] ?? null, 'missing'), ['ref' => Value::str($d['ref'] ?? null)])),
            default => Html::e($l->t('mgr.why_' . Value::str($d['why'] ?? null, 'never'), ['ref' => Value::str($d['ref'] ?? null), 'saved' => Value::int($d['saved'] ?? null), 'line' => Value::int($d['line'] ?? null)])),
        };
    }

    /** @param array<string,mixed> $get */
    private function servicesPanel(array $get): string
    {
        $l = $this->l;
        $search = Value::str($get['q'] ?? null);
        $page = max(1, Value::int($get['p'] ?? null, 1));
        $size = 50;
        $total = Services::count($search);
        $rows = Services::load(0, [], $search, $size, ($page - 1) * $size);
        $names = [];
        foreach (Panels::all() as $p) {
            $names[$p->id] = $p->label();
        }
        $out = '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title"><i class="fas fa-list iptvos-muted"></i> ' . Html::e($l->t('mgr.services')) . '</h3><span class="iptvos-aside">'
            . '<form method="get" action="addonmodules.php" class="iptvos-inline"><input type="hidden" name="module" value="iptvos"><input type="hidden" name="page" value="reconcile">'
            . '<input class="form-control input-sm" name="q" value="' . Html::e($search) . '" placeholder="' . Html::e($l->t('mgr.services_search')) . '" aria-label="' . Html::e($l->t('mgr.services_search')) . '"></form></span></div>';
        if ($rows === []) {
            return $out . '<div class="iptvos-empty">' . Html::e($l->t('mgr.no_services')) . '</div></div>';
        }
        $table = '<div class="table-responsive"><table class="table table-condensed" style="margin:0"><thead><tr><th style="width:32px"></th><th>' . Html::e($l->t('mgr.col_service')) . '</th><th>' . Html::e($l->t('mgr.col_username'))
            . '</th><th>' . Html::e($l->t('mgr.col_status')) . '</th><th>' . Html::e($l->t('mgr.col_line')) . '</th><th>' . Html::e($l->t('mgr.col_due')) . '</th><th>' . Html::e($l->t('mgr.col_panel')) . '</th></tr></thead><tbody>';
        foreach ($rows as $s) {
            $table .= '<tr><td>' . ($this->may('fix') ? '<input type="checkbox" name="services[]" value="' . $s->id . '" aria-label="' . Html::e($l->t('mgr.select_row')) . '">' : '') . '</td><td><a href="clientsservices.php?id=' . $s->id . '">' . Html::e($s->label()) . '</a><span class="iptvos-sub">' . Html::e($s->product) . '</span></td>'
                . '<td class="iptvos-mono">' . Html::e($s->username) . '</td><td>' . Html::e($s->status) . '</td><td>' . ($s->lineId > 0 ? (string) $s->lineId : '<span class="iptvos-muted">—</span>') . '</td><td>' . Html::e($s->due) . '</td><td>' . Html::e($names[$s->serverId] ?? '') . '</td></tr>';
        }
        $table .= '</tbody></table></div>';
        $pages = (int) ceil($total / $size);
        $foot = '<div class="panel-footer" style="display:flex;gap:8px;align-items:center">';
        if ($this->may('fix')) {
            $foot .= '<label class="sr-only" for="iptvos-bulk">' . Html::e($l->t('mgr.bulk')) . '</label><select id="iptvos-bulk" name="action" class="form-control input-sm" style="width:auto">';
            foreach (Bulk::ACTIONS as $a) {
                $foot .= '<option value="' . $a . '">' . Html::e($l->t('mgr.bulk_' . $a)) . '</option>';
            }
            $foot .= '</select><button class="btn btn-default btn-sm" onclick="return confirm(' . Html::e((string) json_encode($l->t('mgr.bulk_confirm'))) . ')">' . Html::e($l->t('mgr.bulk_apply')) . '</button>';
        }
        $foot .= '<span style="margin-left:auto" class="iptvos-muted">' . Html::e($l->t('mgr.page_of', ['page' => $page, 'pages' => max(1, $pages), 'n' => $total])) . '</span>';
        if ($page > 1) {
            $foot .= '<a class="btn btn-default btn-xs" href="' . Html::e(Html::link($this->link, array_filter(['page' => 'reconcile', 'q' => $search, 'p' => (string) ($page - 1)]))) . '">‹</a>';
        }
        if ($page < $pages) {
            $foot .= '<a class="btn btn-default btn-xs" href="' . Html::e(Html::link($this->link, array_filter(['page' => 'reconcile', 'q' => $search, 'p' => (string) ($page + 1)]))) . '">›</a>';
        }
        $foot .= '</div>';
        return $out . ($this->may('fix') ? $this->form('bulk', $table . $foot, 'reconcile') : $table . $foot) . '</div>';
    }

    // ---- import -------------------------------------------------------------------

    /** @param array<string,mixed> $get */
    private function importPage(array $get): string
    {
        $l = $this->l;
        if (!$this->may('import')) {
            return '<div class="alert alert-info">' . Html::e($l->t('mgr.no_right_import')) . '</div>';
        }
        $panels = array_values(array_filter(Panels::all(), static fn (Panel $p): bool => !$p->disabled));
        $products = Importer::products();
        $out = '<div class="row"><div class="col-md-5"><div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">' . Html::e($l->t('mgr.import_title')) . '</h3></div><div class="panel-body">'
            . '<p>' . Html::e($l->t('mgr.import_intro')) . '</p>';
        if ($panels === []) {
            return $out . '<p class="iptvos-muted">' . Html::e($l->t('mgr.no_panels')) . '</p></div></div></div></div>';
        }
        $sel = '<div class="form-group"><label for="iptvos-ip">' . Html::e($l->t('mgr.col_panel')) . '</label><select id="iptvos-ip" name="server" class="form-control">';
        foreach ($panels as $p) {
            $sel .= '<option value="' . $p->id . '">' . Html::e($p->label()) . '</option>';
        }
        $sel .= '</select></div>';
        $prod = '<div class="form-group"><label for="iptvos-np">' . Html::e($l->t('mgr.import_no_product')) . '</label><select id="iptvos-np" name="no_product" class="form-control"><option value="0">' . Html::e($l->t('mgr.import_skip')) . '</option>';
        foreach ($products as $p) {
            $prod .= '<option value="' . Value::int($p['id'] ?? null) . '">' . Html::e(Value::str($p['name'] ?? null)) . '</option>';
        }
        $prod .= '</select></div>';
        $inner = $sel . '<div class="checkbox"><label><input type="checkbox" name="new_clients" value="1" checked> ' . Html::e($l->t('mgr.import_new_clients')) . '</label></div>'
            . '<div class="checkbox"><label><input type="checkbox" name="foreign_refs" value="1"> ' . Html::e($l->t('mgr.import_foreign_refs')) . '</label><span class="help-block">' . Html::e($l->t('mgr.import_foreign_refs_help')) . '</span></div>'
            . '<div class="form-group"><label for="iptvos-ne">' . Html::e($l->t('mgr.import_no_email')) . '</label><input id="iptvos-ne" name="no_email_client" type="number" min="0" class="form-control" placeholder="' . Html::e($l->t('mgr.import_client_id')) . '"><span class="help-block">' . Html::e($l->t('mgr.import_no_email_help')) . '</span></div>'
            . $prod . '<button class="btn btn-primary"><i class="fas fa-search"></i> ' . Html::e($l->t('mgr.import_scan')) . '</button>';
        $out .= $this->form('import_scan', $inner, 'import') . '<p class="iptvos-muted" style="margin:12px 0 0">' . Html::e($l->t('mgr.import_server_sync')) . '</p></div></div></div>';
        $batch = Value::str(ManagerSettings::state('import_batch'));
        $rows = Importer::batch($batch);
        $out .= '<div class="col-md-7">';
        if ($rows === []) {
            $out .= '<div class="panel panel-default"><div class="iptvos-empty"><i class="fas fa-file-import" aria-hidden="true" style="color:inherit"></i>' . Html::e($l->t('mgr.import_none')) . '</div></div>';
        } else {
            $out .= $this->batchPanel($batch, $rows);
        }
        return $out . '</div></div>';
    }

    /** @param list<array<string,mixed>> $rows */
    private function batchPanel(string $batch, array $rows): string
    {
        $l = $this->l;
        $n = Importer::counts($batch);
        $p = Panels::find(Value::int($rows[0]['server_id'] ?? null));
        $out = '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">' . Html::e($l->t('mgr.import_plan', ['panel' => $p?->label() ?? '?'])) . '</h3><span class="iptvos-aside">'
            . Html::e($l->t('mgr.import_counts', ['planned' => $n['planned'], 'skipped' => $n['skipped'], 'done' => $n['done'], 'failed' => $n['failed']])) . '</span></div>';
        $out .= '<div class="table-responsive" style="max-height:480px;overflow:auto"><table class="table table-condensed" style="margin:0"><thead><tr><th>' . Html::e($l->t('mgr.col_line')) . '</th><th>' . Html::e($l->t('mgr.col_client'))
            . '</th><th>' . Html::e($l->t('mgr.col_product')) . '</th><th>' . Html::e($l->t('mgr.col_expires')) . '</th><th>' . Html::e($l->t('mgr.col_result')) . '</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $plan = Value::map($r['plan'] ?? null);
            $state = Value::str($r['state'] ?? null);
            $tone = ['planned' => 'info', 'skipped' => 'neutral', 'done' => 'ok', 'failed' => 'danger'][$state] ?? 'neutral';
            $note = Value::str($plan['note'] ?? null);
            $client = !empty($plan['new_client']) ? $l->t('mgr.import_client_new', ['email' => Value::str($plan['email'] ?? null)])
                : (Value::int($plan['client_id'] ?? null) > 0 ? '#' . Value::int($plan['client_id']) . ' ' . Value::str($plan['client'] ?? null) : '—');
            $result = Html::chip($tone, $l->t('mgr.import_state_' . $state)) . ($state === 'skipped' && $note !== '' ? '<span class="iptvos-sub">' . Html::e($l->t('mgr.import_note_' . $note)) . '</span>' : '')
                . ($state === 'failed' ? '<span class="iptvos-sub">' . Html::e(Value::str($r['message'] ?? null)) . '</span>' : '')
                . ($state === 'done' && Value::int($r['service_id'] ?? null) > 0 ? '<span class="iptvos-sub"><a href="clientsservices.php?id=' . Value::int($r['service_id']) . '">#' . Value::int($r['service_id']) . '</a></span>' : '');
            $out .= '<tr><td>' . Value::int($plan['line_id'] ?? null) . ' · <span class="iptvos-mono">' . Html::e(Value::str($plan['username'] ?? null)) . '</span><span class="iptvos-sub">' . Html::e(Value::str($plan['package_name'] ?? null)) . '</span>'
                . (Value::str($plan['ref'] ?? null) !== '' ? '<span class="iptvos-sub">' . Html::e($l->t('mgr.import_ref', ['ref' => Value::str($plan['ref'])])) . '</span>' : '') . '</td>'
                . '<td>' . Html::e($client) . '</td><td>' . Html::e(Value::str($plan['product'] ?? null, '—')) . (Value::str($plan['cycle'] ?? null) !== '' ? '<span class="iptvos-sub">' . Html::e(Value::str($plan['cycle'])) . '</span>' : '') . '</td>'
                . '<td>' . Html::e(Value::str($plan['expires'] ?? null, '—')) . '</td><td>' . $result . '</td></tr>';
        }
        $out .= '</tbody></table></div><div class="panel-footer" style="display:flex;gap:8px">';
        if ($n['planned'] > 0) {
            $out .= $this->form('import_run', '<input type="hidden" name="batch" value="' . Html::e($batch) . '"><button class="btn btn-primary" onclick="return confirm(' . Html::e((string) json_encode($l->t('mgr.import_confirm', ['n' => $n['planned']]))) . ')"><i class="fas fa-file-import"></i> '
                . Html::e($l->t('mgr.import_run', ['n' => $n['planned']])) . '</button>', 'import');
        }
        $out .= $this->form('import_discard', '<button class="btn btn-default">' . Html::e($l->t('mgr.import_discard')) . '</button>', 'import');
        return $out . '</div></div>';
    }

    /** @param array<string,int> $n */
    private function continueImport(string $batch, array $n): string
    {
        $l = $this->l;
        $total = max(1, $n['planned'] + $n['done'] + $n['failed']);
        $pct = (int) round(100 * ($n['done'] + $n['failed']) / $total);
        $wait = Importer::waitSeconds();
        return '<div class="panel panel-default"><div class="panel-body"><p><strong>' . Html::e($l->t('mgr.import_progress', ['done' => $n['done'] + $n['failed'], 'n' => $total])) . '</strong></p>'
            . ($wait > 0 ? '<p class="iptvos-muted" role="status">' . Html::e($l->t('mgr.import_waiting', ['s' => $wait])) . '</p>' : '')
            . '<div class="iptvos-meter" style="height:10px" role="progressbar" aria-valuenow="' . $pct . '" aria-valuemin="0" aria-valuemax="100"><span style="width:' . $pct . '%"></span></div>'
            . $this->form('import_run', '<input type="hidden" name="batch" value="' . Html::e($batch) . '"><p style="margin-top:12px"><button class="btn btn-default" id="iptvos-continue">' . Html::e($l->t('mgr.import_continue')) . '</button> <span class="iptvos-muted">' . Html::e($l->t('mgr.import_keep_open')) . '</span></p>', 'import')
            . '<script>setTimeout(function(){var b=document.getElementById("iptvos-continue");if(b){b.disabled=true;b.form.submit();}},' . ($wait > 0 ? $wait * 1000 + 500 : 300) . ');</script></div></div>';
    }

    // ---- activity -----------------------------------------------------------------

    /** @param array<string,mixed> $get */
    private function activityPage(array $get): string
    {
        $l = $this->l;
        $search = new ActivitySearch($get);
        $f = $search->filters();
        $page = max(1, Value::int($get['p'] ?? null, 1));
        $total = $search->total();
        $panels = Panels::all();
        $opt = static fn (string $value, string $label, string $cur): string => '<option value="' . Html::e($value) . '"' . ($value === $cur ? ' selected' : '') . '>' . Html::e($label) . '</option>';
        $form = '<form method="get" action="addonmodules.php" class="iptvos-filters" style="align-items:flex-end"><input type="hidden" name="module" value="iptvos"><input type="hidden" name="page" value="activity">'
            . '<div><label class="iptvos-sub" for="iptvos-aq">' . Html::e($l->t('mgr.act_q')) . '</label><input id="iptvos-aq" class="form-control input-sm" name="q" value="' . Html::e($f['q'] ?? '') . '" placeholder="' . Html::e($l->t('mgr.act_q_hint')) . '"></div>'
            . '<div><label class="iptvos-sub" for="iptvos-aa">' . Html::e($l->t('mgr.act_action')) . '</label><select id="iptvos-aa" class="form-control input-sm" name="action">' . $opt('', $l->t('mgr.any'), $f['action'] ?? '');
        foreach (ActivitySearch::ACTIONS as $a) {
            $form .= $opt($a, $a, $f['action'] ?? '');
        }
        $form .= '</select></div><div><label class="iptvos-sub" for="iptvos-ar">' . Html::e($l->t('mgr.col_result')) . '</label><select id="iptvos-ar" class="form-control input-sm" name="result">' . $opt('', $l->t('mgr.any'), $f['result'] ?? '')
            . $opt('success', $l->t('mgr.ok'), $f['result'] ?? '') . $opt('error', $l->t('mgr.error'), $f['result'] ?? '') . '</select></div>'
            . '<div><label class="iptvos-sub" for="iptvos-as">' . Html::e($l->t('mgr.col_panel')) . '</label><select id="iptvos-as" class="form-control input-sm" name="server">' . $opt('', $l->t('mgr.any'), $f['server'] ?? '');
        foreach ($panels as $p) {
            $form .= $opt((string) $p->id, $p->label(), $f['server'] ?? '');
        }
        $form .= '</select></div><div><label class="iptvos-sub" for="iptvos-af">' . Html::e($l->t('mgr.act_from')) . '</label><input id="iptvos-af" type="date" class="form-control input-sm" name="from" value="' . Html::e($f['from'] ?? '') . '"></div>'
            . '<div><label class="iptvos-sub" for="iptvos-at">' . Html::e($l->t('mgr.act_to')) . '</label><input id="iptvos-at" type="date" class="form-control input-sm" name="to" value="' . Html::e($f['to'] ?? '') . '"></div>'
            . '<div><button class="btn btn-default btn-sm">' . Html::e($l->t('mgr.act_search')) . '</button> <a class="btn btn-default btn-sm" href="' . Html::e(Html::link($this->link, ['page' => 'activity', 'export' => 'csv'] + $f)) . '"><i class="fas fa-file-csv"></i> CSV</a></div></form>';
        $out = '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title"><i class="fas fa-history iptvos-muted"></i> ' . Html::e($l->t('mgr.tab_activity')) . '</h3><span class="iptvos-aside">' . Html::e($l->t('mgr.act_total', ['n' => $total])) . '</span></div>'
            . '<div class="panel-body" style="padding-bottom:0">' . $form . '</div>' . $this->activityTable($search->page($page), false);
        $pages = (int) ceil($total / ActivitySearch::PAGE);
        if ($pages > 1) {
            $out .= '<div class="panel-footer" style="display:flex;gap:8px;align-items:center"><span class="iptvos-muted">' . Html::e($l->t('mgr.page_of', ['page' => $page, 'pages' => $pages, 'n' => $total])) . '</span>';
            if ($page > 1) {
                $out .= '<a class="btn btn-default btn-xs" href="' . Html::e(Html::link($this->link, ['page' => 'activity', 'p' => $page - 1] + $f)) . '">‹</a>';
            }
            if ($page < $pages) {
                $out .= '<a class="btn btn-default btn-xs" href="' . Html::e(Html::link($this->link, ['page' => 'activity', 'p' => $page + 1] + $f)) . '">›</a>';
            }
            $out .= '</div>';
        }
        return $out . '</div>';
    }

    /** @param list<array<string,mixed>> $rows */
    private function activityTable(array $rows, bool $short): string
    {
        $l = $this->l;
        if ($rows === []) {
            return '<div class="iptvos-empty">' . Html::e($l->t('mgr.no_activity')) . '</div>';
        }
        $names = [];
        foreach (Panels::all() as $p) {
            $names[$p->id] = $p->label();
        }
        $out = '<div class="table-responsive"><table class="table table-condensed" style="margin:0"><thead><tr><th>' . Html::e($l->t('mgr.col_when')) . '</th><th>' . Html::e($l->t('mgr.act_action')) . '</th><th>' . Html::e($l->t('mgr.col_service'))
            . '</th><th>' . Html::e($l->t('mgr.col_panel')) . '</th><th>' . Html::e($l->t('mgr.col_result')) . '</th><th>' . Html::e($l->t('mgr.col_idem')) . '</th>' . ($short ? '' : '<th class="iptvos-num">ms</th>') . '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $ok = Value::str($r['result'] ?? null) === 'success';
            $code = Value::str($r['error_code'] ?? null);
            $sid = Value::int($r['service_id'] ?? null);
            $msg = Value::str($r['message'] ?? null);
            $out .= '<tr><td style="white-space:nowrap">' . Html::e(Html::when(Value::str($r['created_at'] ?? null))) . '</td><td>' . Html::e(Value::str($r['action'] ?? null)) . '</td>'
                . '<td>' . ($sid > 0 ? '<a href="clientsservices.php?id=' . $sid . '">#' . $sid . '</a>' : '<span class="iptvos-muted">—</span>') . '</td><td>' . Html::e($names[Value::int($r['server_id'] ?? null)] ?? '') . '</td>'
                . '<td>' . ($ok ? Html::chip('ok', $l->t('mgr.ok')) : Html::chip('danger', $code !== '' ? $code : $l->t('mgr.error'), false, $msg)) . (!$ok && !$short && $msg !== '' ? '<span class="iptvos-sub">' . Html::e(mb_substr($msg, 0, 200)) . '</span>' : '') . '</td>'
                . '<td class="iptvos-mono">' . Html::e(Value::str($r['idempotency_key'] ?? null)) . '</td>' . ($short ? '' : '<td class="iptvos-num">' . Value::int($r['duration_ms'] ?? null) . '</td>') . '</tr>';
        }
        return $out . '</tbody></table></div>';
    }

    // ---- settings -----------------------------------------------------------------

    private function settingsPage(): string
    {
        $l = $this->l;
        $s = $this->s;
        $full = $this->role === Roles::FULL_ADMIN;
        $dis = $full ? '' : ' disabled';
        $select = static function (string $name, array $options, string $cur) use ($l, $dis): string {
            $out = '<div class="form-group"><label for="iptvos-s-' . $name . '">' . Html::e($l->t('mgr.set_' . $name)) . '</label><select id="iptvos-s-' . $name . '" name="' . $name . '" class="form-control"' . $dis . '>';
            foreach ($options as $v => $label) {
                $out .= '<option value="' . Html::e((string) $v) . '"' . ((string) $v === $cur ? ' selected' : '') . '>' . Html::e(Value::str($label)) . '</option>';
            }
            return $out . '</select><span class="help-block">' . Html::e($l->t('mgr.set_' . $name . '_help')) . '</span></div>';
        };
        $number = static fn (string $name, int $max, string $step = '1') => '<div class="form-group"><label for="iptvos-s-' . $name . '">' . Html::e($l->t('mgr.set_' . $name)) . '</label><input id="iptvos-s-' . $name . '" name="' . $name . '" type="number" min="0" max="' . $max . '" step="' . $step . '" class="form-control" value="'
            . Html::e($s->get($name)) . '"' . $dis . '><span class="help-block">' . Html::e($l->t('mgr.set_' . $name . '_help')) . '</span></div>';
        $roles = Roles::all();
        $roleBoxes = static function (string $name) use ($roles, $s, $l, $dis): string {
            $have = $s->roles($name);
            $out = '<fieldset class="form-group"><legend style="font-size:inherit;font-weight:700;border:0;margin-bottom:4px">' . Html::e($l->t('mgr.set_' . $name)) . '</legend>';
            foreach ($roles as $id => $label) {
                $fixed = $id === Roles::FULL_ADMIN;
                $out .= '<div class="checkbox"><label><input type="checkbox" name="' . $name . '[]" value="' . $id . '"' . ($fixed || in_array($id, $have, true) ? ' checked' : '') . ($fixed ? ' disabled' : $dis) . '> ' . Html::e($label) . '</label></div>';
            }
            return $out . '<span class="help-block">' . Html::e($l->t('mgr.set_roles_help')) . '</span></fieldset>';
        };
        $see = array_values(array_filter($roles, static fn (int $id): bool => Roles::canSee($id), ARRAY_FILTER_USE_KEY));
        $langs = ['' => $l->t('mgr.lang_client')];
        foreach (Lang::CODES as $c) {
            $langs[$c] = $l->t('mgr.lang_' . $c);
        }
        $left = '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">' . Html::e($l->t('mgr.set_products')) . '</h3></div><div class="panel-body">'
            . $select('username_style', ['whmcs' => $l->t('opt.username_whmcs'), 'random' => $l->t('opt.username_random'), 'email' => $l->t('opt.username_email')], $s->get('username_style'))
            . $select('line_kind', ['line' => $l->t('opt.kind_line'), 'mag' => $l->t('opt.kind_mag')], $s->get('line_kind'))
            . $number('package_cache', 1440) . $select('client_language', $langs, $s->get('client_language')) . '</div></div>'
            . '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">' . Html::e($l->t('mgr.set_alerts')) . '</h3></div><div class="panel-body">'
            . $number('credit_alert', 10000000, '0.1')
            . $select('alert_to', ['system' => $l->t('mgr.alert_system'), 'account' => $l->t('mgr.alert_account'), 'support' => $l->t('mgr.alert_support'), 'none' => $l->t('mgr.alert_none')], $s->get('alert_to'))
            . $select('schedule', ['daily' => $l->t('mgr.schedule_daily'), 'off' => $l->t('mgr.schedule_off')], $s->get('schedule'))
            . $number('expiry_tolerance', 60) . '</div></div>';
        $right = '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">' . Html::e($l->t('mgr.set_roles')) . '</h3></div><div class="panel-body">'
            . '<p><strong>' . Html::e($l->t('mgr.set_roles_see')) . '</strong><br>' . Html::e($see === [] ? '–' : implode(', ', $see)) . '<span class="help-block">' . Html::e($l->t('mgr.set_roles_see_help'))
            . ($full ? ' <a href="' . self::ACCESS_CONTROL . '"><i class="fas fa-user-lock"></i> ' . Html::e($l->t('mgr.access_control')) . '</a>' : '') . '</span></p>'
            . $roleBoxes('roles_fix') . $roleBoxes('roles_import') . '</div></div>';
        $body = '<div class="row"><div class="col-md-6">' . $left . '</div><div class="col-md-6">' . $right . '</div></div>'
            . ($full ? '<button class="btn btn-primary"><i class="fas fa-save"></i> ' . Html::e($l->t('mgr.save')) . '</button>' : '<p class="iptvos-muted">' . Html::e($l->t('mgr.no_right_settings')) . '</p>');
        return $full ? $this->form('settings', $body, 'settings') : $body;
    }
}
