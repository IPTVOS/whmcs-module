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

    /** @param callable():int|null $clock unix time, the Idempotency-Key without an invoice */
    public function __construct(
        private Client $client,
        private Store $store,
        /** Makes the random usernames: the same for a service on every retry. */
        private string $secret,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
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
            $p = $this->client->ping();
        } catch (ApiError $e) {
            return ['success' => false, 'error' => $e->forWhmcs()];
        }
        $api = (int) ($p['api_version'] ?? 0);
        if ($api < Module::API_VERSION) {
            return ['success' => false, 'error' => 'The panel speaks API v' . $api . ', this module needs v' . Module::API_VERSION
                . '. Update the panel, or use the module the panel offers (Account › API keys › WHMCS module).'];
        }
        $scopes = is_array($p['scopes'] ?? null) ? $p['scopes'] : [];
        $missing = array_values(array_diff(['lines:read', 'lines:write', 'packages:read'], $scopes));
        if ($missing !== [] && !in_array('account:admin', $scopes, true)) {
            return ['success' => false, 'error' => 'The API key lacks the scopes ' . implode(', ', $missing)
                . '. Create a key with the "WHMCS / provisioning" preset in the panel (Account › API keys).'];
        }
        return ['success' => true, 'error' => ''];
    }

    /**
     * The packages for the product's dropdowns.
     *
     * @return array<string,string>
     */
    public function packageOptions(bool $withNone): array
    {
        $out = $withNone ? ['0' => '— as "Package" —'] : [];
        foreach ($this->client->packages() as $p) {
            if (empty($p['enabled'])) {
                continue;
            }
            $conn = (int) ($p['max_connections'] ?? 0);
            $len = !empty($p['is_trial']) && ($p['trial_hours'] ?? null) !== null
                ? $p['trial_hours'] . ' h trial'
                : ($p['duration_days'] ?? 0) . ' days' . (!empty($p['is_trial']) ? ' trial' : '');
            $out[(string) $p['id']] = sprintf(
                '%s – %s, %s, %d credits',
                (string) $p['name'],
                $len,
                $conn === 0 ? 'unlimited connections' : ($conn === 1 ? '1 connection' : $conn . ' connections'),
                (int) ($p['credits'] ?? 0),
            );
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
                return 'No package is chosen in the product\'s Module Settings.';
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
                    return 'A MAG line needs the box\'s MAC address (configurable option or custom field "MAC address").';
                }
                $body['mac'] = $mac;
            } else {
                $username = $this->username($s);
                if (!preg_match(self::USERNAME, $username)) {
                    return 'The username "' . $username . '" is not allowed in the panel (letters, digits and _ . @ -, at most 64).';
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
                if ($e->errorCode === 'username_taken' && $s->settings->usernameStyle === 'email') {
                    // nothing was kept for the key: it may carry the other name
                    $body['username'] = substr($body['username'], 0, 50) . '.' . $s->id;
                    $this->store->saveCredentials($s->id, $body['username'], $password);
                    $line = $this->client->createLine($body, $key);
                } elseif ($e->errorCode === 'external_ref_taken') {
                    // made by an earlier try whose answer was lost: adopt it
                    $line = $this->findByRef($s);
                    if ($line === null) {
                        throw $e;
                    }
                } else {
                    throw $e;
                }
            }
            $this->store->saveLineId($s->id, (int) $line['id']);
            if (($line['username'] ?? '') !== '' && $line['username'] !== ($body['username'] ?? null)) {
                $this->store->saveCredentials($s->id, (string) $line['username'], $password !== '' ? $password : $s->password);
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
     * Renew of the same invoice (a retry, a click) neither charges nor extends.
     */
    public function renew(Service $s): string
    {
        if ($s->settings->trial) {
            return 'This is a trial product: trial lines are not renewed.';
        }
        return $this->withLine($s, function (int $id) use ($s): string {
            $package = $s->settings->packageFor($s->cycle);
            $invoice = $this->store->paidInvoiceId($s->id);
            $this->client->renew($id, $package > 0 ? $package : null, $this->idempotencyKey($s, 'renew', $invoice));
            if ($this->client->replayed && $invoice !== null) {
                return 'Already renewed for invoice #' . $invoice . ': the panel did not charge or extend again.';
            }
            return 'success';
        });
    }

    public function changePackage(Service $s): string
    {
        return $this->withLine($s, function (int $id) use ($s): string {
            $package = $s->settings->packageFor($s->cycle);
            if ($package <= 0) {
                return 'No package is chosen in the product\'s Module Settings.';
            }
            $this->client->changePackage($id, $package, $this->idempotencyKey($s, 'change-package'));
            return 'success';
        });
    }

    public function changePassword(Service $s): string
    {
        if (!self::validPassword($s->password)) {
            return 'The panel does not take this password: 4 to 72 characters, without / ? # & or spaces.';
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
            $this->store->saveCredentials($s->id, (string) ($line['username'] ?? $s->username), $password);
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
                return 'The panel has no line for this service (external_ref ' . $s->externalRef() . ').';
            }
            $this->store->saveLineId($s->id, (int) $line['id']);
            if (($line['username'] ?? '') !== '' && $line['username'] !== $s->username) {
                $this->store->saveCredentials($s->id, (string) $line['username'], $s->password);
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
                return ['error' => 'The line is not set up yet.'];
            }
            $line = $this->client->getLine($id);
            $a = $this->client->access($id);
        } catch (ApiError $e) {
            return ['error' => $e->getMessage()];
        }
        $vars = [
            'error' => '',
            'kind' => (string) ($a['kind'] ?? $line['kind'] ?? 'line'),
            'status' => (string) ($line['status'] ?? ''),
            'expired' => !empty($line['expired']),
            'expires' => self::date($line['exp_date'] ?? null),
            'package' => (string) ($line['package_name'] ?? ''),
            'max_connections' => (int) ($line['max_connections'] ?? 0),
            'server' => (string) ($a['server'] ?? ''),
            'username' => (string) ($a['username'] ?? $line['username'] ?? ''),
            'password' => (string) ($a['password'] ?? ''),
            'm3u' => (string) ($a['m3u'] ?? ''),
            'm3u_plus' => (string) ($a['m3u_plus'] ?? ''),
            'enigma2' => (string) ($a['enigma2'] ?? ''),
            'enigma2_script' => (string) ($a['enigma2_script'] ?? ''),
            'player_api' => (string) ($a['player_api'] ?? ''),
            'portal' => (string) ($a['portal'] ?? $a['portal_shared'] ?? ''),
            'macs' => is_array($line['macs'] ?? null) ? array_values(array_map('strval', $line['macs'])) : [],
        ];
        $vars['mac_list'] = implode(', ', $vars['macs']);
        $qr = $vars['kind'] === 'mag' ? $vars['portal'] : ($vars['m3u_plus'] !== '' ? $vars['m3u_plus'] : $vars['m3u']);
        $vars['qr_svg'] = $qr !== '' ? Qr::svg($qr, 180) : '';
        return $vars;
    }

    /**
     * The admin's service tab: label → HTML.
     *
     * @return array<string,string>
     */
    public function adminFields(Service $s): array
    {
        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        try {
            $id = $this->store->lineId($s->id);
            if ($id === null) {
                return ['Panel line' => 'None yet. "Sync from panel" finds a line whose external_ref is ' . $h($s->externalRef()) . '.'];
            }
            $line = $this->client->getLine($id);
        } catch (ApiError $e) {
            return ['Panel line' => '<span style="color:#c00">' . $h($e->forWhmcs()) . '</span>'];
        }
        $status = (string) ($line['status'] ?? '');
        if (!empty($line['expired']) && $status === 'active') {
            $status = 'expired';
        }
        $conn = (int) ($line['max_connections'] ?? 0);
        $f = [
            'Panel line' => '#' . (int) $line['id'] . ' ' . $h((string) ($line['username'] ?? '')) . ' (' . $h((string) ($line['kind'] ?? '')) . ')',
            'Panel status' => $h($status),
            'Panel expiry' => $h(self::date($line['exp_date'] ?? null)),
            'Panel package' => $h((string) ($line['package_name'] ?? '')) . (!empty($line['is_trial']) ? ' (trial)' : ''),
            'Connections' => $conn === 0 ? 'unlimited' : (string) $conn,
        ];
        if (!empty($line['macs']) && is_array($line['macs'])) {
            $f['MAC'] = $h(implode(', ', array_map('strval', $line['macs'])));
        }
        try {
            $api = (int) ($this->client->ping()['api_version'] ?? 0);
            $f['Panel API'] = 'v' . $api . ($api > Module::API_VERSION
                ? ' <span style="color:#c60">– newer than this module knows (v' . Module::API_VERSION . '): v1 keeps working, update the module from the panel (Account › API keys › WHMCS module).</span>'
                : '');
        } catch (ApiError) {
            // the line answered: the tab shows it without the version
        }
        $f['Open in panel'] = $s->accessCode !== ''
            ? '<a href="' . $h($this->client->panelUrl() . '/' . rawurlencode($s->accessCode) . '/lines/' . (int) $line['id'] . '/edit')
                . '" target="_blank" rel="noopener noreferrer" class="btn btn-default btn-sm">Open in panel</a>'
            : 'Enter the panel\'s access code as the server\'s Username in WHMCS to get a link here.';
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
        $this->store->saveLineId($s->id, (int) $line['id']);
        return (int) $line['id'];
    }

    /** @return array<string,mixed>|null */
    private function findByRef(Service $s): ?array
    {
        $lines = $this->client->findLines('external_ref', $s->externalRef());
        return $lines[0] ?? null;
    }

    /** @param callable(int):string $fn */
    private function withLine(Service $s, callable $fn): string
    {
        try {
            $id = $this->lineId($s);
            if ($id === null) {
                return 'The panel has no line for this service (create it first, or "Sync from panel").';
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

    public static function randomPassword(int $len = 12): string
    {
        $out = '';
        $max = strlen(self::PASSWORD_CHARS) - 1;
        for ($i = 0; $i < $len; $i++) {
            $out .= self::PASSWORD_CHARS[random_int(0, $max)];
        }
        return $out;
    }

    /** "001a79aabbcc" / "00-1A-79-…" → "00:1A:79:AA:BB:CC"; "" when it is no MAC. */
    public static function mac(string $v): string
    {
        $hex = strtoupper(preg_replace('/[^0-9a-fA-F]/', '', $v) ?? '');
        return strlen($hex) === 12 ? implode(':', str_split($hex, 2)) : '';
    }

    private static function date(mixed $v): string
    {
        if (!is_string($v) || $v === '') {
            return 'never';
        }
        $t = strtotime($v);
        return $t === false ? $v : gmdate('Y-m-d H:i', $t) . ' UTC';
    }
}
