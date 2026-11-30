<?php
// Import of a panel's existing lines into WHMCS: each line becomes a service
// of an existing client (matched by e-mail) or a new one, on a product of
// the module whose package is the line's. A dry run plans every line first
// (mod_iptvos_import, one batch); the import then works through the batch a
// few lines per request, so 500 lines never hit PHP's time limit. Nothing is
// charged: the line exists, WHMCS only gets its service, without invoice or
// e-mail, and the line is linked to it (external_ref). The import keeps under
// the key's rate limit (LINE_SECONDS); when the panel still answers 429, the
// line stays planned and the import goes on after the panel's Retry-After.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Importer
{
    public const TABLE = 'mod_iptvos_import';
    /** Lines per request of the import. */
    public const CHUNK = 25;
    /**
     * The least time a line takes: it makes 4 panel calls (the line, the
     * link, its access, the module's Sync), so at most 240 a minute – the
     * panel allows a key 300 a minute and then answers 429 for the rest of it.
     */
    public const LINE_SECONDS = 1.0;
    /** The shortest wait after a 429 (seconds), when the panel names none. */
    public const MIN_WAIT = 10;
    /** WHMCS' admin e-mail of every AddOrder (noemail is only the client's). */
    public const ORDER_MAIL = 'New Order Notification';
    /** @var \Closure(float):void|null the pause between lines (the tests do not wait) */
    public static ?\Closure $sleep = null;
    /** Whether an import runs in this request: EmailPreSend holds back the order notification. */
    private static bool $running = false;
    /** AddOrder's cycles for a package's days */
    private const CYCLE_BY_OPTION = [
        'package_monthly' => 'monthly', 'package_quarterly' => 'quarterly',
        'package_semiannually' => 'semiannually', 'package_annually' => 'annually',
    ];

    /**
     * The import options of the form.
     *
     * @param array<string,mixed> $in
     * @return array{new_clients:bool,no_email_client:int,no_product:int,foreign_refs:bool}
     */
    public static function options(array $in): array
    {
        return [
            'new_clients' => Value::bool($in['new_clients'] ?? '1'),
            'no_email_client' => max(0, Value::int($in['no_email_client'] ?? null)),
            'no_product' => max(0, Value::int($in['no_product'] ?? null)),
            'foreign_refs' => Value::bool($in['foreign_refs'] ?? '0'),
        ];
    }

    /**
     * The plan for every line WHMCS does not have yet: the key's own lines
     * (not those of the accounts below it, Client::ownLines) without
     * external_ref. A line with a ref no service of the module has belongs
     * to another billing system (or a deleted service): it is skipped, with
     * its ref in the plan, unless foreign_refs (the admin's choice) – the
     * import then links it to its new service instead.
     *
     * @param list<array<string,mixed>> $lines the panel's lines
     * @param list<int> $serviceIds every service of the module
     * @param array<string,array{id:int,name:string}> $clients lower-case e-mail → client
     * @param list<array<string,mixed>> $products the module's products (id, name, paytype, configoption1…8)
     * @param array<int,int> $days package id → its days
     * @param array{new_clients:bool,no_email_client:int,no_product:int,foreign_refs:bool} $opt
     * @return list<array<string,mixed>> the batch's rows
     */
    public static function plan(array $lines, array $serviceIds, array $clients, array $products, array $days, array $opt): array
    {
        $known = array_flip(array_map('strval', $serviceIds));
        $out = [];
        foreach ($lines as $l) {
            $ref = Value::str($l['external_ref'] ?? null);
            if (($l['own'] ?? true) !== true || ($ref !== '' && isset($known[$ref]))) {
                continue;
            }
            $kind = Value::str($l['kind'] ?? null, 'line');
            $pkg = Value::int($l['package_id'] ?? null);
            $email = self::email($l);
            $row = [
                'line_id' => Value::int($l['id'] ?? null), 'username' => Value::str($l['username'] ?? null), 'email' => $email,
                'kind' => $kind, 'package_id' => $pkg, 'package_name' => Value::str($l['package_name'] ?? null),
                'expires' => substr(Value::str($l['exp_date'] ?? null), 0, 10), 'line_status' => Value::str($l['status'] ?? null),
                'created' => substr(Value::str($l['created_at'] ?? null), 0, 10), 'ref' => $ref,
                'client_id' => 0, 'client' => '', 'new_client' => 0, 'product_id' => 0, 'product' => '', 'cycle' => '',
                'state' => 'planned', 'note' => '',
            ];
            if ($kind === 'restream') {
                $out[] = ['state' => 'skipped', 'note' => 'restream'] + $row;
                continue;
            }
            if ($ref !== '' && !$opt['foreign_refs']) {
                $out[] = ['state' => 'skipped', 'note' => 'foreign_ref'] + $row;
                continue;
            }
            [$pid, $pname, $cycle] = self::product($products, $kind, $pkg, $days[$pkg] ?? 0);
            if ($pid === 0 && $opt['no_product'] > 0) {
                foreach ($products as $p) {
                    if (Value::int($p['id'] ?? null) === $opt['no_product']) {
                        [$pid, $pname, $cycle] = [$opt['no_product'], Value::str($p['name'] ?? null), self::cycleFor(Value::str($p['paytype'] ?? null), $days[$pkg] ?? 0)];
                    }
                }
            }
            if ($pid === 0) {
                $out[] = ['state' => 'skipped', 'note' => 'no_product'] + $row;
                continue;
            }
            $row = ['product_id' => $pid, 'product' => $pname, 'cycle' => $cycle] + $row;
            if ($email === '') {
                if ($opt['no_email_client'] <= 0) {
                    $out[] = ['state' => 'skipped', 'note' => 'no_email'] + $row;
                    continue;
                }
                $out[] = ['client_id' => $opt['no_email_client'], 'note' => 'assigned'] + $row;
                continue;
            }
            $c = $clients[strtolower($email)] ?? null;
            if ($c !== null) {
                $out[] = ['client_id' => $c['id'], 'client' => $c['name']] + $row;
            } elseif ($opt['new_clients']) {
                $out[] = ['new_client' => 1, 'client' => $email] + $row;
            } else {
                $out[] = ['state' => 'skipped', 'note' => 'no_client'] + $row;
            }
        }
        return $out;
    }

    /**
     * The line's e-mail: its customer account's, else the first address in its notes.
     *
     * @param array<string,mixed> $l
     */
    public static function email(array $l): string
    {
        $e = trim(Value::str($l['customer_email'] ?? null));
        if ($e === '' && preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', Value::str($l['notes'] ?? null), $m)) {
            $e = $m[0];
        }
        return filter_var($e, FILTER_VALIDATE_EMAIL) !== false ? $e : '';
    }

    /**
     * The product for a line: of its kind, with its package for a cycle
     * (first) or as "Package"; the cycle AddOrder takes.
     *
     * @param list<array<string,mixed>> $products
     * @return array{int,string,string} id, name, cycle (0 = none)
     */
    public static function product(array $products, string $kind, int $pkg, int $days): array
    {
        if ($pkg <= 0) {
            return [0, '', ''];
        }
        $generic = [0, '', ''];
        foreach ($products as $p) {
            $s = Settings::fromParams($p);
            if ($s->kind !== ($kind === 'mag' ? 'mag' : 'line')) {
                continue;
            }
            $id = Value::int($p['id'] ?? null);
            $name = Value::str($p['name'] ?? null);
            foreach (self::CYCLE_BY_OPTION as $opt => $cycle) {
                if (($s->packages[$opt] ?? 0) === $pkg && Value::str($p['paytype'] ?? null) === 'recurring') {
                    return [$id, $name, $cycle];
                }
            }
            if (($s->packages['package'] ?? 0) === $pkg && $generic[0] === 0) {
                $generic = [$id, $name, self::cycleFor(Value::str($p['paytype'] ?? null), $days)];
            }
        }
        return $generic;
    }

    /** AddOrder's billing cycle for a product's payment type and a package's days. */
    public static function cycleFor(string $paytype, int $days): string
    {
        return match (true) {
            $paytype === 'free' => 'free',
            $paytype === 'onetime' => 'onetime',
            $days > 183 => 'annually',
            $days > 92 => 'semiannually',
            $days > 31 => 'quarterly',
            default => 'monthly',
        };
    }

    /**
     * Dry run: reads the panel and WHMCS and keeps the plan as a new batch.
     *
     * @param array{new_clients:bool,no_email_client:int,no_product:int,foreign_refs:bool} $opt
     * @return string the batch id
     */
    public static function scan(Panel $p, Client $c, array $opt): string
    {
        $lines = $c->allLines();
        $days = [];
        foreach ($c->packages() as $pkg) {
            $days[Value::int($pkg['id'] ?? null)] = Value::int($pkg['duration_days'] ?? null);
        }
        $emails = [];
        foreach ($lines as $l) {
            $e = self::email($l);
            if ($e !== '') {
                $emails[] = $e;
            }
        }
        $clients = [];
        if ($emails !== []) {
            foreach (array_chunk(array_values(array_unique($emails)), 500) as $chunk) {
                foreach (Db::rows(\WHMCS\Database\Capsule::table('tblclients')->whereIn('email', $chunk)) as $r) {
                    $clients[strtolower(Value::str($r['email'] ?? null))] ??= [
                        'id' => Value::int($r['id'] ?? null),
                        'name' => trim(Value::str($r['firstname'] ?? null) . ' ' . Value::str($r['lastname'] ?? null)),
                    ];
                }
            }
        }
        $ids = array_map(static fn (ServiceRow $s): int => $s->id, Services::load());
        $plan = self::plan($lines, $ids, $clients, self::products(), $days, $opt);
        $batch = Db::now()->format('YmdHis') . '-' . $p->id . '-' . bin2hex(random_bytes(4));
        $now = Db::stamp();
        foreach ($plan as $row) {
            \WHMCS\Database\Capsule::table(self::TABLE)->insert([
                'batch' => $batch, 'server_id' => $p->id, 'line_id' => Value::int($row['line_id']), 'state' => Value::str($row['state']),
                'client_id' => Value::int($row['client_id']) > 0 ? Value::int($row['client_id']) : null, 'product_id' => Value::int($row['product_id']) > 0 ? Value::int($row['product_id']) : null,
                'service_id' => null, 'plan' => (string) json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'message' => '', 'updated_at' => $now,
            ]);
        }
        ManagerSettings::setState('import_batch', $batch);
        return $batch;
    }

    /** @return list<array<string,mixed>> the module's products */
    public static function products(): array
    {
        try {
            return Db::rows(\WHMCS\Database\Capsule::table('tblproducts')->where('servertype', 'iptvos')->orderBy('id'));
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * A batch's rows, with their plan.
     *
     * @return list<array<string,mixed>>
     */
    public static function batch(string $batch): array
    {
        if ($batch === '') {
            return [];
        }
        try {
            $rows = Db::rows(\WHMCS\Database\Capsule::table(self::TABLE)->where('batch', $batch)->orderBy('id'));
        } catch (\Throwable) {
            return [];
        }
        foreach ($rows as &$r) {
            $plan = json_decode(Value::str($r['plan'] ?? null), true);
            $r['plan'] = is_array($plan) ? Value::map($plan) : [];
        }
        return $rows;
    }

    /** @return array<string,int> state → rows of a batch */
    public static function counts(string $batch): array
    {
        $out = ['planned' => 0, 'skipped' => 0, 'done' => 0, 'failed' => 0];
        foreach (self::batch($batch) as $r) {
            $s = Value::str($r['state'] ?? null);
            $out[$s] = ($out[$s] ?? 0) + 1;
        }
        return $out;
    }

    /**
     * Imports the next planned lines of a batch. A line the panel's rate
     * limit stops stays planned (nothing of it is in the panel; a client
     * made for it is found again by its e-mail), and the import waits the
     * panel's Retry-After (waitSeconds) before the next line.
     *
     * @return int how many lines were finished (0 = the batch is done, or the import waits)
     */
    public static function next(string $batch, Panel $p, Client $c, ActivityLog $log, int $adminId = 0, int $n = self::CHUNK): int
    {
        if (self::waitSeconds() > 0) {
            return 0;
        }
        $rows = array_values(array_filter(self::batch($batch), static fn (array $r): bool => Value::str($r['state'] ?? null) === 'planned' && Value::int($r['server_id'] ?? null) === $p->id));
        $rows = array_slice($rows, 0, $n);
        $gateway = null;
        $done = 0;
        $last = null;
        self::$running = true;
        try {
            foreach ($rows as $r) {
                if ($last !== null) {
                    $left = self::LINE_SECONDS - (microtime(true) - $last);
                    if ($left > 0) {
                        (self::$sleep ?? static function (float $s): void {
                            usleep((int) round($s * 1e6));
                        })($left);
                    }
                }
                $start = $last = microtime(true);
                $c->lastIdempotencyKey = '';
                try {
                    $gateway ??= self::gateway();
                    $sid = self::one(Value::map($r['plan'] ?? null), $c, $gateway);
                    self::mark(Value::int($r['id'] ?? null), 'done', '', $sid);
                    $log->record(new Activity('import', $sid, true, '', '', $c->lastIdempotencyKey, $p->id, $adminId, (int) round((microtime(true) - $start) * 1000)));
                } catch (ApiError $e) {
                    if ($e->errorCode === 'rate_limited') {
                        ManagerSettings::setState('import_wait_until', Db::now()->getTimestamp() + max($e->retryAfter, self::MIN_WAIT));
                        break;
                    }
                    self::mark(Value::int($r['id'] ?? null), 'failed', $e->forWhmcs(), null);
                    $log->record(new Activity('import', 0, false, 'line ' . Value::int($r['line_id'] ?? null) . ': ' . $e->forWhmcs(), $e->errorCode, $c->lastIdempotencyKey, $p->id, $adminId));
                }
                $done++;
            }
        } finally {
            self::$running = false;
        }
        return $done;
    }

    /** Seconds the import still waits for the panel's rate limit (0 = none). */
    public static function waitSeconds(): int
    {
        return max(0, Value::int(ManagerSettings::state('import_wait_until')) - Db::now()->getTimestamp());
    }

    /**
     * EmailPreSend: during an import WHMCS' admin "New Order Notification"
     * of each AddOrder is not sent (AddOrder's noemail is the client's
     * e-mail only): 500 lines would be 500 e-mails to the admins.
     *
     * @param array<string,mixed> $vars
     * @return array<string,mixed>
     */
    public static function emailPreSend(array $vars): array
    {
        return self::$running && Value::str($vars['messagename'] ?? null) === self::ORDER_MAIL ? ['abortsend' => true] : [];
    }

    /** The first active payment gateway (AddOrder needs one; no invoice is made). */
    private static function gateway(): string
    {
        $r = Value::map(\localAPI('GetPaymentMethods', []));
        $methods = Value::maps(Value::map($r['paymentmethods'] ?? null)['paymentmethod'] ?? null);
        $g = Value::str($methods[0]['module'] ?? null);
        if ($g === '') {
            throw new ApiError('whmcs', 'WHMCS has no active payment gateway (Setup › Payments › Payment Gateways); AddOrder needs one.');
        }
        return $g;
    }

    /**
     * One line: its client, an order without invoice, the link in the
     * panel, then the order accepted without provisioning and the service
     * set to the line's state.
     *
     * @param array<string,mixed> $plan
     * @return int the new service
     */
    private static function one(array $plan, Client $c, string $gateway): int
    {
        $lineId = Value::int($plan['line_id'] ?? null);
        $line = $c->getLine($lineId);
        $ref = Value::str($line['external_ref'] ?? null);
        if ($ref !== '' && $ref !== Value::str($plan['ref'] ?? null)) {
            throw new ApiError('linked', 'the line was linked to service ' . $ref . ' since the dry run');
        }
        if (($line['own'] ?? true) !== true) {
            throw new ApiError('not_own', 'the line belongs to an account below the key\'s');
        }
        $client = Value::int($plan['client_id'] ?? null);
        if ($client <= 0) {
            $email = Value::str($plan['email'] ?? null);
            $client = Value::int(\WHMCS\Database\Capsule::table('tblclients')->where('email', $email)->value('id'));
            if ($client <= 0) {
                $local = (string) strstr($email, '@', true);
                $client = Value::int(self::api('AddClient', [
                    'firstname' => $local !== '' ? $local : 'IPTV', 'lastname' => 'Customer', 'email' => $email,
                    'skipvalidation' => true, 'noemail' => true, 'password2' => Provisioner::randomPassword(20),
                ])['clientid'] ?? null);
            }
        }
        $order = self::api('AddOrder', [
            'clientid' => $client, 'pid' => [Value::int($plan['product_id'] ?? null)], 'billingcycle' => [Value::str($plan['cycle'] ?? null, 'monthly')],
            'paymentmethod' => $gateway, 'noinvoice' => true, 'noinvoiceemail' => true, 'noemail' => true,
        ]);
        $orderId = Value::int($order['orderid'] ?? null);
        $sid = Value::int(explode(',', Value::str($order['serviceids'] ?? $order['productids'] ?? null))[0]);
        if ($sid <= 0) {
            throw new ApiError('whmcs', 'AddOrder made no service');
        }
        try {
            $c->setExternalRef($lineId, (string) $sid, 'whmcs:' . $sid . ':import:' . $lineId);
        } catch (ApiError $e) {
            \localAPI('CancelOrder', ['orderid' => $orderId, 'cancelsub' => false, 'noemail' => true]);
            \localAPI('DeleteOrder', ['orderid' => $orderId]);
            throw $e;
        }
        self::api('AcceptOrder', ['orderid' => $orderId, 'autosetup' => false, 'sendemail' => false]);
        $update = [
            'serviceid' => $sid,
            'status' => in_array(Value::str($line['status'] ?? null), ['suspended', 'banned'], true) ? 'Suspended' : 'Active',
            'serviceusername' => Value::str($line['username'] ?? null),
        ];
        $exp = substr(Value::str($line['exp_date'] ?? null), 0, 10);
        if (preg_match('/^\d{4}-\d\d-\d\d$/', $exp)) {
            $update['nextduedate'] = $exp;
        }
        $created = substr(Value::str($line['created_at'] ?? null), 0, 10);
        if (preg_match('/^\d{4}-\d\d-\d\d$/', $created)) {
            $update['regdate'] = $created;
        }
        try {
            $pw = $c->access($lineId)['password'] ?? null;
            if (is_string($pw) && $pw !== '') {
                $update['servicepassword'] = $pw;
            }
        } catch (ApiError) {
            // the password is not readable for this account: WHMCS keeps none
        }
        self::api('UpdateClientProduct', $update);
        // the module's Sync saves the Line ID through WHMCS' service properties
        \localAPI('ModuleCustom', ['serviceid' => $sid, 'func_name' => 'SyncFromPanel']);
        return $sid;
    }

    /**
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private static function api(string $command, array $values): array
    {
        $r = Value::map(\localAPI($command, $values));
        if (Value::str($r['result'] ?? null) !== 'success') {
            throw new ApiError('whmcs', $command . ': ' . Value::str($r['message'] ?? null, 'failed'));
        }
        return $r;
    }

    private static function mark(int $id, string $state, string $message, ?int $serviceId): void
    {
        \WHMCS\Database\Capsule::table(self::TABLE)->where('id', $id)->update(['state' => $state, 'message' => mb_substr($message, 0, 2000), 'service_id' => $serviceId, 'updated_at' => Db::stamp()]);
    }
}

/** WHMCS' Server Sync (ListAccounts): the panel's lines as WHMCS accounts. */
final class ServerSync
{
    /**
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,string>>
     */
    public static function accounts(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            if (Value::str($l['kind'] ?? null) === 'restream') {
                continue; // the module does not provision restream lines
            }
            $created = date_create_immutable(Value::str($l['created_at'] ?? null));
            $username = Value::str($l['username'] ?? null);
            $out[] = [
                'email' => Importer::email($l),
                'username' => $username,
                'domain' => '',
                'uniqueIdentifier' => $username,
                'product' => Value::str($l['package_id'] ?? null),
                'primaryip' => '',
                'created' => $created !== false ? $created->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') : '',
                'status' => match (Value::str($l['status'] ?? null)) {
                    'suspended', 'banned' => 'Suspended',
                    default => 'Active',
                },
            ];
        }
        return $out;
    }
}
