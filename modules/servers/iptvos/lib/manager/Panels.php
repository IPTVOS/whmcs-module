<?php
// The panels the addon manages: every WHMCS server of the module "iptvos",
// its API client, and its health (reachable, latency, API version, the key's
// scopes and allow-list, credits) – checked live and kept a few minutes in
// mod_iptvos_panels, so the dashboard and the widget stay fast.

declare(strict_types=1);

namespace IptvOs\Whmcs;

/** A WHMCS server of the module: one IPTV OS panel and its API key. */
final class Panel
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $base,
        public readonly string $key,
        public readonly bool $disabled = false,
        /** The key is in Access Hash, which WHMCS keeps unencrypted (Password is encrypted). */
        public readonly bool $keyInAccessHash = false,
    ) {
    }

    /** The panel's host for the tables ("panel.example.net"). */
    public function host(): string
    {
        $h = parse_url($this->base, PHP_URL_HOST);
        return is_string($h) && $h !== '' ? $h : $this->base;
    }

    /** The server's name in WHMCS, else its host. */
    public function label(): string
    {
        return $this->name !== '' ? $this->name : $this->host();
    }
}

final class Panels
{
    /** @return list<Panel> by name */
    public static function all(): array
    {
        $out = [];
        try {
            foreach (Db::rows(\WHMCS\Database\Capsule::table('tblservers')->where('type', 'iptvos')->orderBy('name')) as $r) {
                $out[] = self::panel($r);
            }
        } catch (\Throwable) {
            // no database: none
        }
        return $out;
    }

    public static function find(int $id): ?Panel
    {
        foreach (self::all() as $p) {
            if ($p->id === $id) {
                return $p;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $r a tblservers row */
    private static function panel(array $r): Panel
    {
        $key = trim(Value::str($r['accesshash'] ?? null));
        if ($key === '' && Value::str($r['password'] ?? null) !== '') {
            // WHMCS keeps the server password encrypted
            $key = trim(Value::str(Value::map(\localAPI('DecryptPassword', ['password2' => Value::str($r['password'])]))['password'] ?? null));
        }
        $secure = $r['secure'] ?? null;
        $host = Value::str($r['hostname'] ?? null);
        if ($host === '') {
            $host = Value::str($r['ipaddress'] ?? null);
        }
        return new Panel(
            Value::int($r['id'] ?? null),
            Value::str($r['name'] ?? null),
            Client::baseUrl($host, Value::bool($secure), Value::str($r['port'] ?? null)), // secure: "on" or ""
            $key,
            Value::bool($r['disabled'] ?? null),
            trim(Value::str($r['accesshash'] ?? null)) !== '',
        );
    }

    public static function client(Panel $p, ?Lang $lang = null, int $retries = 2): Client
    {
        $log = static function (string $action, string $request, string $response, array $secrets): void {
            if (function_exists('logModuleCall')) {
                $replace = [];
                foreach ($secrets as $secret) {
                    if (is_string($secret) && strlen($secret) >= 4) {
                        $replace[] = $secret;
                    }
                }
                \logModuleCall('iptvos', 'manager:' . $action, $request, $response, '', $replace);
            }
        };
        return new Client($p->base, $p->key, Module::$transport ?? new CurlTransport(), $log, retries: $retries, lang: $lang);
    }
}

/** A panel's health: one ping and one credits call. */
final class Health
{
    public const TABLE = 'mod_iptvos_panels';
    /** What the module needs of a key (the WHMCS preset). */
    public const NEEDED = ['lines:read', 'lines:write', 'packages:read', 'credits:read'];
    /** What the addon uses when the key has it: Open in panel, the setup wizard. */
    public const OPTIONAL = ['panel:login', 'storefront:write'];
    /** Kept this many seconds, then checked again. */
    public const MAX_AGE = 300;

    /**
     * @param callable():float|null $clock seconds (microtime)
     * @return array<string,mixed>
     */
    public static function check(Panel $p, Client $c, ?callable $clock = null): array
    {
        $clock ??= static fn (): float => microtime(true);
        $h = [
            'server_id' => $p->id, 'ok' => false, 'error' => '', 'error_code' => '', 'latency_ms' => 0,
            'api_version' => 0, 'panel_version' => '', 'account' => '', 'role' => '', 'scopes' => [],
            'missing_scopes' => [], 'extra_scopes' => [], 'allowed_ips' => [], 'client_ip' => '',
            'credits' => null, 'credits_low_at' => 0, 'checked_at' => Db::stamp(),
        ];
        $start = $clock();
        try {
            $ping = $c->ping();
            $h['latency_ms'] = (int) round(($clock() - $start) * 1000);
            // the update notice learns of a new module version here too (the dashboard's Test, not only a service tab)
            (new Updates())->record($p->id, $ping);
            $scopes = Value::strings($ping['scopes'] ?? null);
            $h['api_version'] = Value::int($ping['api_version'] ?? null);
            $h['panel_version'] = Value::str($ping['panel_version'] ?? null);
            $h['account'] = Value::str($ping['username'] ?? null);
            $h['role'] = Value::str($ping['role'] ?? null);
            $h['scopes'] = $scopes;
            $h['allowed_ips'] = Value::strings($ping['allowed_ips'] ?? null);
            $h['client_ip'] = Value::str($ping['client_ip'] ?? null);
            $admin = in_array('account:admin', $scopes, true);
            $h['missing_scopes'] = $admin ? [] : array_values(array_diff(self::NEEDED, $scopes));
            $h['extra_scopes'] = array_values(array_diff($scopes, self::NEEDED, self::OPTIONAL));
            if (in_array('credits:read', $scopes, true) || $admin) {
                $cr = $c->credits();
                $h['credits'] = ($cr['credits'] ?? null) === null ? null : Credits::of($cr['credits']);
                $h['credits_low_at'] = Credits::of($cr['credits_low_at'] ?? null);
            } elseif (($ping['credits'] ?? null) !== null) {
                $h['credits'] = Credits::of($ping['credits']);
            }
            $h['ok'] = true;
        } catch (ApiError $e) {
            $h['latency_ms'] = (int) round(($clock() - $start) * 1000);
            $h['error'] = $e->getMessage();
            $h['error_code'] = $e->errorCode;
        }
        return $h;
    }

    /**
     * The kept health, checked again when older than MAX_AGE (or $fresh).
     *
     * @return array<string,mixed>
     */
    public static function of(Panel $p, bool $fresh = false, ?Client $c = null): array
    {
        if (!$fresh) {
            $kept = self::kept($p->id);
            if ($kept !== null) {
                $at = date_create_immutable(Value::str($kept['checked_at'] ?? null), new \DateTimeZone('UTC'));
                if ($at !== false && Db::now()->getTimestamp() - $at->getTimestamp() < self::MAX_AGE) {
                    return $kept;
                }
            }
        }
        $h = self::check($p, $c ?? Panels::client($p, retries: 0));
        self::keep($p->id, $h);
        return $h;
    }

    /** @return array<string,mixed>|null */
    public static function kept(int $serverId): ?array
    {
        try {
            $raw = \WHMCS\Database\Capsule::table(self::TABLE)->where('server_id', $serverId)->value('data');
        } catch (\Throwable) {
            return null;
        }
        $v = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($v) ? Value::map($v) : null;
    }

    /** @param array<string,mixed> $h */
    public static function keep(int $serverId, array $h): void
    {
        try {
            $row = ['checked_at' => Value::str($h['checked_at'] ?? null, Db::stamp()), 'data' => (string) json_encode($h, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)];
            $q = static fn () => \WHMCS\Database\Capsule::table(self::TABLE)->where('server_id', $serverId);
            if ($q()->count() > 0) {
                $q()->update($row);
            } else {
                \WHMCS\Database\Capsule::table(self::TABLE)->insert(['server_id' => $serverId] + $row);
            }
        } catch (\Throwable) {
            // no table (yet): not kept
        }
    }

    /**
     * The credit balance the alert starts below: the addon's setting, else the panel's own.
     *
     * @param array<string,mixed> $h
     */
    public static function threshold(ManagerSettings $s, array $h): float
    {
        $own = Credits::of($s->get('credit_alert'));
        return $own > 0 ? $own : Credits::of($h['credits_low_at'] ?? null);
    }

    /** @param array<string,mixed> $h */
    public static function low(ManagerSettings $s, array $h): bool
    {
        $credits = $h['credits'] ?? null;
        $at = self::threshold($s, $h);
        return $credits !== null && $at > 0 && Credits::of($credits) < $at;
    }

    /**
     * The panel's last failed module calls (activity), newest first.
     *
     * @return list<array<string,mixed>>
     */
    public static function lastErrors(int $serverId, int $n = 3, int $days = 7): array
    {
        try {
            return Db::rows(\WHMCS\Database\Capsule::table(Activity::TABLE)
                ->where('server_id', $serverId)->where('result', 'error')
                ->where('created_at', '>=', Db::stamp(Db::now()->modify('-' . $days . ' days')))
                ->orderBy('id', 'desc')->limit($n));
        } catch (\Throwable) {
            return [];
        }
    }
}
