<?php
// The module's update notice. Its source is the panel the module talks to,
// never the vendor: ping's whmcs_module tells the version that panel ships.
// Every ping the module makes anyway (Test Connection, the service tab) is
// recorded, the widget and the addon ask a panel only when its answer is
// older than 12 hours, and the answers are kept in WHMCS' settings.

declare(strict_types=1);

namespace IptvOs\Whmcs;

/** Ping's whmcs_module: the module a panel ships. */
final class ModuleRelease
{
    /** @param list<string> $changelog */
    public function __construct(
        public readonly string $version,
        public readonly string $file,
        public readonly int $size,
        public readonly string $sha256,
        public readonly array $changelog = [],
        public readonly int $minApiVersion = 1,
        /** The sha256sum line of the zip, signed with the release key; null: unsigned. */
        public readonly ?string $sums = null,
        public readonly ?string $signature = null,
    ) {
    }

    /** From ping's whmcs_module (or the cache's copy); null for none or one that makes no sense. */
    public static function from(mixed $v): ?self
    {
        $m = Value::map($v);
        $version = Value::str($m['version'] ?? null);
        $file = Value::str($m['file'] ?? null);
        $sha = strtolower(Value::str($m['sha256'] ?? null));
        if (!Updates::isVersion($version) || $file !== 'iptvos-whmcs-' . $version . '.zip' || !preg_match('/^[0-9a-f]{64}$/', $sha)) {
            return null;
        }
        $sums = $m['sha256sums'] ?? null;
        $sig = $m['signature'] ?? null;
        return new self(
            $version,
            $file,
            Value::int($m['size'] ?? null),
            $sha,
            array_slice(Value::strings($m['changelog'] ?? null), 0, 50),
            max(1, Value::int($m['min_api_version'] ?? null, 1)),
            is_string($sums) && is_string($sig) ? $sums : null,
            is_string($sums) && is_string($sig) ? $sig : null,
        );
    }

    /** @return array<string,mixed> as in ping */
    public function toArray(): array
    {
        return [
            'version' => $this->version, 'file' => $this->file, 'size' => $this->size, 'sha256' => $this->sha256,
            'changelog' => $this->changelog, 'min_api_version' => $this->minApiVersion,
            'sha256sums' => $this->sums, 'signature' => $this->signature,
        ];
    }

    public function signed(): bool
    {
        return $this->sums !== null && $this->signature !== null;
    }
}

/** What one panel answered last. */
final class PanelState
{
    public function __construct(
        public readonly int $serverId,
        public readonly int $checkedAt,
        public readonly int $apiVersion,
        public readonly ?ModuleRelease $release,
        /** Why the last check failed ("" = it did not). */
        public readonly string $error = '',
    ) {
    }
}

/** A newer module than this one, and the panel that ships it. */
final class Available
{
    public function __construct(
        public readonly int $serverId,
        public readonly ModuleRelease $release,
        /** The panel's api_version. */
        public readonly int $apiVersion,
    ) {
    }

    /** The new module needs a newer panel API than its panel speaks. */
    public function panelFirst(): bool
    {
        return $this->release->minApiVersion > $this->apiVersion;
    }
}

/** An IPTV OS server in WHMCS, as $params of a module call would have it. */
final class PanelServer
{
    /** @param array<string,mixed> $params serverhostname, serversecure, serverport, serveraccesshash, serverpassword */
    public function __construct(public readonly int $id, public readonly string $name, public readonly array $params)
    {
    }

    /**
     * WHMCS' IPTV OS servers that are not disabled, the password decrypted.
     *
     * @return list<self>
     */
    public static function all(): array
    {
        $out = [];
        try {
            $rows = \WHMCS\Database\Capsule::table('tblservers')->where('type', 'iptvos')->where('disabled', 0)->get();
        } catch (\Throwable) {
            return [];
        }
        foreach ($rows as $row) {
            $r = Value::map(get_object_vars($row));
            $password = '';
            if (trim(Value::str($r['accesshash'] ?? null)) === '' && Value::str($r['password'] ?? null) !== '' && function_exists('localAPI')) {
                $password = Value::str(Value::map(\localAPI('DecryptPassword', ['password2' => Value::str($r['password'])]))['password'] ?? null);
            }
            $out[] = new self(Value::int($r['id'] ?? null), Value::str($r['name'] ?? null), [
                'serverid' => Value::int($r['id'] ?? null),
                'serverhostname' => Value::str($r['hostname'] ?? null) !== '' ? Value::str($r['hostname'] ?? null) : Value::str($r['ipaddress'] ?? null),
                'serversecure' => Value::bool($r['secure'] ?? null),
                'serverport' => Value::str($r['port'] ?? null),
                'serveraccesshash' => Value::str($r['accesshash'] ?? null),
                'serverpassword' => $password,
            ]);
        }
        return $out;
    }
}

final class Updates
{
    /** The setting (tblconfiguration) with the panels' answers, JSON. */
    public const SETTING = 'IptvOsModuleUpdates';
    /** The version the admins were e-mailed about last. */
    public const MAILED = 'IptvOsModuleUpdateMailed';
    /** A panel is asked at most this often (seconds). */
    public const TTL = 43200;

    /** @var array<int,PanelState> */
    private array $states = [];
    /** @var callable():int */
    private $clock;

    /** @param callable():int|null $clock unix time */
    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
        $raw = json_decode(Whmcs::setting(self::SETTING), true);
        foreach (Value::maps(is_array($raw) ? array_values($raw) : null) as $s) {
            $id = Value::int($s['server'] ?? null);
            if ($id > 0) {
                $this->states[$id] = new PanelState($id, Value::int($s['at'] ?? null), Value::int($s['api'] ?? null), ModuleRelease::from($s['module'] ?? null), Value::str($s['error'] ?? null));
            }
        }
    }

    /** "1.0.0" or "1.1.0-beta.1". */
    public static function isVersion(string $v): bool
    {
        return preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?$/', $v) === 1;
    }

    /** Whether $a is newer than $b ("1.1.0-beta.1" is older than "1.1.0"). */
    public static function newer(string $a, string $b): bool
    {
        return self::isVersion($a) && version_compare($a, $b, '>');
    }

    public function state(int $serverId): ?PanelState
    {
        return $this->states[$serverId] ?? null;
    }

    /**
     * A ping's answer of the server.
     *
     * @param array<string,mixed> $ping
     */
    public function record(int $serverId, array $ping): void
    {
        if ($serverId <= 0 || $ping === []) {
            return;
        }
        $new = new PanelState($serverId, ($this->clock)(), Value::int($ping['api_version'] ?? null), ModuleRelease::from($ping['whmcs_module'] ?? null));
        $old = $this->states[$serverId] ?? null;
        $this->states[$serverId] = $new;
        // the service tab pings on every view: the same answer is written at most hourly
        if ($old !== null && $old->error === '' && $old->apiVersion === $new->apiVersion && $old->release?->toArray() === $new->release?->toArray()
            && $new->checkedAt - $old->checkedAt < 3600 && $new->checkedAt >= $old->checkedAt) {
            $this->states[$serverId] = $old;
            return;
        }
        $this->save();
    }

    /** A check that got no answer: the last answer stays, the panel is not asked again for 12 hours. */
    public function failed(int $serverId, string $error): void
    {
        if ($serverId <= 0) {
            return;
        }
        $old = $this->states[$serverId] ?? null;
        $this->states[$serverId] = new PanelState($serverId, ($this->clock)(), $old !== null ? $old->apiVersion : 0, $old?->release, $error !== '' ? $error : 'error');
        $this->save();
    }

    public function due(int $serverId): bool
    {
        $s = $this->states[$serverId] ?? null;
        return $s === null || ($this->clock)() - $s->checkedAt >= self::TTL || $s->checkedAt > ($this->clock)();
    }

    /**
     * Asks every server whose answer is older than 12 hours (all with
     * $force) and forgets servers WHMCS no longer has.
     *
     * @param list<PanelServer> $servers
     * @param callable(PanelServer):Client $client
     */
    public function refresh(array $servers, callable $client, bool $force = false): void
    {
        $ids = array_map(static fn (PanelServer $s): int => $s->id, $servers);
        $gone = array_diff(array_keys($this->states), $ids);
        foreach ($gone as $id) {
            unset($this->states[$id]);
        }
        if ($gone !== []) {
            $this->save();
        }
        foreach ($servers as $s) {
            if (!$force && !$this->due($s->id)) {
                continue;
            }
            try {
                $this->record($s->id, $client($s)->ping());
            } catch (ApiError $e) {
                $this->failed($s->id, $e->forWhmcs());
            }
        }
    }

    /** The newest module above $installed that a panel ships, null when there is none. */
    public function available(string $installed = Module::VERSION, ?int $serverId = null): ?Available
    {
        $best = null;
        foreach ($this->states as $s) {
            if ($s->release === null || ($serverId !== null && $s->serverId !== $serverId) || !self::newer($s->release->version, $installed)) {
                continue;
            }
            if ($best === null || self::newer($s->release->version, $best->release->version)
                || ($s->release->version === $best->release->version && $best->panelFirst() && $s->release->minApiVersion <= $s->apiVersion)) {
                $best = new Available($s->serverId, $s->release, $s->apiVersion);
            }
        }
        return $best;
    }

    /** The newest check's failure, "" when the last checks answered. */
    public function lastError(): string
    {
        $at = -1;
        $error = '';
        foreach ($this->states as $s) {
            if ($s->checkedAt >= $at) {
                $at = $s->checkedAt;
                $error = $s->error;
            }
        }
        return $error;
    }

    public function checked(): bool
    {
        return $this->states !== [];
    }

    private function save(): void
    {
        $out = [];
        foreach ($this->states as $s) {
            $out[] = ['server' => $s->serverId, 'at' => $s->checkedAt, 'api' => $s->apiVersion, 'module' => $s->release?->toArray(), 'error' => mb_substr($s->error, 0, 500)];
        }
        Whmcs::saveSetting(self::SETTING, (string) json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
