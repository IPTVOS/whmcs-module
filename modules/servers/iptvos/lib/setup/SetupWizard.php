<?php
// The setup wizard of IPTV OS Manager (Addons › IPTV OS Manager › Setup):
// Connect, Server, Products, E-mails, Billing, Checklist. handle() takes the
// request and answers a SetupPage – HTML or a redirect – so it runs without
// WHMCS in the tests. Every step shows what it will create, update or keep
// before it does it; every action looks first and updates instead of adding,
// so the wizard can run again at any time (another panel = another run).
// Changes need a POST with the CSRF token from a Full Administrator.

declare(strict_types=1);

namespace IptvOs\Whmcs;

/** What a request answers: HTML, or a redirect after a POST. */
final class SetupPage
{
    public function __construct(public readonly string $html = '', public readonly string $redirect = '')
    {
    }
}

final class SetupWizard
{
    public const STEPS = ['connect', 'server', 'products', 'emails', 'billing', 'checklist'];
    /** The scopes the module needs, the ones a step uses, the ones it never uses. */
    public const NEEDED = ['lines:read', 'lines:write', 'packages:read', 'credits:read'];
    public const OPTIONAL = ['storefront:write', 'panel:login'];
    public const EXTRA = ['account:read', 'account:admin'];
    private const SESSION = 'iptvos_setup';
    private const FLASH = 'iptvos_setup_flash';
    private const CSRF = 'iptvos_csrf';
    private const FULL_ADMIN = 1;
    private const DOCS = 'https://docs.iptv-os.com/';
    /** A package's duration → the billing cycle it is sold in (days, ± a few). */
    private const CYCLE_DAYS = ['monthly' => [28, 31], 'quarterly' => [88, 92], 'semiannually' => [178, 184], 'annually' => [360, 366]];

    public readonly Lang $l;
    /** @var callable(string,string):Client */
    private $client;

    /**
     * @param string $link WHMCS' modulelink ("addonmodules.php?module=iptvos")
     * @param (callable(string,string):Client)|null $client base, key → client (the tests)
     */
    public function __construct(public readonly string $link, private int $adminId, ?Lang $lang = null, ?callable $client = null)
    {
        $this->l = $lang ?? Lang::forAdmin();
        $this->client = $client ?? fn (string $base, string $key): Client => self::defaultClient($base, $key, $this->l);
    }

    public static function defaultClient(string $base, string $key, Lang $l): Client
    {
        $log = static function (string $action, string $request, string $response, array $secrets): void {
            // the request and answer are masked already; WHMCS masks the rest too
            $replace = [];
            foreach ($secrets as $secret) {
                if (is_string($secret) && strlen($secret) >= 4) {
                    $replace[] = $secret;
                }
            }
            \logModuleCall('iptvos', 'setup-' . $action, $request, $response, '', $replace);
        };
        return new Client($base, $key, Module::$transport ?? new CurlTransport(), $log, timeout: 20, lang: $l);
    }

    /** Whether the wizard should open by itself: no IPTV OS server in WHMCS yet and never finished. */
    public static function needed(): bool
    {
        try {
            return SetupWhmcs::servers() === [] && empty(SetupWhmcs::state()['server_id']);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param array<string,mixed> $get
     * @param array<string,mixed> $post
     */
    public function handle(array $get, array $post, string $method = 'GET'): SetupPage
    {
        $step = Value::str($get['step'] ?? null, 'connect');
        if (!in_array($step, self::STEPS, true)) {
            $step = 'connect';
        }
        if (strtoupper($method) === 'POST') {
            if (!$this->csrfValid($post)) {
                return $this->back($step, 'danger', $this->l->t('setup.csrf'));
            }
            if (!$this->fullAdmin()) {
                return $this->back($step, 'danger', $this->l->t('setup.no_right'));
            }
            try {
                return $this->act($step, $post);
            } catch (ApiError $e) {
                return $this->back($step, 'danger', $e->forWhmcs());
            } catch (\Throwable $e) {
                return $this->back($step, 'danger', $this->l->t('setup.failed', ['error' => $e->getMessage()]));
            }
        }
        $c = $this->connection();
        if ($step !== 'connect' && $c === null) {
            $step = 'connect';
        } elseif (in_array($step, ['products', 'emails', 'billing', 'checklist'], true) && $this->serverId() === 0) {
            $step = 'server';
        }
        try {
            $body = match ($step) {
                'server' => $this->serverStep(),
                'products' => $this->productsStep(),
                'emails' => $this->emailsStep(),
                'billing' => $this->billingStep(),
                'checklist' => $this->checklistStep(),
                default => $this->connectStep(),
            };
        } catch (ApiError $e) {
            $body = '<div class="alert alert-danger">' . $this->e($e->forWhmcs()) . '</div>' . $this->footer($step, '');
        }
        return new SetupPage($this->chrome($step, $body));
    }

    // ---- who may, and the token ---------------------------------------------------

    private function fullAdmin(): bool
    {
        try {
            return $this->adminId > 0 && Value::int(\WHMCS\Database\Capsule::table('tbladmins')->where('id', $this->adminId)->value('roleid')) === self::FULL_ADMIN;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The form's token: a random one per admin session (the same as the addon's other pages use). */
    public static function token(): string
    {
        if (!isset($_SESSION)) {
            $_SESSION = [];
        }
        $t = Value::str($_SESSION[self::CSRF] ?? null);
        if (strlen($t) !== 64) {
            $t = bin2hex(random_bytes(32));
            $_SESSION[self::CSRF] = $t;
        }
        return $t;
    }

    /** @param array<string,mixed> $post */
    private function csrfValid(array $post): bool
    {
        $want = isset($_SESSION) ? Value::str($_SESSION[self::CSRF] ?? null) : '';
        return strlen($want) === 64 && hash_equals($want, Value::str($post[self::CSRF] ?? null));
    }

    private function form(string $step, string $do, string $inner, string $attrs = ''): string
    {
        $out = '<form method="post" action="' . $this->e($this->url($step)) . '"' . $attrs . '>'
            . '<input type="hidden" name="' . self::CSRF . '" value="' . self::token() . '">'
            . '<input type="hidden" name="do" value="' . $this->e($do) . '">';
        if (function_exists('generate_token')) {
            $out .= '<input type="hidden" name="token" value="' . $this->e(\generate_token('plain')) . '">';
        }
        return $out . $inner . '</form>';
    }

    // ---- the connection: the session's (step 1) or the server's ---------------------

    /** @return array<string,mixed> */
    private function session(): array
    {
        return isset($_SESSION) ? Value::map($_SESSION[self::SESSION] ?? null) : [];
    }

    /** @param array<string,mixed> $values */
    private function setSession(array $values): void
    {
        if (!isset($_SESSION)) {
            $_SESSION = [];
        }
        $_SESSION[self::SESSION] = $values;
    }

    private function serverId(): int
    {
        $id = Value::int($this->session()['server_id'] ?? null, Value::int(SetupWhmcs::state()['server_id'] ?? null));
        return $id > 0 && SetupWhmcs::server($id) !== null ? $id : 0;
    }

    /**
     * The panel the wizard works with: the one just connected (address, the
     * key, the ping), else the server it set up.
     *
     * @return array{base:string,key:string,ping:array<string,mixed>,ms:int}|null
     */
    private function connection(): ?array
    {
        $s = $this->session();
        $base = Value::str($s['base'] ?? null);
        if ($base !== '' && Value::str($s['key'] ?? null) !== '') {
            return ['base' => $base, 'key' => SetupWhmcs::decrypt(Value::str($s['key'] ?? null)), 'ping' => Value::map($s['ping'] ?? null), 'ms' => Value::int($s['ms'] ?? null)];
        }
        $id = $this->serverId();
        $server = $id > 0 ? SetupWhmcs::server($id) : null;
        if ($server === null) {
            return null;
        }
        $key = SetupWhmcs::serverKey($id);
        return ['base' => $server['base'], 'key' => $key, 'ping' => [], 'ms' => 0];
    }

    private function api(): Client
    {
        $c = $this->connection();
        if ($c === null) {
            throw new ApiError('setup', $this->l->t('setup.connect_first'));
        }
        return ($this->client)($c['base'], $c['key']);
    }

    /**
     * Pings and keeps the answer in the session (the key encrypted).
     *
     * @return array<string,mixed> the ping
     */
    private function connect(string $base, string $key, int $serverId): array
    {
        $t = microtime(true);
        $ping = ($this->client)($base, $key)->ping();
        $this->setSession([
            'base' => $base,
            'key' => SetupWhmcs::encrypt($key),
            'ping' => $ping,
            'ms' => (int) round((microtime(true) - $t) * 1000),
            'server_id' => $serverId,
        ]);
        return $ping;
    }

    /**
     * What blocks the next step: an API that is too old, scopes the module
     * cannot work without. null = none.
     *
     * @param array<string,mixed> $ping
     */
    private function pingProblem(array $ping): ?string
    {
        $api = Value::int($ping['api_version'] ?? null);
        if ($api < Module::MIN_API_VERSION) {
            return $this->l->t('setup.api_old', ['api' => $api, 'need' => Module::MIN_API_VERSION]);
        }
        $missing = self::missingScopes(Value::strings($ping['scopes'] ?? null));
        return $missing === [] ? null : $this->l->t('setup.scopes_missing', ['scopes' => implode(', ', $missing)]);
    }

    /**
     * @param list<string> $scopes
     * @return list<string> what the module needs and the key lacks (account:admin covers none of them)
     */
    public static function missingScopes(array $scopes): array
    {
        return array_values(array_diff(['lines:read', 'lines:write', 'packages:read'], $scopes));
    }

    // ---- actions ---------------------------------------------------------------------

    /** @param array<string,mixed> $post */
    private function act(string $step, array $post): SetupPage
    {
        $l = $this->l;
        switch (Value::str($post['do'] ?? null)) {
            case 'connect':
                $url = trim(Value::str($post['url'] ?? null));
                $key = trim(Value::str($post['key'] ?? null));
                if ($url === '' || $key === '') {
                    return $this->back('connect', 'danger', $l->t('setup.connect_empty'));
                }
                $base = Client::baseUrl($url);
                if (!filter_var($base, FILTER_VALIDATE_URL)) {
                    return $this->back('connect', 'danger', $l->t('setup.bad_url'));
                }
                $server = SetupWhmcs::serverFor($base);
                $this->connect($base, $key, $server['id'] ?? 0);
                return $this->back('connect', 'success', $l->t('setup.connected', ['panel' => $base]));
            case 'use_server':
                $server = SetupWhmcs::server(Value::int($post['server'] ?? null));
                if ($server === null) {
                    return $this->back('connect', 'danger', $l->t('setup.no_server'));
                }
                $this->connect($server['base'], SetupWhmcs::serverKey($server['id']), $server['id']);
                return $this->back('connect', 'success', $l->t('setup.connected', ['panel' => $server['base']]));
            case 'recheck':
                $c = $this->connection();
                if ($c === null) {
                    return $this->back('connect', 'danger', $l->t('setup.connect_first'));
                }
                $this->connect($c['base'], $c['key'], $this->serverId());
                return $this->back('connect', 'success', $l->t('setup.checked'));
            case 'server':
                return $this->saveServer();
            case 'products':
                return $this->saveProducts($post);
            case 'emails':
                $id = SetupWhmcs::saveMail(WelcomeMail::texts());
                $n = SetupWhmcs::useMail($id, $this->productIds());
                SetupWhmcs::loadModuleHooks();
                SetupWhmcs::saveState(['mail' => $id, 'mail_skipped' => false]);
                return $this->back('billing', 'success', $l->t('setup.mail_done', ['n' => $n]));
            case 'skip_emails':
                SetupWhmcs::saveState(['mail_skipped' => true]);
                return $this->back('billing', 'info', $l->t('setup.mail_skipped'));
            case 'billing':
                return $this->saveBilling($post);
            case 'test':
                return $this->testOrder();
            case 'publish':
                $ids = $this->productIds();
                $n = SetupWhmcs::publish($ids);
                SetupWhmcs::saveState(['published' => true]);
                $this->activity($l->t('setup.log_published', ['n' => $n]));
                return $this->back('checklist', 'success', $l->t('setup.published', ['n' => $n]));
        }
        return $this->back($step, 'danger', $l->t('setup.unknown_action'));
    }

    private function saveServer(): SetupPage
    {
        $l = $this->l;
        $c = $this->connection();
        if ($c === null) {
            return $this->back('connect', 'danger', $l->t('setup.connect_first'));
        }
        $ping = $c['ping'] !== [] ? $c['ping'] : ($this->client)($c['base'], $c['key'])->ping();
        $problem = $this->pingProblem($ping);
        if ($problem !== null) {
            return $this->back('connect', 'danger', $problem);
        }
        $id = SetupWhmcs::saveServer($c['base'], $c['key']);
        $group = SetupWhmcs::saveGroup($id);
        SetupWhmcs::saveState(['server_id' => $id, 'group_id' => $group]);
        $this->setSession(['server_id' => $id] + $this->session());
        $this->activity($l->t('setup.log_server', ['panel' => $c['base'], 'id' => $id]));
        return $this->back('products', 'success', $l->t('setup.server_done', ['name' => SetupWhmcs::serverName($c['base'])]));
    }

    /** @param array<string,mixed> $post */
    private function saveProducts(array $post): SetupPage
    {
        $l = $this->l;
        $mode = Value::str($post['mode'] ?? null) === 'cycle' ? 'cycle' : 'package';
        $factor = self::number(Value::str($post['factor'] ?? null));
        if ($factor === null) {
            return $this->back('products', 'danger', $l->t('setup.bad_factor'));
        }
        $packages = [];
        foreach ($this->api()->packages() as $p) {
            if (!array_key_exists('enabled', $p) || Value::bool($p['enabled'])) {
                $packages[Value::int($p['id'] ?? null)] = $p;
            }
        }
        $sell = array_values(array_filter(array_map([Value::class, 'int'], is_array($post['sell'] ?? null) ? array_values($post['sell']) : []), static fn (int $id): bool => isset($packages[$id])));
        if ($sell === []) {
            return $this->back('products', 'danger', $l->t('setup.none_ticked'));
        }
        $names = Value::map($post['name'] ?? null);
        $kinds = Value::map($post['kind'] ?? null);
        $serverGroup = SetupWhmcs::saveGroup($this->serverId());
        $gid = SetupWhmcs::saveProductGroup();
        $existing = $this->existingProducts();
        $made = $updated = 0;
        $products = [];
        if ($mode === 'package') {
            foreach ($sell as $id) {
                $p = $packages[$id];
                $kind = Value::str($kinds[(string) $id] ?? null) === 'mag' ? 'mag' : 'line';
                $trial = Value::bool($p['is_trial'] ?? null);
                $options = ['package' => (string) $id, 'kind' => $kind, 'username_style' => 'whmcs', 'trial' => $trial ? 'on' : ''];
                $key = 'pkg:' . $id;
                if (isset($existing[$key])) {
                    SetupWhmcs::updateProduct($existing[$key], $serverGroup, $options);
                    $products[$key] = $existing[$key];
                    $updated++;
                    continue;
                }
                $name = trim(Value::str($names[(string) $id] ?? null));
                $products[$key] = SetupWhmcs::addProduct($gid, $serverGroup, $name !== '' ? mb_substr($name, 0, 200) : Value::str($p['name'] ?? null), $options, $this->prices($p, $factor));
                $made++;
            }
        } else {
            $cycles = Value::map($post['cycle'] ?? null);
            $map = [];
            foreach ($sell as $id) {
                $cycle = Value::str($cycles[(string) $id] ?? null);
                if (!in_array($cycle, SetupWhmcs::CYCLES, true) || Value::bool($packages[$id]['is_trial'] ?? null)) {
                    continue;
                }
                if (isset($map[$cycle])) {
                    return $this->back('products', 'danger', $l->t('setup.cycle_twice', ['cycle' => $l->t('setup.cycle_' . $cycle)]));
                }
                $map[$cycle] = $id;
            }
            if ($map === []) {
                return $this->back('products', 'danger', $l->t('setup.no_cycle'));
            }
            $options = ['kind' => Value::str($post['cycle_kind'] ?? null) === 'mag' ? 'mag' : 'line', 'username_style' => 'whmcs', 'trial' => ''];
            $prices = [];
            foreach (SetupWhmcs::CYCLES as $cycle) {
                $options['package_' . $cycle] = isset($map[$cycle]) ? (string) $map[$cycle] : '';
                if (isset($map[$cycle])) {
                    $options['package'] ??= (string) $map[$cycle];
                    $prices[$cycle] = Credits::price($packages[$map[$cycle]]['credits'] ?? null, $factor);
                }
            }
            if (isset($existing['cycle'])) {
                SetupWhmcs::updateProduct($existing['cycle'], $serverGroup, $options);
                $products['cycle'] = $existing['cycle'];
                $updated++;
            } else {
                $name = trim(Value::str($post['cycle_name'] ?? null));
                $products['cycle'] = SetupWhmcs::addProduct($gid, $serverGroup, $name !== '' ? mb_substr($name, 0, 200) : SetupWhmcs::PRODUCT_GROUP, $options, $prices);
                $made++;
            }
        }
        $fields = 0;
        foreach ($products as $key => $pid) {
            $fields += (int) SetupWhmcs::saveField($pid, WhmcsStore::LINE_ID);
            $kind = $mode === 'cycle' ? Value::str($post['cycle_kind'] ?? null) : Value::str($kinds[substr($key, 4)] ?? null);
            if ($kind === 'mag') {
                $fields += (int) SetupWhmcs::saveField($pid, SetupWhmcs::MAC);
            }
        }
        // the products are made through the API: WHMCS would load the module's hooks.php (the welcome e-mail's access details) only after an admin saved one
        SetupWhmcs::loadModuleHooks();
        // the wizard's products: the ones of this run and of earlier runs that still exist
        SetupWhmcs::saveState(['products' => $products + $this->stateProducts(), 'factor' => $factor, 'mode' => $mode, 'product_group' => $gid, 'published' => false]);
        $this->activity($l->t('setup.log_products', ['made' => $made, 'updated' => $updated]));
        return $this->back('emails', 'success', $l->t('setup.products_done', ['made' => $made, 'updated' => $updated, 'fields' => $fields]));
    }

    /**
     * The price of a package in its own billing cycle: credits × factor;
     * [] = free (a trial or no credits); "onetime" when its duration is no
     * cycle of WHMCS.
     *
     * @param array<string,mixed> $p
     * @return array<string,float>
     */
    private function prices(array $p, float $factor): array
    {
        $credits = Credits::of($p['credits'] ?? null);
        if ($credits <= 0 || Value::bool($p['is_trial'] ?? null)) {
            return [];
        }
        $cycle = self::cycleOf(Value::int($p['duration_days'] ?? null));
        return [$cycle ?? 'onetime' => Credits::price($credits, $factor)];
    }

    public static function cycleOf(int $days): ?string
    {
        foreach (self::CYCLE_DAYS as $cycle => [$lo, $hi]) {
            if ($days >= $lo && $days <= $hi) {
                return $cycle;
            }
        }
        return null;
    }

    /** "0,45" / "0.45" → 0.45; null when it is no number from 0 to 1000. */
    public static function number(string $v): ?float
    {
        $v = str_replace(',', '.', trim($v));
        if (!preg_match('/^\d{1,4}(\.\d{1,4})?$/', $v) || (float) $v > 1000) {
            return null;
        }
        return (float) $v;
    }

    /** @return array<string,int> the state's products that still exist */
    private function stateProducts(): array
    {
        $ids = array_column(SetupWhmcs::products(), 'id');
        $out = [];
        foreach (Value::map(SetupWhmcs::state()['products'] ?? null) as $key => $id) {
            if (in_array(Value::int($id), $ids, true)) {
                $out[$key] = Value::int($id);
            }
        }
        return $out;
    }

    /** @return list<int> */
    private function productIds(): array
    {
        return array_values(array_unique(array_values($this->stateProducts())));
    }

    /**
     * The products of earlier runs by key ("pkg:<id>", "cycle"): the state's,
     * else an IPTV OS product of the group "IPTV" that sells the package.
     *
     * @return array<string,int>
     */
    private function existingProducts(): array
    {
        $out = $this->stateProducts();
        $gid = SetupWhmcs::productGroupId();
        foreach (SetupWhmcs::products() as $p) {
            if ($gid <= 0 || $p['gid'] !== $gid || in_array($p['id'], $out, true)) {
                continue;
            }
            $o = $p['options'];
            $cycle = array_filter([$o['package_monthly'] ?? '', $o['package_quarterly'] ?? '', $o['package_semiannually'] ?? '', $o['package_annually'] ?? ''], static fn (string $v): bool => $v !== '');
            if ($cycle !== []) {
                $out['cycle'] ??= $p['id'];
            } elseif (ctype_digit($o['package'] ?? '')) {
                $out['pkg:' . (int) $o['package']] ??= $p['id'];
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $post */
    private function saveBilling(array $post): SetupPage
    {
        $l = $this->l;
        if (Value::str($post['billing'] ?? null) !== 'whmcs') {
            SetupWhmcs::saveState(['billing' => 'panel']);
            return $this->back('checklist', 'info', $l->t('setup.billing_panel_done'));
        }
        $plan = $this->storefrontPlan(Value::int($post['storefront'] ?? null), Value::str($post['panel_login'] ?? null) === 'off' ? 'off' : 'readonly');
        if ($plan['error'] !== '') {
            return $this->back('billing', 'danger', $plan['error']);
        }
        $body = $plan['body'];
        $key = 'whmcs-setup:storefront:' . hash('sha256', (string) json_encode($body));
        $front = $this->api()->setStorefront($body, $key);
        SetupWhmcs::saveState(['billing' => 'whmcs', 'storefront' => Value::int($front['id'] ?? null)]);
        $this->activity($l->t('setup.log_billing', ['storefront' => Value::str($front['name'] ?? null), 'n' => count($plan['links'])]));
        return $this->back('checklist', 'success', $l->t('setup.billing_whmcs_done', ['storefront' => Value::str($front['name'] ?? null), 'n' => count($plan['links'])]));
    }

    /**
     * What step 5 sends to the storefront for WHMCS: the order address of
     * every package the wizard's products sell (other packages keep theirs),
     * WHMCS' client area for renewals, the customers' sign-in.
     *
     * @return array{error:string,front:array<string,mixed>,fronts:list<array<string,mixed>>,links:array<int|string,string>,body:array<string,mixed>}
     */
    private function storefrontPlan(int $storefrontId, string $login): array
    {
        $out = ['error' => '', 'front' => [], 'fronts' => [], 'links' => [], 'body' => []];
        $system = SetupWhmcs::systemUrl();
        if ($system === '' || !str_starts_with(strtolower($system), 'https://')) {
            $out['error'] = $this->l->t('setup.need_https');
            return $out;
        }
        try {
            $fronts = $this->api()->storefronts();
        } catch (ApiError $e) {
            $out['error'] = $e->errorCode === 'forbidden' || $e->httpStatus === 403 ? $this->l->t('setup.need_storefront_scope') : $e->forWhmcs();
            return $out;
        }
        $out['fronts'] = $fronts;
        if ($fronts === []) {
            $out['error'] = $this->l->t('setup.no_storefront');
            return $out;
        }
        $front = null;
        foreach ($fronts as $f) {
            if (Value::int($f['id'] ?? null) === $storefrontId || ($storefrontId === 0 && count($fronts) === 1)) {
                $front = $f;
            }
        }
        if ($front === null) {
            $out['error'] = $this->l->t('setup.pick_storefront');
            return $out;
        }
        $out['front'] = $front;
        $links = [];
        foreach (SetupWhmcs::products() as $p) {
            if (!in_array($p['id'], $this->productIds(), true)) {
                continue;
            }
            $cart = $system . 'cart.php?a=add&pid=' . $p['id'];
            $cycles = 0;
            foreach (SetupWhmcs::CYCLES as $cycle) {
                $pkg = $p['options']['package_' . $cycle] ?? '';
                if (ctype_digit($pkg)) {
                    $links[$pkg] = $cart . '&billingcycle=' . $cycle;
                    $cycles++;
                }
            }
            if ($cycles === 0 && ctype_digit($p['options']['package'] ?? '')) {
                $links[$p['options']['package']] = $cart;
            }
        }
        if ($links === []) {
            $out['error'] = $this->l->t('setup.no_products');
            return $out;
        }
        $out['links'] = $links;
        $packages = [];
        foreach (Value::map($front['packages'] ?? null) as $id => $url) {
            $packages[(string) $id] = Value::str($url);
        }
        $out['body'] = [
            'storefront_id' => Value::int($front['id'] ?? null),
            'external' => true,
            'url' => Value::str($front['url'] ?? null),
            'packages' => $links + $packages,
            'renew_url' => $system . 'clientarea.php?action=services',
            'panel_login' => $login,
            // a free trial on the panel needs the customers' sign-in there
            'panel_trials' => $login === 'off' ? false : Value::bool($front['panel_trials'] ?? null),
        ];
        return $out;
    }

    private function testOrder(): SetupPage
    {
        $l = $this->l;
        $trial = $this->trialPackage();
        if ($trial === null) {
            return $this->back('checklist', 'warning', $l->t('setup.test_no_trial'));
        }
        $api = $this->api();
        $run = bin2hex(random_bytes(4));
        $t = microtime(true);
        $line = $api->createLine([
            'package_id' => Value::int($trial['id'] ?? null),
            'kind' => 'line',
            'username' => 'whmcs-test-' . $run,
            'password' => Provisioner::randomPassword(),
            'external_ref' => 'whmcs-setup-test-' . $run,
            'notes' => 'IPTV OS Manager setup: test order, deleted again at once',
        ], 'whmcs-setup:test:' . $run . ':create');
        $id = Value::int($line['id'] ?? null);
        try {
            $api->deleteLine($id, 'whmcs-setup:test:' . $run . ':delete');
        } catch (ApiError $e) {
            $msg = $l->t('setup.test_not_deleted', ['line' => $id, 'error' => $e->forWhmcs()]);
            SetupWhmcs::saveState(['test' => ['ok' => false, 'text' => $msg, 'at' => gmdate('Y-m-d H:i:s')]]);
            return $this->back('checklist', 'danger', $msg);
        }
        $msg = $l->t('setup.test_ok', ['line' => $id, 'package' => Value::str($trial['name'] ?? null), 'seconds' => number_format(microtime(true) - $t, 1)]);
        SetupWhmcs::saveState(['test' => ['ok' => true, 'text' => $msg, 'at' => gmdate('Y-m-d H:i:s')]]);
        $this->activity($msg);
        return $this->back('checklist', 'success', $msg);
    }

    /** @return array<string,mixed>|null a free trial package of the panel (exactly 0 credits: 0.5 is not free) */
    private function trialPackage(): ?array
    {
        foreach ($this->api()->packages() as $p) {
            if (Value::bool($p['is_trial'] ?? null) && Credits::of($p['credits'] ?? null) === 0.0 && (!array_key_exists('enabled', $p) || Value::bool($p['enabled']))) {
                return $p;
            }
        }
        return null;
    }

    /** WHMCS' admin activity log: what the wizard changed. */
    private function activity(string $text): void
    {
        if (function_exists('logActivity')) {
            \logActivity('IPTV OS Manager setup: ' . $text);
        }
    }

    // ---- steps -------------------------------------------------------------------------

    private function connectStep(): string
    {
        $l = $this->l;
        $s = $this->session();
        $ping = Value::map($s['ping'] ?? null);
        $base = Value::str($s['base'] ?? null);
        $out = '';
        $servers = SetupWhmcs::servers();
        if ($servers !== []) {
            $rows = '';
            foreach ($servers as $srv) {
                $rows .= '<tr><td><strong>' . $this->e($srv['name']) . '</strong><span class="iptvos-sub iptvos-mono">' . $this->e($srv['base']) . '</span></td><td class="text-right">'
                    . $this->form('connect', 'use_server', '<input type="hidden" name="server" value="' . $srv['id'] . '"><button class="btn btn-default btn-sm" type="submit"><i class="fas fa-plug"></i> ' . $this->e($l->t('setup.use_server')) . '</button>', ' class="iptvos-inline"')
                    . '</td></tr>';
            }
            $out .= $this->panel($l->t('setup.servers_title'), '<p>' . $this->e($l->t('setup.servers_intro')) . '</p><table class="table" style="margin:0"><tbody>' . $rows . '</tbody></table>');
        }
        $form = '<div class="row"><div class="col-sm-7"><div class="form-group"><label for="iptvos-url">' . $this->e($l->t('setup.url')) . '</label>'
            . '<input id="iptvos-url" name="url" class="form-control" required placeholder="https://panel.example.com" value="' . $this->e($base) . '">'
            . '<span class="help-block">' . $this->e($l->t('setup.url_help')) . '</span></div></div>'
            . '<div class="col-sm-5"><div class="form-group"><label for="iptvos-key">' . $this->e($l->t('setup.key')) . '</label>'
            . '<input id="iptvos-key" name="key" type="password" class="form-control" required autocomplete="off">'
            . '<span class="help-block">' . $this->e($l->t('setup.key_help')) . '</span></div></div></div>'
            . '<button class="btn btn-primary" type="submit"><i class="fas fa-plug"></i> ' . $this->e($l->t('setup.connect')) . '</button>';
        if ($ping !== []) {
            $form .= ' ' . $this->chip('ok', $l->t('setup.connected_ms', ['ms' => Value::int($s['ms'] ?? null)]));
        }
        if (str_starts_with(strtolower($base), 'http://')) {
            // no TLS: every call carries the key unencrypted
            $form .= '<div class="alert alert-warning" style="margin:16px 0 0"><i class="fas fa-exclamation-triangle"></i> ' . $this->e($l->t('setup.http_warning')) . '</div>';
        }
        $out .= $this->panel($l->t('setup.connect_title'), $this->form('connect', 'connect', $form));
        $next = '';
        if ($ping !== []) {
            $out .= $this->facts($ping) . $this->allowList($ping);
            $problem = $this->pingProblem($ping);
            $next = $problem === null
                ? '<a class="btn btn-primary" href="' . $this->e($this->url('server')) . '">' . $this->e($l->t('setup.next_server')) . ' <i class="fas fa-arrow-right"></i></a>'
                : '<button class="btn btn-primary" disabled>' . $this->e($l->t('setup.next_server')) . '</button>';
        }
        return $this->layout(1, $out . $this->footer('connect', $next, false), '<p><strong>' . $this->e($l->t('setup.aside_connect')) . '</strong></p>');
    }

    /** @param array<string,mixed> $ping */
    private function facts(array $ping): string
    {
        $l = $this->l;
        $api = Value::int($ping['api_version'] ?? null);
        $credits = $ping['credits'] ?? null;
        $scopes = Value::strings($ping['scopes'] ?? null);
        $missing = self::missingScopes($scopes);
        $chips = '';
        foreach ($scopes as $sc) {
            $extra = in_array($sc, self::EXTRA, true);
            $chips .= '<span class="iptvos-scope' . ($extra ? ' iptvos-scope--extra' : '') . '"' . ($extra ? ' title="' . $this->e($l->t('setup.scope_not_needed')) . '"' : '') . '>' . $this->e($sc) . '</span>';
        }
        foreach ($missing as $sc) {
            $chips .= '<span class="iptvos-scope iptvos-scope--missing" title="' . $this->e($l->t('setup.scope_missing')) . '">' . $this->e($sc) . ' – ' . $this->e($l->t('setup.scope_missing')) . '</span>';
        }
        $role = Value::str($ping['role'] ?? null);
        $roleText = $l->t('setup.role_' . $role);
        $dl = '<dl class="iptvos-facts">'
            . '<dt>' . $this->e($l->t('setup.account')) . '</dt><dd><strong>' . $this->e(Value::str($ping['username'] ?? null)) . '</strong> <span class="iptvos-muted">· ' . $this->e($roleText !== 'setup.role_' . $role ? $roleText : $role) . '</span></dd>'
            . '<dt>' . $this->e($l->t('setup.credits')) . '</dt><dd>' . ($credits === null ? '<span class="iptvos-muted">' . $this->e($l->t('setup.credits_none')) . '</span>' : '<strong>' . $this->e(Credits::format($credits)) . '</strong> <span class="iptvos-muted">' . $this->e($l->t('setup.credits_left')) . '</span>') . '</dd>'
            . '<dt>' . $this->e($l->t('setup.api')) . '</dt><dd>' . $api . ' <span class="iptvos-muted">· ' . $this->e($l->t('setup.api_need', ['need' => Module::MIN_API_VERSION])) . '</span> '
            . ($api >= Module::MIN_API_VERSION ? $this->chip('ok', $l->t('setup.ok')) : $this->chip('danger', $l->t('setup.api_update_panel'))) . '</dd>'
            . '<dt>' . $this->e($l->t('setup.panel_version')) . '</dt><dd>' . $this->e(Value::str($ping['panel_version'] ?? null, '–')) . '</dd>'
            . '<dt>' . $this->e($l->t('setup.key_may')) . '</dt><dd><div class="iptvos-scopes">' . $chips . '</div></dd>'
            . '</dl>';
        $extra = array_values(array_intersect($scopes, self::EXTRA));
        if ($extra !== []) {
            $dl .= '<div class="alert alert-warning" style="margin:16px 0 0"><i class="fas fa-exclamation-triangle"></i> <strong>' . $this->e($l->t('setup.extra_title')) . '</strong> '
                . $this->e($l->t('setup.extra_text', ['scopes' => implode(', ', $extra)])) . '</div>';
        }
        $problem = $this->pingProblem($ping);
        if ($problem !== null) {
            $dl .= '<div class="alert alert-danger" style="margin:16px 0 0">' . $this->e($problem) . '</div>';
        }
        $notes = [];
        if (!in_array('storefront:write', $scopes, true)) {
            $notes[] = $l->t('setup.note_storefront');
        }
        if (!in_array('panel:login', $scopes, true)) {
            $notes[] = $l->t('setup.note_sso');
        }
        if (!in_array('credits:read', $scopes, true)) {
            $notes[] = $l->t('setup.note_credits');
        }
        foreach ($notes as $n) {
            $dl .= '<p class="iptvos-muted" style="margin:12px 0 0"><i class="fas fa-info-circle"></i> ' . $this->e($n) . '</p>';
        }
        return $this->panel($l->t('setup.facts_title'), $dl, 'GET /api/v1/ping');
    }

    /** @param array<string,mixed> $ping */
    private function allowList(array $ping): string
    {
        $l = $this->l;
        $ip = Value::str($ping['client_ip'] ?? null);
        if ($ip === '') {
            return $this->panel($l->t('setup.allow_title'), '<p>' . $this->e($l->t('setup.allow_unknown')) . '</p>');
        }
        $allowed = Value::strings($ping['allowed_ips'] ?? null);
        if (!array_key_exists('allowed_ips', $ping)) {
            $result = $this->chip('neutral', $l->t('setup.allow_cannot_check'));
        } elseif ($allowed === []) {
            $result = $this->chip('warn', $l->t('setup.allow_any', ['ip' => $ip]));
        } elseif (self::ipAllowed($ip, $allowed)) {
            $result = $this->chip('ok', $l->t('setup.allow_works', ['ip' => $ip, 'n' => count($allowed)]));
        } else {
            $result = $this->chip('warn', $l->t('setup.allow_other', ['ip' => $ip]));
        }
        $body = '<p>' . $this->e($l->t('setup.allow_intro')) . '</p>'
            . '<div class="iptvos-copyfield"><input class="form-control" readonly value="' . $this->e($ip) . '" aria-label="' . $this->e($l->t('setup.allow_ip')) . '" onclick="this.select()">'
            . '<button class="btn btn-default" type="button" onclick="navigator.clipboard&amp;&amp;navigator.clipboard.writeText(this.previousElementSibling.value)"><i class="far fa-copy"></i> ' . $this->e($l->t('setup.copy')) . '</button></div>'
            . $this->form('connect', 'recheck', '<p style="margin:12px 0 0"><button class="btn btn-default btn-sm" type="submit"><i class="fas fa-redo"></i> ' . $this->e($l->t('setup.allow_check')) . '</button> ' . $result . '</p>');
        return $this->panel($l->t('setup.allow_title'), $body);
    }

    /**
     * Whether an address is in an allow-list of addresses and CIDR blocks.
     *
     * @param list<string> $allowed
     */
    public static function ipAllowed(string $ip, array $allowed): bool
    {
        $addr = @inet_pton($ip);
        if ($addr === false) {
            return false;
        }
        foreach ($allowed as $entry) {
            [$net, $bits] = array_pad(explode('/', trim($entry), 2), 2, null);
            $n = @inet_pton((string) $net);
            if ($n === false || strlen($n) !== strlen($addr)) {
                continue;
            }
            $len = $bits === null ? strlen($n) * 8 : (int) $bits;
            if ($len < 0 || $len > strlen($n) * 8) {
                continue;
            }
            $full = intdiv($len, 8);
            $rest = $len % 8;
            if (substr($n, 0, $full) !== substr($addr, 0, $full)) {
                continue;
            }
            if ($rest === 0) {
                return true;
            }
            $mask = (0xff << (8 - $rest)) & 0xff;
            if ((ord($n[$full]) & $mask) === (ord($addr[$full]) & $mask)) {
                return true;
            }
        }
        return false;
    }

    private function serverStep(): string
    {
        $l = $this->l;
        $c = $this->connection();
        $base = $c['base'] ?? '';
        $server = SetupWhmcs::serverFor($base);
        $group = SetupWhmcs::group();
        $items = [];
        $items[] = $server === null
            ? ['create', $l->t('setup.plan_server', ['name' => SetupWhmcs::serverName($base)]), $l->t('setup.plan_server_new', ['host' => $base])]
            : ['update', $l->t('setup.plan_server', ['name' => $server['name']]), $l->t('setup.plan_server_update')];
        $items[] = $group === null
            ? ['create', $l->t('setup.plan_group', ['name' => SetupWhmcs::GROUP]), $l->t('setup.plan_group_new')]
            : ($server !== null && in_array($server['id'], $group['servers'], true)
                ? ['keep', $l->t('setup.plan_group', ['name' => SetupWhmcs::GROUP]), $l->t('setup.plan_group_keep', ['n' => count($group['servers'])])]
                : ['update', $l->t('setup.plan_group', ['name' => SetupWhmcs::GROUP]), $l->t('setup.plan_group_add')]);
        foreach (SetupWhmcs::servers() as $other) {
            if ($other['id'] !== ($server['id'] ?? 0)) {
                $items[] = ['keep', $l->t('setup.plan_server', ['name' => $other['name']]), $l->t('setup.plan_server_other')];
            }
        }
        $body = $this->panel($l->t('setup.server_title'), '<p>' . $this->e($l->t('setup.plan_intro')) . '</p>' . $this->plan($items))
            . '<p class="iptvos-muted"><i class="fas fa-info-circle"></i> ' . $this->e($l->t('setup.more_panels')) . '</p>';
        $button = $this->form('server', 'server', '<button class="btn btn-primary" type="submit"><i class="fas fa-check"></i> ' . $this->e($l->t($server === null ? 'setup.server_create' : 'setup.server_update')) . '</button>', ' class="iptvos-inline"');
        return $this->layout(2, $body . $this->footer('server', $button));
    }

    private function productsStep(): string
    {
        $l = $this->l;
        $state = SetupWhmcs::state();
        $factor = (float) Value::str($state['factor'] ?? null, '1');
        $mode = Value::str($state['mode'] ?? null) === 'cycle' ? 'cycle' : 'package';
        $currency = SetupWhmcs::currency()['code'];
        $packages = array_values(array_filter($this->api()->packages(), static fn (array $p): bool => !array_key_exists('enabled', $p) || Value::bool($p['enabled'])));
        $existing = $this->existingProducts();
        $byId = [];
        foreach (SetupWhmcs::products() as $p) {
            $byId[$p['id']] = $p;
        }
        $rows = '';
        $usedCycles = [];
        foreach ($packages as $p) {
            $id = Value::int($p['id'] ?? null);
            $trial = Value::bool($p['is_trial'] ?? null);
            $credits = Credits::of($p['credits'] ?? null);
            $product = isset($existing['pkg:' . $id]) ? ($byId[$existing['pkg:' . $id]] ?? null) : null;
            $kind = $product !== null ? ($product['options']['kind'] === 'mag' ? 'mag' : 'line') : 'line';
            $checked = $product !== null || (!$trial && !isset($existing['cycle']));
            $days = Value::int($p['duration_days'] ?? null);
            $cycle = self::cycleOf($days);
            if (isset($existing['cycle'], $byId[$existing['cycle']])) {
                $cycle = null;
                foreach (SetupWhmcs::CYCLES as $cy) {
                    if (($byId[$existing['cycle']]['options']['package_' . $cy] ?? '') === (string) $id) {
                        $cycle = $cy;
                        $checked = true;
                    }
                }
            } elseif ($cycle !== null && isset($usedCycles[$cycle])) {
                $cycle = null;
            }
            if ($cycle !== null) {
                $usedCycles[$cycle] = true;
            }
            $duration = $trial && Value::int($p['trial_hours'] ?? null) > 0
                ? $l->t('setup.hours', ['n' => Value::int($p['trial_hours'] ?? null)])
                : $l->t('setup.days', ['n' => $days]);
            $price = $credits <= 0 || $trial
                ? '<span class="iptvos-muted">' . $this->e($l->t($trial ? 'setup.free_trial' : 'setup.free')) . '</span>'
                : '<span data-iptvos-credits="' . Credits::plain($credits) . '">' . $this->e(SetupWhmcs::money(Credits::price($credits, $factor))) . '</span> ' . $this->e($currency)
                    . (self::cycleOf($days) === null ? ' <span class="iptvos-muted">' . $this->e($l->t('setup.onetime')) . '</span>' : '');
            $cycleOptions = '<option value="">–</option>';
            foreach (SetupWhmcs::CYCLES as $cy) {
                $cycleOptions .= '<option value="' . $cy . '"' . ($cy === $cycle ? ' selected' : '') . '>' . $this->e($l->t('setup.cycle_' . $cy)) . '</option>';
            }
            $rows .= '<tr><td><input type="checkbox" name="sell[]" value="' . $id . '"' . ($checked ? ' checked' : '') . ' aria-label="' . $this->e($l->t('setup.sell', ['name' => Value::str($p['name'] ?? null)])) . '"></td>'
                . '<td><strong>' . $this->e(Value::str($p['name'] ?? null)) . '</strong>' . ($product !== null ? '<span class="iptvos-sub">' . $this->e($l->t('setup.has_product', ['name' => $product['name']])) . '</span>' : '') . '</td>'
                . '<td>' . $this->e($duration) . '</td>'
                . '<td class="iptvos-num">' . $this->e(Value::int($p['max_connections'] ?? null) === 0 ? '∞' : (string) Value::int($p['max_connections'] ?? null)) . '</td>'
                . '<td class="iptvos-num">' . $this->e(Credits::format($credits)) . '</td>'
                . '<td class="iptvos-num">' . $price . '</td>'
                . '<td class="iptvos-by-package">' . ($product !== null ? '<span class="iptvos-muted">' . $this->e($product['name']) . '</span>' : '<input class="form-control input-sm" name="name[' . $id . ']" maxlength="200" value="' . $this->e(Value::str($p['name'] ?? null)) . '" aria-label="' . $this->e($l->t('setup.product_name')) . '">') . '</td>'
                . '<td class="iptvos-by-package"><select class="form-control input-sm" name="kind[' . $id . ']" aria-label="' . $this->e($l->t('setup.type')) . '"><option value="line"' . ($kind === 'line' ? ' selected' : '') . '>' . $this->e($l->t('setup.type_line')) . '</option><option value="mag"' . ($kind === 'mag' ? ' selected' : '') . '>' . $this->e($l->t('setup.type_mag')) . '</option></select></td>'
                . '<td class="iptvos-by-cycle">' . ($trial ? '<span class="iptvos-muted">–</span>' : '<select class="form-control input-sm" name="cycle[' . $id . ']" aria-label="' . $this->e($l->t('setup.cycle')) . '">' . $cycleOptions . '</select>') . '</td>'
                . '</tr>';
        }
        if ($packages === []) {
            $rows = '<tr><td colspan="9" class="iptvos-muted">' . $this->e($l->t('setup.no_packages')) . '</td></tr>';
        }
        $cycleProduct = isset($existing['cycle']) ? ($byId[$existing['cycle']] ?? null) : null;
        $radio = static fn (string $v, string $label, string $hint, bool $on): string => '<div class="radio"' . ($v === 'package' ? ' style="margin-top:0"' : '') . '><label><input type="radio" name="mode" value="' . $v . '"' . ($on ? ' checked' : '') . ' onchange="iptvosMode(this.form)"> <strong>' . $label . '</strong> <span class="iptvos-muted">– ' . $hint . '</span></label></div>';
        $head = '<div class="row"><div class="col-sm-7"><label>' . $this->e($l->t('setup.products_label')) . '</label>'
            . $radio('package', $this->e($l->t('setup.mode_package')), $this->e($l->t('setup.mode_package_hint')), $mode === 'package')
            . $radio('cycle', $this->e($l->t('setup.mode_cycle')), $this->e($l->t('setup.mode_cycle_hint')), $mode === 'cycle')
            . '<div class="iptvos-by-cycle form-inline" style="margin-top:8px">'
            . ($cycleProduct !== null
                ? '<span class="iptvos-muted">' . $this->e($l->t('setup.has_product', ['name' => $cycleProduct['name']])) . '</span>'
                : '<input class="form-control input-sm" name="cycle_name" maxlength="200" value="' . $this->e(SetupWhmcs::PRODUCT_GROUP) . '" aria-label="' . $this->e($l->t('setup.product_name')) . '">')
            . ' <select class="form-control input-sm" name="cycle_kind" aria-label="' . $this->e($l->t('setup.type')) . '"><option value="line">' . $this->e($l->t('setup.type_line')) . '</option><option value="mag"' . (($cycleProduct['options']['kind'] ?? '') === 'mag' ? ' selected' : '') . '>' . $this->e($l->t('setup.type_mag')) . '</option></select></div></div>'
            . '<div class="col-sm-5"><label for="iptvos-factor">' . $this->e($l->t('setup.factor')) . '</label><div class="input-group" style="max-width:300px"><span class="input-group-addon">' . $this->e($l->t('setup.credits_times')) . '</span>'
            . '<input id="iptvos-factor" name="factor" class="form-control" inputmode="decimal" value="' . $this->e(rtrim(rtrim(number_format($factor, 4, '.', ''), '0'), '.')) . '" oninput="iptvosPrices(this.value)"><span class="input-group-addon">' . $this->e($currency) . '</span></div>'
            . '<span class="help-block">' . $this->e($l->t('setup.factor_help')) . '</span></div></div>';
        $table = '<div class="table-responsive"><table class="table table-hover" style="margin:0"><thead><tr><th style="width:36px"></th><th>' . $this->e($l->t('setup.package')) . '</th><th>' . $this->e($l->t('setup.duration')) . '</th>'
            . '<th class="iptvos-num">' . $this->e($l->t('setup.connections')) . '</th><th class="iptvos-num">' . $this->e($l->t('setup.credits')) . '</th><th class="iptvos-num">' . $this->e($l->t('setup.suggested')) . '</th>'
            . '<th class="iptvos-by-package">' . $this->e($l->t('setup.product')) . '</th><th class="iptvos-by-package">' . $this->e($l->t('setup.type')) . '</th><th class="iptvos-by-cycle">' . $this->e($l->t('setup.cycle')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        $items = [];
        $gid = SetupWhmcs::productGroupId();
        $items[] = $gid > 0 ? ['keep', $l->t('setup.plan_pgroup', ['name' => SetupWhmcs::PRODUCT_GROUP]), $l->t('setup.plan_pgroup_keep')] : ['create', $l->t('setup.plan_pgroup', ['name' => SetupWhmcs::PRODUCT_GROUP]), $l->t('setup.plan_pgroup_new')];
        $items[] = ['create', $l->t('setup.plan_products_new'), $l->t('setup.plan_products_hidden')];
        foreach (array_unique(array_values($existing)) as $pid) {
            if (isset($byId[$pid])) {
                $items[] = ['update', $l->t('setup.plan_product_update', ['name' => $byId[$pid]['name']]), $l->t('setup.plan_product_update_what')];
            }
        }
        $items[] = ['create', $l->t('setup.plan_fields'), $l->t('setup.plan_fields_what')];
        $script = '<script>function iptvosPrices(f){f=parseFloat(String(f).replace(",","."));document.querySelectorAll("[data-iptvos-credits]").forEach(function(e){e.textContent=isNaN(f)?"–":(e.getAttribute("data-iptvos-credits")*f).toFixed(2)})}'
            . 'function iptvosMode(form){var c=form.querySelector("input[name=mode]:checked").value==="cycle";form.querySelectorAll(".iptvos-by-cycle").forEach(function(e){e.style.display=c?"":"none"});form.querySelectorAll(".iptvos-by-package").forEach(function(e){e.style.display=c?"none":""})}'
            . 'document.addEventListener("DOMContentLoaded",function(){var f=document.getElementById("iptvos-products");if(f){iptvosMode(f)}});</script>';
        $aside = $this->e($l->t('setup.cached_live', ['n' => count($packages), 'panel' => $this->connection()['base'] ?? '']));
        $panel = '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">' . $this->e($l->t('setup.products_title')) . '</h3><span class="iptvos-aside">' . $aside . '</span></div>'
            . '<div class="panel-body" style="padding-bottom:0">' . $head . '</div>' . $table . '<div class="panel-footer">' . $this->plan($items) . '</div></div>';
        $button = '<button class="btn btn-primary" type="submit"><i class="fas fa-check"></i> ' . $this->e($l->t('setup.products_save')) . '</button>';
        $form = $this->form('products', 'products', $panel . $this->footer('products', $button), ' id="iptvos-products"');
        return $this->steps(3) . $form . $script;
    }

    private function emailsStep(): string
    {
        $l = $this->l;
        $have = SetupWhmcs::mail();
        $missing = array_diff(array_keys(SetupWhmcs::MAIL_LANGUAGES), array_keys($have));
        $ids = $this->productIds();
        $without = count(array_filter(SetupWhmcs::products(), static fn (array $p): bool => in_array($p['id'], $ids, true) && $p['welcomeemail'] === 0));
        $items = [];
        if ($have === []) {
            $items[] = ['create', $l->t('setup.plan_mail', ['name' => SetupWhmcs::MAIL]), $l->t('setup.plan_mail_new')];
        } else {
            $items[] = ['keep', $l->t('setup.plan_mail', ['name' => SetupWhmcs::MAIL]), $l->t('setup.plan_mail_keep')];
            if ($missing !== []) {
                $items[] = ['create', $l->t('setup.plan_mail_langs'), implode(', ', array_map(fn (string $c): string => $l->t('setup.lang_' . $c), $missing))];
            }
        }
        $items[] = $without > 0 ? ['update', $l->t('setup.plan_mail_use', ['n' => $without]), $l->t('setup.plan_mail_use_what')] : ['keep', $l->t('setup.plan_mail_used'), $l->t('setup.plan_mail_used_what')];
        $langs = '';
        foreach (array_keys(SetupWhmcs::MAIL_LANGUAGES) as $code) {
            $langs .= $this->chip(isset($have[$code]) ? 'ok' : 'neutral', $l->t('setup.lang_' . $code)) . ' ';
        }
        $fields = '<p class="iptvos-muted" style="margin:12px 0 0">' . $this->e($l->t('setup.merge_fields')) . ' <code>{$iptv_server}</code> <code>{$iptv_line_type}</code> <code>{$iptv_m3u}</code> <code>{$iptv_portal}</code> · '
            . $this->e($l->t('setup.merge_fields_whmcs')) . ' <code>{$service_username}</code> <code>{$service_password}</code></p>'
            . '<p class="iptvos-muted" style="margin:4px 0 0">' . $this->e($l->t('setup.merge_fields_secret')) . '</p>';
        $preview = '<div style="max-width:560px;margin:0 auto;background:#fff;border:1px solid #e3e7ec;border-radius:6px;padding:20px 24px;font-size:14px;line-height:1.55">'
            . '<p><strong>' . $this->e($l->t('setup.subject')) . ':</strong> ' . $this->e(WelcomeMail::text($l)['subject']) . '</p><hr style="margin:10px 0">'
            . WelcomeMail::preview($l) . '</div>';
        $body = $this->panel($l->t('setup.mail_title'), $this->plan($items) . '<div style="margin:12px 0 8px">' . $this->e($l->t('setup.languages')) . ': ' . $langs . '</div>' . $fields)
            . '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">' . $this->e($l->t('setup.preview', ['lang' => $l->t('setup.lang_' . $l->code)])) . '</h3><span class="iptvos-aside">' . $this->e($l->t('setup.preview_note')) . '</span></div><div class="panel-body" style="background:#fafbfc">' . $preview . '</div></div>';
        $skip = $this->form('emails', 'skip_emails', '<button class="btn btn-link" type="submit">' . $this->e($l->t('setup.skip')) . '</button>', ' class="iptvos-inline"');
        $button = $this->form('emails', 'emails', '<button class="btn btn-primary" type="submit"><i class="fas fa-check"></i> ' . $this->e($l->t('setup.mail_save')) . '</button>', ' class="iptvos-inline"');
        return $this->layout(4, $body . $this->footer('emails', $skip . $button), '<p>' . $this->e($l->t('setup.aside_mail')) . '</p>');
    }

    private function billingStep(): string
    {
        $l = $this->l;
        $state = SetupWhmcs::state();
        $chosen = Value::str($state['billing'] ?? null);
        $plan = $this->storefrontPlan(Value::int($state['storefront'] ?? null), 'readonly');
        $fronts = $plan['fronts'];
        $whmcs = '';
        if ($plan['error'] !== '' && $plan['front'] === [] && ($fronts === [] || count($fronts) === 1)) {
            $whmcs = '<div class="alert alert-warning" style="margin:8px 0 0">' . $this->e($plan['error']) . '</div>';
        } else {
            if (count($fronts) > 1) {
                $opts = '';
                foreach ($fronts as $f) {
                    $opts .= '<option value="' . Value::int($f['id'] ?? null) . '"' . (Value::int($f['id'] ?? null) === Value::int($plan['front']['id'] ?? null) ? ' selected' : '') . '>' . $this->e(Value::str($f['name'] ?? null)) . '</option>';
                }
                $whmcs .= '<div class="form-group" style="max-width:360px;margin-top:8px"><label for="iptvos-front">' . $this->e($l->t('setup.storefront')) . '</label><select id="iptvos-front" name="storefront" class="form-control">' . $opts . '</select></div>';
            } else {
                $whmcs .= '<input type="hidden" name="storefront" value="' . Value::int($plan['front']['id'] ?? null) . '">';
            }
            if ($plan['error'] !== '') {
                $whmcs .= '<div class="alert alert-warning" style="margin:8px 0 0">' . $this->e($plan['error']) . '</div>';
            }
            $names = [];
            try {
                foreach ($this->api()->packages() as $p) {
                    $names[(string) Value::int($p['id'] ?? null)] = Value::str($p['name'] ?? null);
                }
            } catch (ApiError) {
                // the ids then
            }
            $rows = '';
            foreach ($plan['links'] as $pkg => $url) {
                $rows .= '<tr><td>' . $this->e($names[(string) $pkg] ?? '#' . $pkg) . '</td><td class="iptvos-mono">' . $this->e($url) . '</td></tr>';
            }
            foreach ($names as $pkg => $name) {
                if (!isset($plan['links'][$pkg])) {
                    $rows .= '<tr class="iptvos-muted"><td>' . $this->e($name) . '</td><td>' . $this->e($l->t('setup.not_sold')) . '</td></tr>';
                }
            }
            $front = $plan['front'];
            if ($front !== []) {
                $login = Value::str($front['panel_login'] ?? null, 'readonly');
                $whmcs .= '<table class="table" style="margin:8px 0 0"><thead><tr><th>' . $this->e($l->t('setup.package')) . '</th><th>' . $this->e($l->t('setup.order_link')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>'
                    . '<p style="margin:8px 0 0"><strong>' . $this->e($l->t('setup.renew_url')) . ':</strong> <span class="iptvos-mono">' . $this->e(Value::str($plan['body']['renew_url'] ?? null)) . '</span></p>'
                    . '<div style="margin-top:12px"><label>' . $this->e($l->t('setup.panel_login')) . '</label>'
                    . '<div class="radio" style="margin-top:0"><label><input type="radio" name="panel_login" value="readonly"' . ($login !== 'off' ? ' checked' : '') . '> <strong>' . $this->e($l->t('setup.login_readonly')) . '</strong><span class="iptvos-sub">' . $this->e($l->t('setup.login_readonly_hint')) . '</span></label></div>'
                    . '<div class="radio"><label><input type="radio" name="panel_login" value="off"' . ($login === 'off' ? ' checked' : '') . '> <strong>' . $this->e($l->t('setup.login_off')) . '</strong><span class="iptvos-sub">' . $this->e($l->t('setup.login_off_hint')) . '</span></label></div></div>';
                $open = Value::int($front['open_orders'] ?? null);
                if ($open > 0 && !Value::bool($front['external'] ?? null)) {
                    $whmcs .= '<div class="alert alert-warning" style="margin:12px 0 0"><i class="fas fa-exclamation-triangle"></i> ' . $this->e($l->t('setup.open_orders', ['n' => $open])) . '</div>';
                }
                $items = [['update', $l->t('setup.plan_storefront', ['name' => Value::str($front['name'] ?? null)]), $l->t('setup.plan_storefront_what', ['n' => count($plan['links'])])]];
                $whmcs .= '<div style="margin-top:12px">' . $this->plan($items) . '</div>';
            }
        }
        $radio = fn (string $v, string $title, string $hint, string $extra = ''): string => '<div class="radio"' . ($v === 'panel' ? ' style="margin-top:0"' : '') . '><label><input type="radio" name="billing" value="' . $v . '"' . (($chosen === $v || ($chosen === '' && $v === 'whmcs')) ? ' checked' : '') . '> <strong>' . $this->e($title) . '</strong><span class="iptvos-sub">' . $this->e($hint) . '</span></label>' . $extra . '</div>';
        $inner = '<p>' . $this->e($l->t('setup.billing_question')) . '</p>'
            . $radio('panel', $l->t('setup.billing_panel'), $l->t('setup.billing_panel_hint'))
            . $radio('whmcs', $l->t('setup.billing_whmcs'), $l->t('setup.billing_whmcs_hint'), '<div style="margin-left:20px">' . $whmcs . '</div>');
        $button = '<button class="btn btn-primary" type="submit"><i class="fas fa-check"></i> ' . $this->e($l->t('setup.billing_save')) . '</button>';
        $body = $this->form('billing', 'billing', $this->panel($l->t('setup.billing_title'), $inner) . $this->footer('billing', $button));
        return $this->layout(5, $body, '<p>' . $this->e($l->t('setup.aside_billing')) . '</p>');
    }

    private function checklistStep(): string
    {
        $l = $this->l;
        $state = SetupWhmcs::state();
        $rows = [];
        $c = $this->connection();
        try {
            $ping = ($this->client)($c['base'] ?? '', $c['key'] ?? '')->ping();
            $problem = $this->pingProblem($ping);
            $extra = array_values(array_intersect(Value::strings($ping['scopes'] ?? null), self::EXTRA));
            $rows[] = [$problem === null, $l->t('setup.check_connect', ['panel' => $c['base'] ?? '']), $problem ?? ($l->t('setup.check_connect_ok', ['api' => Value::int($ping['api_version'] ?? null)]) . ($extra !== [] ? ' · ' . $l->t('setup.check_extra', ['scopes' => implode(', ', $extra)]) : '')), 'connect'];
        } catch (ApiError $e) {
            $ping = [];
            $rows[] = [false, $l->t('setup.check_connect', ['panel' => $c['base'] ?? '']), $e->forWhmcs(), 'connect'];
        }
        $group = SetupWhmcs::group();
        $sid = $this->serverId();
        $rows[] = [$group !== null && in_array($sid, $group['servers'], true), $l->t('setup.check_server', ['name' => SetupWhmcs::GROUP]), $l->t('setup.check_server_n', ['n' => count($group['servers'] ?? [])]), 'server'];
        $ids = $this->productIds();
        $products = array_values(array_filter(SetupWhmcs::products(), static fn (array $p): bool => in_array($p['id'], $ids, true)));
        $hidden = count(array_filter($products, static fn (array $p): bool => $p['hidden']));
        $rows[] = [$products !== [], $l->t('setup.check_products', ['n' => count($products), 'name' => SetupWhmcs::PRODUCT_GROUP]), $hidden > 0 ? $l->t('setup.check_hidden', ['n' => $hidden]) : $l->t('setup.check_visible'), 'products'];
        $mail = SetupWhmcs::mail();
        $rows[] = [$mail !== [] || !empty($state['mail_skipped']), $l->t('setup.check_mail', ['name' => SetupWhmcs::MAIL]), $mail !== [] ? $l->t('setup.check_mail_n', ['n' => count($mail)]) : (!empty($state['mail_skipped']) ? $l->t('setup.check_mail_skipped') : $l->t('setup.check_todo')), 'emails'];
        $billing = Value::str($state['billing'] ?? null);
        $rows[] = [$billing !== '', $billing === 'whmcs' ? $l->t('setup.check_billing_whmcs') : $l->t('setup.check_billing_panel'), $billing === '' ? $l->t('setup.check_todo') : ($billing === 'whmcs' ? $l->t('setup.check_billing_whmcs_what') : $l->t('setup.check_billing_panel_what')), 'billing'];
        $test = Value::map($state['test'] ?? null);
        $trial = null;
        try {
            $trial = $this->trialPackage();
        } catch (ApiError) {
            // shown by the first row
        }
        $testText = $test !== [] ? Value::str($test['text'] ?? null) : ($trial === null ? $l->t('setup.test_no_trial') : $l->t('setup.test_ready', ['package' => Value::str($trial['name'] ?? null)]));
        $testAction = $trial === null
            ? '<button class="btn btn-default btn-xs" disabled title="' . $this->e($l->t('setup.test_no_trial')) . '">' . $this->e($l->t('setup.test_run')) . '</button>'
            : $this->form('checklist', 'test', '<button class="btn btn-default btn-xs" type="submit"><i class="fas fa-vial"></i> ' . $this->e($l->t($test !== [] ? 'setup.run_again' : 'setup.test_run')) . '</button>', ' class="iptvos-inline"');
        $list = '';
        $done = 0;
        foreach ($rows as [$ok, $title, $detail, $step]) {
            $done += (int) $ok;
            $list .= '<li><span class="iptvos-check__icon' . ($ok ? '' : ' iptvos-check__icon--todo') . '"><i class="fas fa-' . ($ok ? 'check' : 'minus') . '" aria-hidden="true"></i></span><div class="iptvos-check__body"><strong>' . $this->e($title) . '</strong><small>' . $this->e($detail) . '</small></div>'
                . '<a class="iptvos-check__aside" href="' . $this->e($this->url($step)) . '">' . $this->e($l->t('setup.edit')) . '</a></li>';
        }
        $testOk = !empty($test['ok']);
        $done += (int) $testOk;
        $icon = $testOk ? '' : ($test !== [] ? ' iptvos-check__icon--fail' : ' iptvos-check__icon--todo');
        $list .= '<li><span class="iptvos-check__icon' . $icon . '"><i class="fas fa-' . ($testOk ? 'check' : ($test !== [] ? 'times' : 'minus')) . '" aria-hidden="true"></i></span><div class="iptvos-check__body"><strong>' . $this->e($l->t($testOk ? 'setup.test_passed' : 'setup.test_title')) . '</strong><small>' . $this->e($testText) . '</small></div><span class="iptvos-check__aside">' . $testAction . '</span></li>';
        $body = '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">' . $this->e($l->t('setup.checklist_title')) . '</h3><span class="iptvos-aside">' . $this->e($l->t('setup.n_of_m', ['n' => $done, 'm' => count($rows) + 1])) . '</span></div>'
            . '<div class="panel-body" style="padding-top:4px;padding-bottom:4px"><ul class="iptvos-check">' . $list . '</ul></div></div>';
        if ($hidden > 0) {
            $body .= '<div class="panel panel-default" style="border-color:#a6dcb9"><div class="panel-body" style="display:flex;align-items:center;gap:16px;flex-wrap:wrap">'
                . '<i class="fas fa-store" style="font-size:24px;color:#157f3b" aria-hidden="true"></i><div style="flex:1"><strong>' . $this->e($l->t('setup.ready')) . '</strong> ' . $this->e($l->t('setup.ready_text', ['n' => $hidden])) . '</div>'
                . $this->form('checklist', 'publish', '<button class="btn btn-success" type="submit"><i class="fas fa-rocket"></i> ' . $this->e($l->t('setup.publish', ['n' => $hidden])) . '</button>', ' class="iptvos-inline"') . '</div></div>';
        } elseif ($products !== []) {
            $body .= '<div class="alert alert-success"><i class="fas fa-store"></i> ' . $this->e($l->t('setup.on_sale', ['n' => count($products)])) . '</div>';
        }
        $body .= '<p><i class="fas fa-book"></i> <a href="' . $this->e($this->docs()) . '" target="_blank" rel="noopener">' . $this->e($l->t('setup.docs_link')) . '</a></p>';
        $dash = '<a class="btn btn-default" href="' . $this->e($this->link) . '">' . $this->e($l->t('setup.open_dashboard')) . ' <i class="fas fa-arrow-right"></i></a>';
        return $this->layout(6, $body . $this->footer('checklist', $dash), '<p>' . $this->e($l->t('setup.aside_checklist')) . '</p>');
    }

    // ---- the page around the steps --------------------------------------------------------

    private function docs(): string
    {
        return self::DOCS . ($this->l->code === 'de' ? 'de/api-und-whmcs' : 'en/api-and-whmcs');
    }

    private function url(string $step): string
    {
        return $this->link . (str_contains($this->link, '?') ? '&' : '?') . http_build_query(['page' => 'setup', 'step' => $step]);
    }

    private function back(string $step, string $tone, string $text): SetupPage
    {
        if (!isset($_SESSION)) {
            $_SESSION = [];
        }
        $_SESSION[self::FLASH] = [$tone, $text];
        return new SetupPage(redirect: $this->url($step));
    }

    private function flash(): string
    {
        if (!isset($_SESSION[self::FLASH])) {
            return '';
        }
        $f = array_values(Value::map($_SESSION[self::FLASH]));
        unset($_SESSION[self::FLASH]);
        $tone = in_array($f[0] ?? '', ['success', 'info', 'warning', 'danger'], true) ? Value::str($f[0]) : 'info';
        return '<div class="alert alert-' . $tone . '" role="status">' . $this->e(Value::str($f[1] ?? null)) . '</div>';
    }

    private function chrome(string $step, string $body): string
    {
        $l = $this->l;
        $mark = '<svg class="iptvos-header__mark" viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="8" fill="#0b1220"/><rect x="8" y="9" width="3.6" height="14" rx="1.2" fill="#fff"/><path d="M14.4 10.3c0-1 1.1-1.6 1.9-1.1l8.3 5.7c.8.5.8 1.7 0 2.2l-8.3 5.7c-.8.5-1.9-.1-1.9-1.1z" fill="#fff"/></svg>';
        return '<link rel="stylesheet" href="../modules/addons/iptvos/assets/iptvos-admin.css?v=' . $this->e(Module::VERSION) . '">'
            . '<div class="iptvos-admin iptvos-setup" data-step="' . $this->e($step) . '">'
            . '<div class="iptvos-header">' . $mark . '<div><h1 class="iptvos-header__title">' . $this->e($l->t('setup.header')) . '</h1><div class="iptvos-header__version">' . $this->e($l->t('setup.header_version', ['version' => Module::VERSION, 'n' => count(SetupWhmcs::servers())])) . '</div></div>'
            . '<div class="iptvos-header__aside"><a class="btn btn-default btn-sm" href="' . $this->e($this->docs()) . '" target="_blank" rel="noopener"><i class="fas fa-book"></i> ' . $this->e($l->t('setup.docs')) . '</a></div></div>'
            . $this->flash() . $body . '</div>';
    }

    private function steps(int $current): string
    {
        $done = $this->done();
        $out = '<ol class="iptvos-steps" aria-label="' . $this->e($this->l->t('setup.steps')) . '">';
        foreach (self::STEPS as $i => $s) {
            $n = $i + 1;
            $label = $this->e($this->l->t('setup.step_' . $s));
            $class = $n === $current ? 'is-current' : ($done[$s] ? 'is-done' : '');
            $out .= '<li class="' . $class . '"' . ($n === $current ? ' aria-current="step"' : '') . '>'
                . ($n !== $current && ($done[$s] || $n < $current) ? '<a href="' . $this->e($this->url($s)) . '">' . $label . '</a>' : $label) . '</li>';
        }
        return $out . '</ol>';
    }

    /** @return array<string,bool> which steps are done */
    private function done(): array
    {
        $state = SetupWhmcs::state();
        $server = $this->serverId() > 0;
        return [
            'connect' => $server || Value::map($this->session()['ping'] ?? null) !== [],
            'server' => $server,
            'products' => $this->productIds() !== [],
            'emails' => SetupWhmcs::mail() !== [] || !empty($state['mail_skipped']),
            'billing' => Value::str($state['billing'] ?? null) !== '',
            'checklist' => !empty($state['published']),
        ];
    }

    private function layout(int $step, string $main, string $aside = ''): string
    {
        $l = $this->l;
        return $this->steps($step) . '<div class="iptvos-wizard"><div>' . $main . '</div>'
            . '<aside class="iptvos-wizard__aside"><div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">' . $this->e($l->t('setup.step_n', ['n' => $step, 'm' => count(self::STEPS)])) . '</h3></div><div class="panel-body">'
            . '<p>' . $this->e($l->t('setup.aside')) . '</p>' . $aside
            . '<p class="iptvos-muted" style="margin:0"><i class="fas fa-book"></i> <a href="' . $this->e($this->docs()) . '" target="_blank" rel="noopener">' . $this->e($l->t('setup.docs_link')) . '</a></p></div></div></aside></div>';
    }

    private function footer(string $step, string $next, bool $back = true): string
    {
        $i = array_search($step, self::STEPS, true);
        $prev = is_int($i) && $i > 0 ? self::STEPS[$i - 1] : null;
        return '<div class="iptvos-wizard__footer">'
            . ($back && $prev !== null ? '<a class="btn btn-default" href="' . $this->e($this->url($prev)) . '"><i class="fas fa-arrow-left"></i> ' . $this->e($this->l->t('setup.back')) . '</a>' : '')
            . '<span class="iptvos-grow"></span>' . $next . '</div>';
    }

    private function panel(string $title, string $body, string $aside = ''): string
    {
        return '<div class="panel panel-default"><div class="panel-heading"><h3 class="panel-title">' . $this->e($title) . '</h3>'
            . ($aside !== '' ? '<span class="iptvos-aside">' . $this->e($aside) . '</span>' : '') . '</div><div class="panel-body">' . $body . '</div></div>';
    }

    /** @param list<array{string,string,string}> $items action (create | update | keep), what, detail */
    private function plan(array $items): string
    {
        $tones = ['create' => 'info', 'update' => 'warn', 'keep' => 'neutral'];
        $out = '<ul class="iptvos-plan">';
        foreach ($items as [$action, $what, $detail]) {
            $out .= '<li>' . $this->chip($tones[$action] ?? 'neutral', $this->l->t('setup.' . $action), true) . '<div class="iptvos-plan__what"><strong>' . $this->e($what) . '</strong><small>' . $this->e($detail) . '</small></div></li>';
        }
        return $out . '</ul>';
    }

    private function chip(string $tone, string $text, bool $plain = false): string
    {
        return '<span class="iptvos-chip iptvos-chip--' . $this->e($tone) . ($plain ? ' iptvos-chip--plain' : '') . '">' . $this->e($text) . '</span>';
    }

    private function e(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    }
}
