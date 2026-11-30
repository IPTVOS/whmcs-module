<?php
// The client area's view (templates/overview.tpl): the line's state, expiry
// and term, Renew / Upgrade / Pay invoice with WHMCS' own links, and the
// device tabs with their fields, steps and QR code. Everything the template
// shows is worked out here, so the template stays plain Smarty 4 (no PHP
// functions as modifiers) and the client never sees an empty field.

declare(strict_types=1);

namespace IptvOs\Whmcs;

/** What the client area needs from WHMCS beside the line. */
final class ClientContext
{
    /** WHMCS' billing cycle → months of a term */
    public const CYCLE_MONTHS = [
        'monthly' => 1, 'quarterly' => 3, 'semi-annually' => 6, 'semiannually' => 6,
        'annually' => 12, 'biennially' => 24, 'triennially' => 36,
    ];

    public function __construct(
        public readonly int $serviceId,
        public readonly string $whmcsStatus = 'Active',
        public readonly string $cycle = '',
        public readonly int $unpaidInvoiceId = 0,
        public readonly bool $upgradable = false,
        public readonly ?string $webRoot = null,
        public readonly string $accent = '',
        public readonly bool $powered = false,
        public readonly string $dateFormat = '',
        public readonly bool $renewable = false,
    ) {
    }

    /**
     * The context of the service in WHMCS' $params.
     *
     * @param array<string,mixed> $params
     */
    public static function fromParams(array $params): self
    {
        $id = Value::int($params['serviceid'] ?? null);
        $model = $params['model'] ?? null;
        $status = is_object($model) && isset($model->domainstatus) ? Value::str($model->domainstatus) : Value::str($params['status'] ?? null);
        $cycle = is_object($model) && isset($model->billingcycle) ? Value::str($model->billingcycle) : Value::str($params['billingcycle'] ?? null);
        return new self(
            serviceId: $id,
            whmcsStatus: $status !== '' ? $status : 'Active',
            cycle: $cycle,
            unpaidInvoiceId: Whmcs::unpaidInvoiceId($id),
            upgradable: Whmcs::hasUpgrades(Value::int($params['pid'] ?? $params['packageid'] ?? null)),
            webRoot: Whmcs::webRoot(),
            accent: self::color(Whmcs::addonSetting('client_accent')),
            powered: Value::bool(Whmcs::addonSetting('client_powered')),
            dateFormat: Whmcs::setting('DateFormat'),
            renewable: Whmcs::renewable($id),
        );
    }

    /** WHMCS' on-demand renewal page of the service (the route its own Renew button uses). */
    public function renewUrl(): string
    {
        $path = Whmcs::routePath('service-renewals-service', $this->serviceId);
        return $path !== '' ? $path : 'index.php?rp=/service-renewals/' . $this->serviceId;
    }

    /** "#0f766e" / "#0F7" as given, anything else "" (it goes into a style attribute). */
    public static function color(string $v): string
    {
        $v = trim($v);
        return preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $v) === 1 ? strtolower($v) : '';
    }

    /** Months of the service's term, 0 for none (free, one time) or unknown. */
    public function months(): int
    {
        return self::CYCLE_MONTHS[strtolower(trim($this->cycle))] ?? 0;
    }
}

final class ClientView
{
    /** Inline SVG icons (no icon font in the client area), stroke-drawn in currentColor. */
    public const ICONS = [
        'tv' => '<rect x="2" y="7" width="20" height="14" rx="2"/><path d="M17 2l-5 5-5-5"/>',
        'list' => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
        'phone' => '<rect x="6" y="2" width="12" height="20" rx="2"/><path d="M11 18h2"/>',
        'box' => '<rect x="2" y="8" width="20" height="10" rx="2"/><path d="M6 13h.01M10 13h.01M15 13h4"/>',
        'mag' => '<rect x="3" y="12" width="18" height="8" rx="2"/><path d="M7 16h.01M12 4v8M8 8l4-4 4 4"/>',
        'copy' => '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
        'eye' => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'renew' => '<path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/>',
        'up' => '<path d="M12 19V5M5 12l7-7 7 7"/>',
        'invoice' => '<path d="M6 2h9l5 5v15H6z"/><path d="M14 2v6h6M9 13h8M9 17h8"/>',
        'alert' => '<path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/>',
        'lock' => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
    ];
    /** Days before the expiry when the term bar turns amber. */
    public const SOON_DAYS = 7;

    public static function icon(string $name): string
    {
        return '<svg class="iptvos-ca__i" viewBox="0 0 24 24" aria-hidden="true">' . (self::ICONS[$name] ?? '') . '</svg>';
    }

    /**
     * Provisioner::clientArea()'s data with the view added.
     *
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public static function build(array $raw, Lang $l, ClientContext $c, ?int $now = null): array
    {
        $now ??= time();
        $uid = 'iptvos' . $c->serviceId;
        $root = $c->webRoot === null ? 'modules/servers/iptvos' : $c->webRoot . '/modules/servers/iptvos';
        $view = $raw + [
            'uid' => $uid,
            'assets' => $root . '/assets',
            'version' => Module::VERSION,
            'accent' => $c->accent,
            'powered' => $c->powered,
            'icons' => array_combine(array_keys(self::ICONS), array_map([self::class, 'icon'], array_keys(self::ICONS))),
        ];
        if (Value::str($raw['error'] ?? null) !== '') {
            return $view;
        }

        $state = self::state($raw);
        $view['state'] = $state;
        $view['state_text'] = $l->t('client.state_' . ($state === 'suspended' && Value::str($raw['status'] ?? null) === 'banned' ? 'banned' : $state));
        $view += self::term($raw, $l, $c, $now);
        $conn = Value::int($raw['max_connections'] ?? null);
        $view['connections'] = $conn === 0 ? $l->t('client.unlimited') : (string) $conn;
        $view['kind_text'] = $l->t(Value::str($raw['kind'] ?? null) === 'mag' ? 'client.kind_mag' : 'client.kind_line');
        $view += self::actions($state, $c);
        $view['tabs'] = $state === 'suspended' || $state === 'expired' ? [] : self::tabs($raw, $l, $uid, $conn);
        $view['tab_first'] = $view['tabs'] === [] ? '' : $view['tabs'][0]['key'];
        // "Reset password": a POST with the session's token (iptvos_ResetPassword), not a link a page elsewhere could open
        $reset = $view['tabs'] !== [] && strtolower($c->whmcsStatus) === 'active' && Value::str($raw['kind'] ?? null) !== 'mag';
        $view['reset_url'] = $reset ? 'clientarea.php?action=productdetails&id=' . $c->serviceId . '&modop=custom&a=ResetPassword' : '';
        $view['reset_token'] = $reset ? Whmcs::token() : '';
        return $view;
    }

    /**
     * active | trial | suspended | expired | terminated: the pill and what the
     * page shows. A ban counts as suspended (the team's; the client can't lift it).
     *
     * @param array<string,mixed> $raw
     */
    public static function state(array $raw): string
    {
        $status = Value::str($raw['status'] ?? null);
        return match (true) {
            $status === 'suspended', $status === 'banned' => 'suspended',
            $status === 'active' && !empty($raw['expired']) => 'expired',
            $status === 'active' && !empty($raw['is_trial']) => 'trial',
            $status === 'active' => 'active',
            default => 'terminated',
        };
    }

    /**
     * The expiry: the date, "in N days" / "N days ago", and how much of the
     * term is used (the WHMCS billing cycle's length, else since the line was made).
     *
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public static function term(array $raw, Lang $l, ClientContext $c, int $now): array
    {
        $exp = strtotime(Value::str($raw['exp_date'] ?? null));
        if ($exp === false) {
            return ['expires_date' => $l->t('common.never'), 'expires_rel' => '', 'term_pct' => -1, 'term_class' => '', 'term_label' => ''];
        }
        $left = $exp - $now;
        if ($left <= 0) {
            $n = intdiv(-$left, 86400);
            $rel = $n === 0 ? $l->t('client.today') : ($n === 1 ? $l->t('client.day_ago') : $l->t('client.days_ago', ['n' => $n]));
        } else {
            $n = (int) ceil($left / 86400);
            $rel = $n === 1 ? $l->t('client.in_day') : $l->t('client.in_days', ['n' => $n]);
        }
        $months = $c->months();
        $created = strtotime(Value::str($raw['created_at'] ?? null));
        $length = $months > 0 ? (int) round($months * 30.44 * 86400) : ($created !== false ? $exp - $created : 0);
        $pct = $left <= 0 || $length <= 0 ? 100 : max(0, min(100, (int) round(100 * ($length - $left) / $length)));
        return [
            'expires_date' => self::date($exp, $c->dateFormat),
            'expires_rel' => $rel,
            'term_pct' => $pct,
            'term_class' => $left <= 0 ? 'over' : ($left <= self::SOON_DAYS * 86400 ? 'soon' : ''),
            'term_label' => $l->t('client.term_used', ['n' => $pct]),
        ];
    }

    /** A date in WHMCS' date format (General Settings › Localisation), else 2026-12-28. */
    public static function date(int $t, string $whmcsFormat = ''): string
    {
        $f = strtr(strtoupper(trim($whmcsFormat)), ['YYYY' => 'Y', 'MM' => 'm', 'DD' => 'd']);
        if (preg_match('/^[Ymd][.\/ -][Ymd][.\/ -][Ymd]$/', $f) !== 1 || count(array_unique(str_split(preg_replace('/[^Ymd]/', '', $f) ?? ''))) !== 3) {
            $f = 'Y-m-d';
        }
        return gmdate($f, $t);
    }

    /**
     * Renew, Upgrade and Pay invoice with WHMCS' own pages. An open invoice
     * comes first: paying it is the renewal. Renew (WHMCS' on-demand
     * renewal) only for an active service WHMCS offers it for (its on-demand
     * renewal settings and period), as WHMCS' own button.
     *
     * @return array<string,string>
     */
    public static function actions(string $state, ClientContext $c): array
    {
        $id = $c->serviceId;
        $active = strtolower($c->whmcsStatus) === 'active';
        return [
            'invoice_url' => $c->unpaidInvoiceId > 0 ? 'viewinvoice.php?id=' . $c->unpaidInvoiceId : '',
            'renew_url' => $c->unpaidInvoiceId === 0 && $active && $c->renewable ? $c->renewUrl() : '',
            'upgrade_url' => $c->upgradable && $active && $state !== 'expired' ? 'upgrade.php?type=package&id=' . $id : '',
            'support_url' => 'submitticket.php',
        ];
    }

    /**
     * An http(s) URL that is safe between double quotes in a shell command
     * (no quote, backslash, $, backtick, space or control character); "" otherwise.
     */
    public static function shellUrl(string $url): string
    {
        return preg_match('#^https?://[A-Za-z0-9.-]+(:\d+)?(/[^\x00-\x20\x7f"\'$`\\\\]*)?$#', $url) === 1 ? $url : '';
    }

    /**
     * The device tabs: line products get Smart TV, M3U, Android & iOS and
     * Enigma2; a MAG box one MAG tab. A tab without a value is left out.
     *
     * @param array<string,mixed> $raw
     * @return list<array<string,mixed>&array{key:string}>
     */
    public static function tabs(array $raw, Lang $l, string $uid, int $conn): array
    {
        $v = static fn (string $k): string => Value::str($raw[$k] ?? null);
        $field = static fn (string $key, string $label, string $value, bool $secret = false): array => ['id' => $uid . '-' . $key,
            'label' => $label, 'value' => $value, 'secret' => $secret, 'copy_label' => $l->t('client.copy_label', ['field' => $label])];
        $only = [self::class, 'filled'];
        $qr = $v('qr_svg');
        $tabs = [];
        if ($v('kind') === 'mag') {
            $tabs[] = ['key' => 'mag', 'icon' => self::icon('mag'), 'label' => $l->t('client.tab_mag'), 'lead' => $l->t('client.mag_lead'),
                'fields' => $only([$field('portal', $l->t('client.portal'), $v('portal'))]),
                'mac' => $v('mac_list'), 'steps' => [$l->t('client.mag_step')], 'qr' => $qr, 'qr_text' => $l->t('client.qr_mag')];
        } else {
            $login = static fn (string $p): array => $only([
                $field($p . 'srv', $l->t('client.server'), $v('server')),
                $field($p . 'usr', $l->t('client.username'), $v('username')),
                $field($p . 'pwd', $l->t('client.password'), $v('password'), true),
            ]);
            $steps = [$l->t('client.tv_step1'), $l->t('client.tv_step2')];
            if ($conn > 0) {
                $steps[] = $conn === 1 ? $l->t('client.tv_step3_one') : $l->t('client.tv_step3', ['n' => $conn]);
            }
            $xtream = $v('server') !== '' && $v('username') !== '';
            $tabs[] = ['key' => 'tv', 'icon' => self::icon('tv'), 'label' => $l->t('client.tab_tv'), 'lead' => $l->t('client.tv_lead'),
                'fields' => $xtream ? $login('') : [], 'login' => $xtream, 'steps' => $steps, 'qr' => '', 'qr_text' => ''];
            $tabs[] = ['key' => 'm3u', 'icon' => self::icon('list'), 'label' => $l->t('client.tab_m3u'), 'lead' => $l->t('client.m3u_lead'),
                'fields' => $only([$field('m3up', $l->t('client.m3u_plus'), $v('m3u_plus')), $field('m3u', $l->t('client.m3u'), $v('m3u'))]),
                'steps' => [], 'qr' => $qr, 'qr_text' => $l->t('client.qr_m3u')];
            $tabs[] = ['key' => 'mobile', 'icon' => self::icon('phone'), 'label' => $l->t('client.tab_mobile'), 'lead' => $l->t('client.mobile_lead'),
                'fields' => $xtream ? $login('m') : [], 'login' => $xtream, 'steps' => [], 'qr' => $qr, 'qr_text' => $l->t('client.qr_mobile')];
            // a shell command the client pastes into the box: only a plain http(s) URL goes in it
            $script = self::shellUrl($v('enigma2_script'));
            $tabs[] = ['key' => 'e2', 'icon' => self::icon('box'), 'label' => $l->t('client.tab_e2'), 'lead' => $l->t('client.e2_lead'),
                'fields' => $only([
                    $field('e2s', $l->t('client.e2_command'), $script !== '' ? 'wget -qO- "' . $script . '" | sh' : ''),
                    $field('e2u', $l->t('client.e2_link'), $v('enigma2')),
                ]), 'steps' => [], 'qr' => '', 'qr_text' => ''];
        }
        $out = [];
        foreach ($tabs as $t) {
            if ($t['fields'] === [] && $t['qr'] === '') {
                continue; // nothing to enter, nothing to scan
            }
            $out[] = $t + [
                'mac' => '',
                'login' => false,
                'tab_id' => $uid . '-tab-' . $t['key'],
                'panel_id' => $uid . '-panel-' . $t['key'],
                'no_password' => !empty($t['login']) && $v('password') === '' ? $l->t('client.no_password') : '',
            ];
        }
        return $out;
    }

    /**
     * The fields that have a value.
     *
     * @param list<array{id:string,label:string,value:string,secret:bool,copy_label:string}> $fields
     * @return list<array{id:string,label:string,value:string,secret:bool,copy_label:string}>
     */
    public static function filled(array $fields): array
    {
        return array_values(array_filter($fields, static fn (array $f): bool => $f['value'] !== ''));
    }
}
