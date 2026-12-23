<?php
// The module's functions without WHMCS: each takes the Service, talks to the
// panel through the Client and keeps its state in the Store. They answer
// "success" or the error WHMCS shows, as WHMCS' module functions do.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Provisioner
{
    private const USERNAME = '/^[a-zA-Z0-9_.@-]{1,64}$/';
    private const PASSWORD_CHARS = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** @var callable():int */
    private $clock;
    private Lang $lang;
    /**
     * The panel's last ping answer (Test Connection, the service tab), [] before
     * one: its whmcs_module is the update notice's (Updates).
     *
     * @var array<string,mixed>
     */
    public array $lastPing = [];

    /** @param callable():int|null $clock unix time, the Idempotency-Key without an invoice */
    public function __construct(
        private Client $client,
        private Store $store,
        /** Makes the random usernames: the same for a service on every retry. */
        private string $secret,
        ?callable $clock = null,
        ?Lang $lang = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
        $this->lang = $lang ?? Lang::get('en');
    }

    /** What the last successful call adds to its activity ("" = nothing), e.g. a renewal answered again. */
    public string $note = '';

    public function client(): Client
    {
        return $this->client;
    }

    /** whmcs:<serviceid>:<action>:<invoiceid|ts> */
    public function idempotencyKey(Service $s, string $action, ?int $invoiceId = null): string
    {
        return 'whmcs:' . $s->id . ':' . $action . ':' . ($invoiceId ?? ($this->clock)());
    }

    /** @return array{success:bool,error:string} */
    public function testConnection(): array
    {
        try {
            $p = $this->lastPing = $this->client->ping();
        } catch (ApiError $e) {
            return ['success' => false, 'error' => $e->forWhmcs()];
        }
        $api = Value::int($p['api_version'] ?? null);
        if ($api < Module::MIN_API_VERSION) {
            return ['success' => false, 'error' => $this->lang->t('test.api_old', ['api' => $api, 'need' => Module::MIN_API_VERSION])];
        }
        $scopes = Value::strings($p['scopes'] ?? null);
        $missing = array_values(array_diff(['lines:read', 'lines:write', 'packages:read'], $scopes));
        if ($missing !== [] && !in_array('account:admin', $scopes, true)) {
            return ['success' => false, 'error' => $this->lang->t('test.scopes', ['scopes' => implode(', ', $missing)])];
        }
        return ['success' => true, 'error' => ''];
    }

    /**
     * The packages for the product's dropdowns: id → label (PHP makes the
     * ids int keys).
     *
     * @return array<int|string,string>
     */
    public function packageOptions(bool $withNone): array
    {
        $l = $this->lang;
        $out = $withNone ? ['0' => $l->t('pkg.as_package')] : [];
        foreach ($this->client->packages() as $p) {
            if (empty($p['enabled'])) {
                continue;
            }
            $conn = Value::int($p['max_connections'] ?? null);
            $trial = !empty($p['is_trial']);
            $len = $trial && ($p['trial_hours'] ?? null) !== null
                ? $l->t('pkg.trial_hours', ['hours' => Value::int($p['trial_hours'])])
                : $l->t($trial ? 'pkg.days_trial' : 'pkg.days', ['days' => Value::int($p['duration_days'] ?? null)]);
            $out[Value::str($p['id'] ?? null)] = $l->t('pkg.option', [
                'name' => Value::str($p['name'] ?? null),
                'length' => $len,
                'connections' => $conn === 0 ? $l->t('pkg.conn_unlimited') : ($conn === 1 ? $l->t('pkg.conn_one') : $l->t('pkg.conn_n', ['n' => $conn])),
                'credits' => Credits::format($p['credits'] ?? null),
            ]);
        }
        return $out;
    }

    public function create(Service $s): string
    {
        try {
            $existing = $this->store->lineId($s->id);
            if ($existing !== null) {
                try {
                    $this->client->getLine($existing);
                    return 'success'; // made before: an answer that got lost
                } catch (ApiError $e) {
                    if ($e->errorCode !== 'not_found') {
                        throw $e;
                    }
                    $this->store->saveLineId($s->id, null);
                }
            }
            $package = $s->settings->packageFor($s->cycle);
            if ($package <= 0) {
                return $this->lang->t('err.no_package');
            }
            $body = [
                'package_id' => $package,
                'kind' => $s->settings->kind,
                'external_ref' => $s->externalRef(),
                'notes' => 'WHMCS service #' . $s->id,
            ];
            $password = '';
            if ($s->settings->kind === 'mag') {
                $mac = self::mac($s->mac);
                if ($mac === '') {
                    return $this->lang->t('err.mac');
                }
                $body['mac'] = $mac;
            } else {
                $username = $this->username($s);
                if (!preg_match(self::USERNAME, $username)) {
                    return $this->lang->t('err.username', ['username' => $username]);
                }
                $password = self::validPassword($s->password) ? $s->password : self::randomPassword();
                // saved first: a retry of this call sends the same request
                if ($username !== $s->username || $password !== $s->password) {
                    $this->store->saveCredentials($s->id, $username, $password);
                }
                $body['username'] = $username;
                $body['password'] = $password;
            }
            $key = $this->idempotencyKey($s, 'create');
            try {
                $line = $this->client->createLine($body, $key);
            } catch (ApiError $e) {
                if ($e->errorCode !== 'username_taken' && $e->errorCode !== 'external_ref_taken') {
                    throw $e;
                }
                // made by an earlier try whose answer was lost (a new key: Module
                // Create again, the key's 48 hours over): adopt it. The panel
                // reports the taken username before the taken external_ref.
                $line = $this->findByRef($s);
                if ($line === null && $e->errorCode === 'username_taken' && $s->settings->usernameStyle === 'email') {
                    // nothing was kept for the key: it may carry the other name
                    $body['username'] = substr(Value::str($body['username'] ?? null), 0, 50) . '.' . $s->id;
                    $this->store->saveCredentials($s->id, $body['username'], $password);
                    $line = $this->client->createLine($body, $key);
                }
                if ($line === null) {
                    throw $e;
                }
            }
            $this->store->saveLineId($s->id, Value::int($line['id'] ?? null));
            $username = Value::str($line['username'] ?? null);
            if ($username !== '' && $username !== ($body['username'] ?? null)) {
                $this->store->saveCredentials($s->id, $username, $password !== '' ? $password : $s->password);
            }
            return 'success';
        } catch (ApiError $e) {
            return $e->forWhmcs();
        }
    }

    public function suspend(Service $s): string
    {
        return $this->withLine($s, function (int $id) use ($s): string {
            $this->client->suspend($id, $s->suspendReason, $this->idempotencyKey($s, 'suspend'));
            return 'success';
        });
    }

    public function unsuspend(Service $s): string
    {
        return $this->withLine($s, function (int $id) use ($s): string {
            $this->client->unsuspend($id, $this->idempotencyKey($s, 'unsuspend'));
            return 'success';
        });
    }

    public function terminate(Service $s): string
    {
        try {
            $id = $this->lineId($s);
            if ($id === null) {
                return 'success'; // no line in the panel (anymore)
            }
            try {
                $this->client->deleteLine($id, $this->idempotencyKey($s, 'terminate'));
            } catch (ApiError $e) {
                if ($e->errorCode !== 'not_found') {
                    throw $e;
                }
            }
            $this->store->saveLineId($s->id, null);
            return 'success';
        } catch (ApiError $e) {
            return $e->forWhmcs();
        }
    }

    /**
     * One renewal per paid invoice: the key carries the invoice, so a second
     * Renew of the same invoice (a retry, a click) neither charges nor
     * extends. It is a success – the line is renewed for the invoice, once –
     * with a note in the activity: an error would keep WHMCS' module queue
     * entry of a Renew whose answer was lost open for ever.
     */
    public function renew(Service $s): string
    {
        if ($s->settings->trial) {
            return $this->lang->t('err.trial_renew');
        }
        return $this->withLine($s, function (int $id) use ($s): string {
            $package = $s->settings->packageFor($s->cycle);
            $invoice = $this->store->paidInvoiceId($s->id);
            $this->client->renew($id, $package > 0 ? $package : null, $this->idempotencyKey($s, 'renew', $invoice));
            if ($this->client->replayed && $invoice !== null) {
                $this->note = $this->lang->t('err.renewed', ['invoice' => $invoice]);
            }
            return 'success';
        });
    }

    public function changePackage(Service $s): string
    {
        return $this->withLine($s, function (int $id) use ($s): string {
            $package = $s->settings->packageFor($s->cycle);
            if ($package <= 0) {
                return $this->lang->t('err.no_package');
            }
            $this->client->changePackage($id, $package, $this->idempotencyKey($s, 'change-package'));
            return 'success';
        });
    }

    public function changePassword(Service $s): string
    {
        if (!self::validPassword($s->password)) {
            return $this->lang->t('err.password');
        }
        return $this->withLine($s, function (int $id) use ($s): string {
            $this->client->setPassword($id, $s->password, $this->idempotencyKey($s, 'password'));
            return 'success';
        });
    }

    /** The client area's "Reset password": a new one in the panel and in WHMCS. */
    public function resetPassword(Service $s): string
    {
        return $this->withLine($s, function (int $id) use ($s): string {
            $password = self::randomPassword();
            $line = $this->client->setPassword($id, $password, $this->idempotencyKey($s, 'password'));
            $this->store->saveCredentials($s->id, Value::str($line['username'] ?? null, $s->username), $password);
            return 'success';
        });
    }

    /** "Sync from panel": finds the line again (by its external_ref) and takes its username. */
    public function sync(Service $s): string
    {
        try {
            $id = $this->store->lineId($s->id);
            $line = null;
            if ($id !== null) {
                try {
                    $line = $this->client->getLine($id);
                } catch (ApiError $e) {
                    if ($e->errorCode !== 'not_found') {
                        throw $e;
                    }
                }
            }
            $line ??= $this->findByRef($s);
            if ($line === null) {
                $this->store->saveLineId($s->id, null);
                return $this->lang->t('err.no_line_ref', ['ref' => $s->externalRef()]);
            }
            $this->store->saveLineId($s->id, Value::int($line['id'] ?? null));
            $username = Value::str($line['username'] ?? null);
            if ($username !== '' && $username !== $s->username) {
                $this->store->saveCredentials($s->id, $username, $s->password);
            }
            return 'success';
        } catch (ApiError $e) {
            return $e->forWhmcs();
        }
    }

    /**
     * The client area's data: the line and its access (or an error).
     *
     * @return array<string,mixed>
     */
    public function clientArea(Service $s): array
    {
        try {
            $id = $this->lineId($s);
            if ($id === null) {
                return ['error' => $this->lang->t('client.not_ready')];
            }
            $line = $this->client->getLine($id);
            $a = $this->client->access($id);
        } catch (ApiError $e) {
            return ['error' => $e->getMessage()];
        }
        $status = Value::str($line['status'] ?? null);
        $expired = !empty($line['expired']);
        $kind = Value::str($a['kind'] ?? $line['kind'] ?? null, 'line');
        $portal = Value::str($a['portal'] ?? $a['portal_shared'] ?? null);
        $m3u = Value::str($a['m3u'] ?? null);
        $m3uPlus = Value::str($a['m3u_plus'] ?? null);
        $macs = Value::strings($line['macs'] ?? null);
        $qr = $kind === 'mag' ? $portal : ($m3uPlus !== '' ? $m3uPlus : $m3u);
        return [
            'error' => '',
            'kind' => $kind,
            'status' => $status,
            'status_text' => $this->status($status, $expired),
            'expired' => $expired,
            'expires' => $this->date($line['exp_date'] ?? null),
            'exp_date' => Value::str($line['exp_date'] ?? null),
            'created_at' => Value::str($line['created_at'] ?? null),
            'is_trial' => !empty($line['is_trial']),
            'package' => Value::str($line['package_name'] ?? null),
            'max_connections' => Value::int($line['max_connections'] ?? null),
            'server' => Value::str($a['server'] ?? null),
            'username' => Value::str($a['username'] ?? $line['username'] ?? null),
            'password' => Value::str($a['password'] ?? null),
            'm3u' => $m3u,
            'm3u_plus' => $m3uPlus,
            'enigma2' => Value::str($a['enigma2'] ?? null),
            'enigma2_script' => Value::str($a['enigma2_script'] ?? null),
            'player_api' => Value::str($a['player_api'] ?? null),
            'portal' => $portal,
            'macs' => $macs,
            'mac_list' => implode(', ', $macs),
            'qr_svg' => $qr !== '' ? Qr::svg($qr, 180) : '',
        ];
    }

    /**
     * The admin's service tab: label → HTML.
     *
     * @return array<string,string>
     */
    public function adminFields(Service $s): array
    {
        $l = $this->lang;
        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        try {
            $id = $this->store->lineId($s->id);
            if ($id === null) {
                return [$l->t('admin.line') => $h($l->t('admin.none_yet', ['ref' => $s->externalRef()]))];
            }
            $line = $this->client->getLine($id);
        } catch (ApiError $e) {
            return [$l->t('admin.line') => '<span style="color:#c00">' . $h($e->forWhmcs()) . '</span>'];
        }
        $lineId = Value::int($line['id'] ?? null);
        $conn = Value::int($line['max_connections'] ?? null);
        $f = [
            $l->t('admin.line') => '#' . $lineId . ' ' . $h(Value::str($line['username'] ?? null)) . ' (' . $h(Value::str($line['kind'] ?? null)) . ')',
            $l->t('admin.status') => $h($this->status(Value::str($line['status'] ?? null), !empty($line['expired']))),
            $l->t('admin.expiry') => $h($this->date($line['exp_date'] ?? null)),
            $l->t('admin.package') => $h(Value::str($line['package_name'] ?? null)) . (!empty($line['is_trial']) ? ' ' . $h($l->t('admin.trial')) : ''),
            $l->t('admin.connections') => $conn === 0 ? $h($l->t('admin.unlimited')) : (string) $conn,
        ];
        $macs = Value::strings($line['macs'] ?? null);
        if ($macs !== []) {
            $f[$l->t('admin.mac')] = $h(implode(', ', $macs));
        }
        try {
            $this->lastPing = $this->client->ping();
            $api = Value::int($this->lastPing['api_version'] ?? null);
            $f[$l->t('admin.api')] = 'v' . $api . match (true) {
                $api < Module::MIN_API_VERSION => ' <span style="color:#c00">' . $h($l->t('test.api_old', ['api' => $api, 'need' => Module::MIN_API_VERSION])) . '</span>',
                $api > Module::API_VERSION => ' <span style="color:#c60">' . $h($l->t('admin.api_newer', ['known' => Module::API_VERSION])) . '</span>',
                default => '',
            };
        } catch (ApiError) {
            // the line answered: the tab shows it without the version
        }
        $f[$l->t('admin.open')] = $s->accessCode !== ''
            ? '<a href="' . $h($this->client->panelUrl() . '/' . rawurlencode($s->accessCode) . '/lines/' . $lineId . '/edit')
                . '" target="_blank" rel="noopener noreferrer" class="btn btn-default btn-sm">' . $h($l->t('admin.open')) . '</a>'
            : $h($l->t('admin.open_hint'));
        return $f;
    }

    /**
     * The line of the service: the saved id, else the one with its
     * external_ref (and that is saved).
     */
    private function lineId(Service $s): ?int
    {
        $id = $this->store->lineId($s->id);
        if ($id !== null) {
            return $id;
        }
        $line = $this->findByRef($s);
        if ($line === null) {
            return null;
        }
        $id = Value::int($line['id'] ?? null);
        $this->store->saveLineId($s->id, $id);
        return $id;
    }

    /**
     * The key's own line with the service's external_ref (Client::findLineByRef).
     *
     * @return array<string,mixed>|null
     */
    private function findByRef(Service $s): ?array
    {
        return $this->client->findLineByRef($s->externalRef());
    }

    /** @param callable(int):string $fn */
    private function withLine(Service $s, callable $fn): string
    {
        try {
            $id = $this->lineId($s);
            if ($id === null) {
                return $this->lang->t('err.no_line');
            }
            return $fn($id);
        } catch (ApiError $e) {
            return $e->forWhmcs();
        }
    }

    private function username(Service $s): string
    {
        switch ($s->settings->usernameStyle) {
            case 'random':
                return $this->randomUsername($s);
            case 'email':
                $local = strtolower(strstr($s->clientEmail, '@', true) ?: '');
                $local = substr(preg_replace('/[^a-z0-9_.-]/', '', $local) ?? '', 0, 50);
                return $local !== '' ? $local : $this->randomUsername($s);
            default:
                return $s->username !== '' ? $s->username : $this->randomUsername($s);
        }
    }

    /** Ten characters from an HMAC of the service: random-looking, the same on a retry. */
    private function randomUsername(Service $s): string
    {
        $h = hash_hmac('sha256', 'username:' . $s->id, $this->secret);
        return 'tv' . substr(base_convert(substr($h, 0, 15), 16, 36), 0, 8);
    }

    public static function validPassword(string $p): bool
    {
        $n = strlen($p);
        return $n >= 4 && $n <= 72 && !preg_match('~[/?#&\s]~', $p);
    }

    /**
     * A random password with at least one lower-case letter, one upper-case
     * letter and one digit (from 3 characters on): WHMCS refuses a client's
     * password without a digit, even with skipvalidation, and 8 of the 55
     * characters are digits, so about 4 % of 20 random ones had none.
     */
    public static function randomPassword(int $len = 12): string
    {
        $sets = ['abcdefghjkmnpqrstuvwxyz', 'ABCDEFGHJKLMNPQRSTUVWXYZ', '23456789'];
        $chars = [];
        for ($i = 0; $i < $len; $i++) {
            $from = $i < count($sets) ? $sets[$i] : self::PASSWORD_CHARS;
            $chars[] = $from[random_int(0, strlen($from) - 1)];
        }
        // the required characters at random places (Fisher–Yates)
        for ($i = $len - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }
        return implode('', $chars);
    }

    /** "001a79aabbcc" / "00-1A-79-…" → "00:1A:79:AA:BB:CC"; "" when it is no MAC. */
    public static function mac(string $v): string
    {
        $hex = strtoupper(preg_replace('/[^0-9a-fA-F]/', '', $v) ?? '');
        return strlen($hex) === 12 ? implode(':', str_split($hex, 2)) : '';
    }

    private function date(mixed $v): string
    {
        if (!is_string($v) || $v === '') {
            return $this->lang->t('common.never');
        }
        $t = strtotime($v);
        return $t === false ? $v : gmdate('Y-m-d H:i', $t) . ' UTC';
    }

    /** The line's status in words: active, expired, suspended, banned. */
    private function status(string $status, bool $expired): string
    {
        if ($status === 'active' && $expired) {
            $status = 'expired';
        }
        $key = 'status.' . $status;
        $text = $this->lang->t($key);
        return $text === $key ? $status : $text;
    }
}
