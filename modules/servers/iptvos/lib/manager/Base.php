<?php
// What the addon's management pages share: typed rows from WHMCS' database,
// the addon's settings (tbladdonmodules), who may do what (WHMCS admin
// roles), the forms' CSRF token and HTML escaping.

declare(strict_types=1);

namespace IptvOs\Whmcs;

use Illuminate\Database\Query\Builder;

final class Db
{
    /** null = the clock; the tests put a time here. */
    public static ?\DateTimeImmutable $now = null;

    /** @return list<array<string,mixed>> */
    public static function rows(Builder $q): array
    {
        $out = [];
        foreach ($q->get() as $row) {
            $out[] = Value::map(get_object_vars($row));
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public static function row(Builder $q): ?array
    {
        $row = $q->first();
        return $row === null ? null : Value::map(get_object_vars($row));
    }

    public static function now(): \DateTimeImmutable
    {
        return self::$now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /** The time as the module's tables keep it (UTC). */
    public static function stamp(?\DateTimeImmutable $t = null): string
    {
        return ($t ?? self::now())->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}

/**
 * The addon's settings in tbladdonmodules (module "iptvos", "mgr_<name>"),
 * next to the fields WHMCS keeps there itself (access, version, the
 * client area's look). Unset ones have their default.
 */
final class ManagerSettings
{
    public const DEFAULTS = [
        'username_style' => 'whmcs',  // whmcs | random | email: new products' default
        'line_kind' => 'line',        // line | mag: new products' default
        'credit_alert' => '0',        // alert below this many credits (one decimal place); 0 = the panel's own threshold
        'alert_to' => 'system',       // the admins who get the alerts: system | account | support | none
        'schedule' => 'daily',        // reconciliation on WHMCS' daily cron: daily | off
        'expiry_tolerance' => '3',    // days the panel's expiry may differ from the due date
        'package_cache' => '10',      // minutes the panel's package list is kept
        'client_language' => '',      // "" = the client's own, else en | de | tr | fr | es
        'roles_fix' => '1',           // admin role ids that may run fixes and bulk actions (1 = Full Administrator)
        'roles_import' => '1',        // … that may import
    ];
    private const PREFIX = 'mgr_';
    private const STYLES = ['whmcs', 'random', 'email'];
    private const KINDS = ['line', 'mag'];
    private const ALERT_TO = ['system', 'account', 'support', 'none'];
    private const SCHEDULES = ['daily', 'off'];

    /** @param array<string,string> $values */
    private function __construct(private array $values)
    {
    }

    public static function load(): self
    {
        $values = [];
        try {
            foreach (Db::rows(\WHMCS\Database\Capsule::table('tbladdonmodules')->where('module', 'iptvos')) as $r) {
                $name = Value::str($r['setting'] ?? null);
                if (str_starts_with($name, self::PREFIX)) {
                    $values[substr($name, strlen(self::PREFIX))] = Value::str($r['value'] ?? null);
                }
            }
        } catch (\Throwable) {
            // no database: the defaults
        }
        return new self($values);
    }

    public function get(string $name): string
    {
        return $this->values[$name] ?? self::DEFAULTS[$name] ?? '';
    }

    public function int(string $name): int
    {
        return Value::int($this->get($name));
    }

    /** @return list<int> the role ids of a roles_* setting */
    public function roles(string $name): array
    {
        $out = [];
        foreach (explode(',', $this->get($name)) as $id) {
            if (ctype_digit(trim($id)) && (int) $id > 0) {
                $out[] = (int) $id;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Checks the settings form and keeps what is valid.
     *
     * @param array<string,mixed> $in the form (roles_fix / roles_import as lists of ids)
     * @return list<string> the names that were refused
     */
    public function update(array $in): array
    {
        $bad = [];
        $new = [];
        $pick = static function (string $name, array $allowed) use ($in, &$new, &$bad): void {
            $v = Value::str($in[$name] ?? null);
            in_array($v, $allowed, true) ? $new[$name] = $v : $bad[] = $name;
        };
        $pick('username_style', self::STYLES);
        $pick('line_kind', self::KINDS);
        $pick('alert_to', self::ALERT_TO);
        $pick('schedule', self::SCHEDULES);
        $pick('client_language', array_merge([''], Lang::CODES));
        // credits as the panel takes them: at most one decimal place (2.5)
        $alert = Credits::parse(Value::str($in['credit_alert'] ?? null));
        if ($alert !== null && $alert >= 0 && $alert <= 10000000) {
            $new['credit_alert'] = Credits::plain($alert);
        } else {
            $bad[] = 'credit_alert';
        }
        foreach (['expiry_tolerance' => [0, 60], 'package_cache' => [0, 1440]] as $name => [$lo, $hi]) {
            $v = trim(Value::str($in[$name] ?? null));
            if (ctype_digit($v) && (int) $v >= $lo && (int) $v <= $hi) {
                $new[$name] = (string) (int) $v;
            } else {
                $bad[] = $name;
            }
        }
        foreach (['roles_fix', 'roles_import'] as $name) {
            $ids = [];
            foreach (is_array($in[$name] ?? null) ? $in[$name] : [] as $id) {
                if (Value::int($id) > 0) {
                    $ids[] = Value::int($id);
                }
            }
            // Full Administrators always may: nobody can lock everybody out
            $ids = array_values(array_unique(array_merge([Roles::FULL_ADMIN], $ids)));
            sort($ids);
            $new[$name] = implode(',', $ids);
        }
        $this->save($new);
        return $bad;
    }

    /** @param array<string,string> $values */
    public function save(array $values): void
    {
        foreach ($values as $name => $value) {
            $this->values[$name] = $value;
            self::put(self::PREFIX . $name, $value);
        }
    }

    /** The addon's own state (last run, alerts sent): "mgr_state_<name>", JSON. */
    public static function state(string $name): mixed
    {
        try {
            $v = \WHMCS\Database\Capsule::table('tbladdonmodules')->where('module', 'iptvos')->where('setting', self::PREFIX . 'state_' . $name)->value('value');
        } catch (\Throwable) {
            return null;
        }
        return is_string($v) && $v !== '' ? json_decode($v, true) : null;
    }

    public static function setState(string $name, mixed $value): void
    {
        self::put(self::PREFIX . 'state_' . $name, (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function put(string $setting, string $value): void
    {
        $q = static fn () => \WHMCS\Database\Capsule::table('tbladdonmodules')->where('module', 'iptvos')->where('setting', $setting);
        if ($q()->count() > 0) {
            $q()->update(['value' => $value]);
        } else {
            \WHMCS\Database\Capsule::table('tbladdonmodules')->insert(['module' => 'iptvos', 'setting' => $setting, 'value' => $value]);
        }
    }
}

/**
 * Who may do what. Seeing the addon is WHMCS' own Access Control (Addon
 * Modules › IPTV OS Manager, the setting "access"); running fixes and bulk
 * actions and importing are the addon's settings. Full Administrators (role
 * 1, WHMCS' built-in role) always may, and only they change the settings.
 */
final class Roles
{
    public const FULL_ADMIN = 1;

    /** The role of a WHMCS admin, 0 when unknown. */
    public static function of(int $adminId): int
    {
        if ($adminId <= 0) {
            return 0;
        }
        try {
            return Value::int(\WHMCS\Database\Capsule::table('tbladmins')->where('id', $adminId)->value('roleid'));
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @return array<int,string> id → name */
    public static function all(): array
    {
        $out = [];
        try {
            foreach (Db::rows(\WHMCS\Database\Capsule::table('tbladminroles')->orderBy('id')) as $r) {
                $out[Value::int($r['id'] ?? null)] = Value::str($r['name'] ?? null);
            }
        } catch (\Throwable) {
            // no database: none
        }
        return $out;
    }

    /** The roles WHMCS lets see the addon (Access Control). */
    public static function canSee(int $role): bool
    {
        if ($role === self::FULL_ADMIN) {
            return true;
        }
        try {
            $access = Value::str(\WHMCS\Database\Capsule::table('tbladdonmodules')->where('module', 'iptvos')->where('setting', 'access')->value('value'));
        } catch (\Throwable) {
            return false;
        }
        return $role > 0 && in_array((string) $role, array_map('trim', explode(',', $access)), true);
    }

    /** $what: fix | import | settings */
    public static function may(ManagerSettings $s, string $what, int $role): bool
    {
        if ($role === self::FULL_ADMIN) {
            return true;
        }
        return match ($what) {
            'fix' => in_array($role, $s->roles('roles_fix'), true),
            'import' => in_array($role, $s->roles('roles_import'), true),
            default => false,
        };
    }
}

/**
 * The addon forms' CSRF token: a random one per admin session, checked with
 * hash_equals on every POST. The form also carries WHMCS' own token, for
 * WHMCS' own check of admin POSTs.
 */
final class Csrf
{
    private const KEY = 'iptvos_csrf';

    public static function token(): string
    {
        if (!isset($_SESSION)) {
            $_SESSION = [];
        }
        $t = Value::str($_SESSION[self::KEY] ?? null);
        if (strlen($t) !== 64) {
            $t = bin2hex(random_bytes(32));
            $_SESSION[self::KEY] = $t;
        }
        return $t;
    }

    /** The hidden fields of a POST form. */
    public static function fields(): string
    {
        $out = '<input type="hidden" name="iptvos_csrf" value="' . self::token() . '">';
        if (function_exists('generate_token')) {
            $out .= '<input type="hidden" name="token" value="' . Html::e(\generate_token('plain')) . '">';
        }
        return $out;
    }

    /** @param array<string,mixed> $post */
    public static function valid(array $post): bool
    {
        $want = isset($_SESSION) ? Value::str($_SESSION[self::KEY] ?? null) : '';
        $got = Value::str($post[self::KEY] ?? null);
        return strlen($want) === 64 && hash_equals($want, $got);
    }
}

final class Html
{
    public static function e(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    }

    /** A status chip: ok | warn | danger | info | neutral. */
    public static function chip(string $tone, string $text, bool $plain = false, string $title = ''): string
    {
        return '<span class="iptvos-chip iptvos-chip--' . self::e($tone) . ($plain ? ' iptvos-chip--plain' : '') . '"'
            . ($title !== '' ? ' title="' . self::e($title) . '"' : '') . '>' . self::e($text) . '</span>';
    }

    /** @param array<string,string|int> $query */
    public static function link(string $base, array $query): string
    {
        return $base . (str_contains($base, '?') ? '&' : '?') . http_build_query($query);
    }

    /** WHMCS' admin folder ($customadminpath in configuration.php, else "admin"). */
    public static function adminFolder(): string
    {
        $p = trim(Value::str($GLOBALS['customadminpath'] ?? null), '/');
        return $p !== '' && preg_match('~^[A-Za-z0-9_.-]+$~', $p) ? $p : 'admin';
    }

    /** "2026-11-29 03:00:00" (UTC) in the admin's words: "today 03:00", "28 Nov 03:00". */
    public static function when(string $stamp, ?\DateTimeImmutable $now = null): string
    {
        $t = date_create_immutable($stamp, new \DateTimeZone('UTC'));
        if ($stamp === '' || $t === false) {
            return '–';
        }
        $now ??= Db::now();
        if ($t->format('Y-m-d') === $now->format('Y-m-d')) {
            return $t->format('H:i');
        }
        return $t->format($t->format('Y') === $now->format('Y') ? 'j M H:i' : 'j M Y');
    }
}
