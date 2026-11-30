<?php
// Reconciliation: WHMCS' services of the module against the panel's lines,
// through external_ref (the service id) and the service's "Line ID". What
// differs is a Mismatch, kept in mod_iptvos_mismatches until it is gone or
// an admin marks it reviewed; most have a one-click fix (Fixer).

declare(strict_types=1);

namespace IptvOs\Whmcs;

/** A WHMCS service of the module, as the reconciliation and the bulk actions need it. */
final class ServiceRow
{
    public function __construct(
        public readonly int $id,
        public readonly int $serverId,
        /** WHMCS' status: Pending, Active, Suspended, Terminated, Cancelled, Fraud, Completed */
        public readonly string $status,
        public readonly string $username = '',
        /** The "Line ID" property, 0 = none */
        public readonly int $lineId = 0,
        /** The next due date (Y-m-d), "" for none (free products) */
        public readonly string $due = '',
        public readonly string $cycle = '',
        public readonly int $productId = 0,
        public readonly string $product = '',
        /** The package of the product for the service's billing cycle, 0 = none */
        public readonly int $packageId = 0,
        public readonly string $kind = 'line',
        public readonly bool $trial = false,
        public readonly int $clientId = 0,
        public readonly string $client = '',
        public readonly string $email = '',
    ) {
    }

    /** "#2311 · Alex Moreno" */
    public function label(): string
    {
        return '#' . $this->id . ($this->client !== '' ? ' · ' . $this->client : '');
    }
}

/** The module's services in WHMCS' tables. */
final class Services
{
    public const LINE_ID_FIELD = 'Line ID';

    /**
     * @param int $serverId 0 = every server
     * @param list<int> $ids only these (none = all)
     * @return list<ServiceRow> by id
     */
    public static function load(int $serverId = 0, array $ids = [], string $search = '', int $limit = 0, int $offset = 0): array
    {
        $q = \WHMCS\Database\Capsule::table('tblhosting')
            ->join('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
            ->join('tblclients', 'tblclients.id', '=', 'tblhosting.userid')
            ->where('tblproducts.servertype', 'iptvos');
        if ($serverId > 0) {
            $q->where('tblhosting.server', $serverId);
        }
        if ($ids !== []) {
            $q->whereIn('tblhosting.id', $ids);
        }
        $search = trim($search);
        if ($search !== '') {
            if (ctype_digit(ltrim($search, '#'))) {
                $q->where('tblhosting.id', (int) ltrim($search, '#'));
            } else {
                $q->where('tblhosting.username', 'like', '%' . $search . '%');
            }
        }
        $q->select(
            'tblhosting.id as id', 'tblhosting.server as server', 'tblhosting.domainstatus as status', 'tblhosting.username as username',
            'tblhosting.nextduedate as due', 'tblhosting.billingcycle as cycle', 'tblhosting.packageid as product_id',
            'tblproducts.name as product', 'tblproducts.configoption1 as configoption1', 'tblproducts.configoption2 as configoption2',
            'tblproducts.configoption3 as configoption3', 'tblproducts.configoption4 as configoption4', 'tblproducts.configoption5 as configoption5',
            'tblproducts.configoption6 as configoption6', 'tblproducts.configoption7 as configoption7', 'tblproducts.configoption8 as configoption8',
            'tblclients.id as client_id', 'tblclients.firstname as firstname', 'tblclients.lastname as lastname',
            'tblclients.companyname as company', 'tblclients.email as email',
        )->orderBy('tblhosting.id');
        if ($limit > 0) {
            $q->limit($limit)->offset($offset);
        }
        $rows = Db::rows($q);
        $lineIds = self::lineIds(array_map(static fn (array $r): int => Value::int($r['id'] ?? null), $rows));
        $out = [];
        foreach ($rows as $r) {
            $id = Value::int($r['id'] ?? null);
            $settings = Settings::fromParams($r);
            $cycle = Value::str($r['cycle'] ?? null);
            $due = Value::str($r['due'] ?? null);
            $name = trim(Value::str($r['firstname'] ?? null) . ' ' . Value::str($r['lastname'] ?? null));
            $out[] = new ServiceRow(
                id: $id,
                serverId: Value::int($r['server'] ?? null),
                status: Value::str($r['status'] ?? null),
                username: Value::str($r['username'] ?? null),
                lineId: $lineIds[$id] ?? 0,
                due: preg_match('/^[1-9]\d{3}-\d\d-\d\d/', $due) ? substr($due, 0, 10) : '',
                cycle: $cycle,
                productId: Value::int($r['product_id'] ?? null),
                product: Value::str($r['product'] ?? null),
                packageId: $settings->packageFor($cycle),
                kind: $settings->kind,
                trial: $settings->trial,
                clientId: Value::int($r['client_id'] ?? null),
                client: $name !== '' ? $name : Value::str($r['company'] ?? null),
                email: Value::str($r['email'] ?? null),
            );
        }
        return $out;
    }

    /** How many services the module has (the services list's pages). */
    public static function count(string $search = ''): int
    {
        return count(self::load(0, [], $search));
    }

    /**
     * The services' "Line ID" (a product custom field the module keeps).
     *
     * @param list<int> $serviceIds
     * @return array<int,int> service id → line id
     */
    public static function lineIds(array $serviceIds): array
    {
        if ($serviceIds === []) {
            return [];
        }
        $fields = [];
        foreach (Db::rows(\WHMCS\Database\Capsule::table('tblcustomfields')->where('type', 'product')->where('fieldname', 'like', self::LINE_ID_FIELD . '%')) as $f) {
            $name = Value::str($f['fieldname'] ?? null);
            if ($name === self::LINE_ID_FIELD || str_starts_with($name, self::LINE_ID_FIELD . '|')) {
                $fields[] = Value::int($f['id'] ?? null);
            }
        }
        if ($fields === []) {
            return [];
        }
        $out = [];
        $values = \WHMCS\Database\Capsule::table('tblcustomfieldsvalues')->whereIn('fieldid', $fields)->whereIn('relid', $serviceIds);
        foreach (Db::rows($values) as $v) {
            $line = trim(Value::str($v['value'] ?? null));
            if (ctype_digit($line) && (int) $line > 0) {
                $out[Value::int($v['relid'] ?? null)] = (int) $line;
            }
        }
        return $out;
    }

    /** The newest paid invoice of a service (the Idempotency-Key of its renewal), null = none. */
    public static function paidInvoice(int $serviceId): ?int
    {
        try {
            $id = Value::int(\WHMCS\Database\Capsule::table('tblinvoiceitems')
                ->join('tblinvoices', 'tblinvoices.id', '=', 'tblinvoiceitems.invoiceid')
                ->where('tblinvoiceitems.relid', $serviceId)
                ->where('tblinvoiceitems.type', 'Hosting')
                ->where('tblinvoices.status', 'Paid')
                ->max('tblinvoices.id'));
        } catch (\Throwable) {
            return null;
        }
        return $id > 0 ? $id : null;
    }
}

/** One difference between WHMCS and a panel. */
final class Mismatch
{
    /** The kinds, in the order the filters show them. */
    public const KINDS = ['no_line', 'no_service', 'link', 'status', 'expiry', 'package', 'charge'];
    /** The fixes; "" = none (the row can only be marked reviewed). */
    public const FIXES = ['relink', 'sync', 'create', 'import', 'suspend', 'unsuspend', 'renew', 'change_package'];
    /** Fixes that change something the admin should confirm first (they may charge credits). */
    public const CONFIRM = ['relink', 'create', 'renew', 'change_package'];

    /** @param array<string,string|int> $detail what the row shows (ids, dates, statuses, labels) */
    public function __construct(
        public readonly string $kind,
        /** unique per panel: what the problem is about ("status:2290") */
        public readonly string $ref,
        public readonly int $serviceId = 0,
        public readonly int $lineId = 0,
        public readonly string $fix = '',
        public readonly array $detail = [],
        public readonly int $orderId = 0,
    ) {
    }
}

/** The comparison itself, without WHMCS or the panel: services, lines and orders in, mismatches out. */
final class Reconciler
{
    private const LIVE = ['Active', 'Suspended'];
    private const GONE = ['Terminated', 'Cancelled', 'Fraud'];

    /**
     * @param list<ServiceRow> $services the panel's server's services
     * @param list<array<string,mixed>> $lines every line of the panel's account
     * @param list<array<string,mixed>> $orders panel orders on lines with an external_ref
     * @param list<int> $elsewhere ids of the module's services on other servers
     * @return list<Mismatch>
     */
    public static function compare(array $services, array $lines, array $orders, int $toleranceDays, \DateTimeImmutable $now, array $elsewhere = []): array
    {
        // The lines of the accounts below the key's (a team key: every
        // reseller's) are theirs, with their own external_refs: only the
        // key's own lines are matched by ref or username, or are services
        // WHMCS lacks (Client::ownLines). A ref several own lines have (a
        // panel that does not tell "own") matches none of them.
        $byId = $byRef = $byUser = $refs = $foreign = [];
        foreach ($lines as $l) {
            $id = Value::int($l['id'] ?? null);
            $byId[$id] = $l;
            if (($l['own'] ?? true) !== true) {
                $foreign[$id] = true;
                continue;
            }
            $ref = Value::str($l['external_ref'] ?? null);
            if ($ref !== '') {
                $refs[$ref] = ($refs[$ref] ?? 0) + 1;
                $byRef[$ref] ??= $l;
            }
            $u = strtolower(Value::str($l['username'] ?? null));
            if ($u !== '' && $ref === '') {
                $byUser[$u] ??= $l;
            }
        }
        foreach ($refs as $ref => $n) {
            if ($n > 1) {
                unset($byRef[(string) $ref]);
            }
        }
        $lines = array_values(array_filter($lines, static fn (array $l): bool => !isset($foreign[Value::int($l['id'] ?? null)])));
        $orders = array_values(array_filter($orders, static fn (array $o): bool => !isset($foreign[Value::int($o['line_id'] ?? null)])));
        $out = [];
        $matched = [];
        $known = [];
        foreach ($services as $s) {
            $known[(string) $s->id] = true;
            if (!in_array($s->status, self::LIVE, true) && !in_array($s->status, self::GONE, true)) {
                continue; // Pending, Completed: no line expected
            }
            $line = $byRef[(string) $s->id] ?? null;
            $viaId = false;
            if ($line === null && $s->lineId > 0 && isset($byId[$s->lineId])) {
                $line = $byId[$s->lineId];
                $viaId = true;
            }
            $base = ['service' => $s->label(), 'product' => $s->product, 'status' => $s->status];
            if ($line === null) {
                if (in_array($s->status, self::LIVE, true)) {
                    $cand = $s->username !== '' ? ($byUser[strtolower($s->username)] ?? null) : null;
                    $out[] = $cand !== null
                        ? new Mismatch('no_line', 'no_line:' . $s->id, $s->id, Value::int($cand['id'] ?? null), 'relink', $base + self::lineDetail($cand) + ['why' => 'same_username'])
                        : new Mismatch('no_line', 'no_line:' . $s->id, $s->id, $s->lineId, 'create', $base + ['why' => $s->lineId > 0 ? 'line_gone' : 'never']);
                }
                continue;
            }
            $lineId = Value::int($line['id'] ?? null);
            $matched[$lineId] = true;
            $base += self::lineDetail($line);
            if ($viaId) {
                $ref = Value::str($line['external_ref'] ?? null);
                $out[] = $ref === ''
                    ? new Mismatch('link', 'link:' . $s->id, $s->id, $lineId, 'relink', $base + ['why' => 'no_ref'])
                    : new Mismatch('link', 'link:' . $s->id, $s->id, $lineId, '', $base + ['why' => ctype_digit($ref) ? 'other_ref' : 'elsewhere', 'ref' => $ref]);
                continue;
            }
            if ($s->lineId > 0 && $s->lineId !== $lineId) {
                // (none saved is fine: the module finds the line by external_ref and saves it)
                $out[] = new Mismatch('link', 'link:' . $s->id, $s->id, $lineId, 'sync', $base + ['why' => 'stale_id', 'saved' => $s->lineId]);
            }
            $panel = Value::str($line['status'] ?? null);
            $fix = match (true) {
                $s->status === 'Active' && $panel === 'suspended' => 'unsuspend',
                $s->status === 'Active' && $panel === 'banned' => '-',
                ($s->status === 'Suspended' || in_array($s->status, self::GONE, true)) && $panel === 'active' => 'suspend',
                default => null,
            };
            if ($fix !== null) {
                $out[] = new Mismatch('status', 'status:' . $s->id, $s->id, $lineId, $fix === '-' ? '' : $fix, $base + ['whmcs' => $s->status, 'panel' => $panel]);
                continue;
            }
            if ($s->status !== 'Active') {
                continue;
            }
            $exp = Value::str($line['exp_date'] ?? null);
            if ($s->due !== '' && $exp !== '' && !$s->trial) {
                $due = new \DateTimeImmutable($s->due . ' 00:00:00', new \DateTimeZone('UTC'));
                $at = date_create_immutable($exp);
                if ($at !== false) {
                    $days = (int) floor(($at->getTimestamp() - $due->getTimestamp()) / 86400);
                    if (abs($days) > $toleranceDays) {
                        $out[] = new Mismatch('expiry', 'expiry:' . $s->id, $s->id, $lineId, $days < 0 ? 'renew' : '', $base + ['due' => $s->due, 'expires' => $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d'), 'days' => $days]);
                    }
                }
            }
            $pkg = Value::int($line['package_id'] ?? null);
            if ($s->packageId > 0 && $pkg !== $s->packageId) {
                $out[] = new Mismatch('package', 'package:' . $s->id, $s->id, $lineId, 'change_package', $base + ['want' => $s->packageId, 'have' => $pkg, 'have_name' => Value::str($line['package_name'] ?? null)]);
            }
        }
        foreach ($elsewhere as $id) {
            $known[(string) $id] ??= false;
        }
        foreach ($lines as $l) {
            $id = Value::int($l['id'] ?? null);
            $ref = Value::str($l['external_ref'] ?? null);
            if ($ref === '' || isset($matched[$id]) || ($known[$ref] ?? null) === true) {
                continue;
            }
            // a ref that is no service number ("otherbilling:480") is another billing system's
            $why = !ctype_digit($ref) ? 'elsewhere' : (isset($known[$ref]) ? 'other_server' : 'missing');
            $out[] = new Mismatch('no_service', 'no_service:' . $id, 0, $id, 'import', self::lineDetail($l) + ['ref' => $ref, 'why' => $why]);
        }
        foreach ($orders as $o) {
            $oid = Value::int($o['id'] ?? null);
            $ref = Value::str($o['external_ref'] ?? null);
            $out[] = new Mismatch('charge', 'charge:' . $oid, ctype_digit($ref) ? (int) $ref : 0, Value::int($o['line_id'] ?? null), '', [
                'ref' => $ref, 'order' => $oid, 'order_kind' => Value::str($o['kind'] ?? null), 'order_status' => Value::str($o['status'] ?? null),
                'method' => Value::str($o['method'] ?? null), 'amount' => Value::int($o['amount_cents'] ?? null),
                'currency' => Value::str($o['currency'] ?? null), 'at' => substr(Value::str($o['paid_at'] ?? $o['created_at'] ?? null), 0, 10),
            ], $oid);
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $l
     * @return array<string,string|int>
     */
    private static function lineDetail(array $l): array
    {
        return ['line' => Value::int($l['id'] ?? null), 'username' => Value::str($l['username'] ?? null), 'line_status' => Value::str($l['status'] ?? null)];
    }

    /**
     * One panel: its services, lines and orders, compared and kept.
     *
     * @return array{ok:bool,error:string,count:int}
     */
    public static function run(Panel $p, Client $c, ManagerSettings $s): array
    {
        try {
            $services = Services::load($p->id);
            $lines = $c->allLines();
            try {
                $orders = $c->panelOrders();
            } catch (ApiError $e) {
                // a panel before the endpoint: no charge check, the rest works;
                // there GET /lines/panel-orders is GET /lines/{id} and answers 400 "invalid line id"
                $orders = [];
                if (!in_array($e->errorCode, ['not_found', 'bad_request', 'scope_missing'], true)) {
                    throw $e;
                }
            }
            $elsewhere = [];
            foreach (Services::load() as $other) {
                if ($other->serverId !== $p->id) {
                    $elsewhere[] = $other->id;
                }
            }
            $found = self::compare($services, $lines, $orders, $s->int('expiry_tolerance'), Db::now(), $elsewhere);
            Mismatches::replace($p->id, $found);
            return ['ok' => true, 'error' => '', 'count' => count($found)];
        } catch (ApiError $e) {
            return ['ok' => false, 'error' => $e->forWhmcs(), 'count' => 0];
        }
    }

    /**
     * Every panel; the summary is kept (state "last_run").
     *
     * @return array<string,mixed> {at, panels: {id: {ok, error, count}}, open}
     */
    public static function runAll(ManagerSettings $s, ?callable $client = null): array
    {
        $panels = [];
        foreach (Panels::all() as $p) {
            if ($p->disabled) {
                continue;
            }
            $c = $client !== null ? $client($p) : Panels::client($p);
            if (!$c instanceof Client) {
                continue;
            }
            $panels[(string) $p->id] = ['name' => $p->label()] + self::run($p, $c, $s);
        }
        $summary = ['at' => Db::stamp(), 'panels' => $panels, 'open' => Mismatches::counts()];
        ManagerSettings::setState('last_run', $summary);
        return $summary;
    }
}

/** The mismatches the last runs found (mod_iptvos_mismatches). */
final class Mismatches
{
    public const TABLE = 'mod_iptvos_mismatches';

    /**
     * Replaces a panel's mismatches with what a run found: new ones are
     * added, known ones keep their "reviewed" mark, gone ones are removed.
     *
     * @param list<Mismatch> $found
     */
    public static function replace(int $serverId, array $found): void
    {
        $now = Db::stamp();
        $known = [];
        foreach (Db::rows(\WHMCS\Database\Capsule::table(self::TABLE)->where('server_id', $serverId)) as $r) {
            $known[Value::str($r['ref'] ?? null)] = Value::int($r['id'] ?? null);
        }
        $seen = [];
        foreach ($found as $m) {
            $row = [
                'kind' => $m->kind, 'service_id' => $m->serviceId > 0 ? $m->serviceId : null, 'line_id' => $m->lineId > 0 ? $m->lineId : null,
                'order_id' => $m->orderId > 0 ? $m->orderId : null, 'fix' => $m->fix, 'detail' => (string) json_encode($m->detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'last_seen' => $now,
            ];
            if (isset($known[$m->ref])) {
                \WHMCS\Database\Capsule::table(self::TABLE)->where('id', $known[$m->ref])->update($row);
            } else {
                \WHMCS\Database\Capsule::table(self::TABLE)->insert(['server_id' => $serverId, 'ref' => $m->ref, 'first_seen' => $now, 'reviewed_at' => null, 'reviewed_by' => null] + $row);
            }
            $seen[$m->ref] = true;
        }
        foreach ($known as $ref => $id) {
            if (!isset($seen[$ref])) {
                \WHMCS\Database\Capsule::table(self::TABLE)->where('id', $id)->delete();
            }
        }
    }

    /**
     * @param string $kind "" = every kind
     * @return list<array<string,mixed>> open ones first, then by kind and service
     */
    public static function list(string $kind = '', bool $reviewed = false, int $serverId = 0): array
    {
        try {
            $q = \WHMCS\Database\Capsule::table(self::TABLE);
            if (!$reviewed) {
                $q->whereNull('reviewed_at');
            }
            if ($kind !== '') {
                $q->where('kind', $kind);
            }
            if ($serverId > 0) {
                $q->where('server_id', $serverId);
            }
            $rows = Db::rows($q->orderBy('id'));
        } catch (\Throwable) {
            return [];
        }
        $order = array_flip(Mismatch::KINDS);
        usort($rows, static fn (array $a, array $b): int => [($a['reviewed_at'] ?? null) !== null, $order[Value::str($a['kind'] ?? null)] ?? 99, Value::int($a['service_id'] ?? null), Value::int($a['id'] ?? null)]
            <=> [($b['reviewed_at'] ?? null) !== null, $order[Value::str($b['kind'] ?? null)] ?? 99, Value::int($b['service_id'] ?? null), Value::int($b['id'] ?? null)]);
        foreach ($rows as &$r) {
            $d = json_decode(Value::str($r['detail'] ?? null), true);
            $r['detail'] = is_array($d) ? Value::map($d) : [];
        }
        return $rows;
    }

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        foreach (self::list('', true) as $r) {
            if (Value::int($r['id'] ?? null) === $id) {
                return $r;
            }
        }
        return null;
    }

    /** @return array<string,int> kind → open (not reviewed) mismatches, and "all" */
    public static function counts(int $serverId = 0): array
    {
        $out = ['all' => 0];
        foreach (self::list('', false, $serverId) as $r) {
            $k = Value::str($r['kind'] ?? null);
            $out[$k] = ($out[$k] ?? 0) + 1;
            $out['all']++;
        }
        return $out;
    }

    public static function review(int $id, int $adminId): void
    {
        \WHMCS\Database\Capsule::table(self::TABLE)->where('id', $id)->update(['reviewed_at' => Db::stamp(), 'reviewed_by' => $adminId > 0 ? $adminId : null]);
    }

    /** A fixed one is gone until the next run finds it again. */
    public static function resolve(int $id): void
    {
        \WHMCS\Database\Capsule::table(self::TABLE)->where('id', $id)->delete();
    }
}

/**
 * The one-click fixes. Those on the panel's line call the panel directly
 * with the server's key (and are recorded in the activity); "sync" and
 * "create" run the module's own functions through WHMCS (ModuleCustom,
 * ModuleCreate), which record themselves.
 */
final class Fixer
{
    public function __construct(private ActivityLog $log, private int $adminId = 0, private ?Lang $lang = null)
    {
    }

    /**
     * @param array<string,mixed> $m a row of Mismatches::list
     * @return string "success" or the error
     */
    public function apply(array $m, Panel $p, Client $c): string
    {
        $l = $this->lang ?? Lang::get('en');
        $fix = Value::str($m['fix'] ?? null);
        $sid = Value::int($m['service_id'] ?? null);
        $line = Value::int($m['line_id'] ?? null);
        if ($fix === '' || $fix === 'import' || !in_array($fix, Mismatch::FIXES, true)) {
            return $l->t('mgr.fix_none');
        }
        if ($sid <= 0 || ($line <= 0 && $fix !== 'create' && $fix !== 'sync')) {
            return $l->t('mgr.fix_none');
        }
        $start = microtime(true);
        $c->lastIdempotencyKey = '';
        $stamp = Db::now()->getTimestamp();
        try {
            switch ($fix) {
                case 'sync':
                    return self::whmcs('ModuleCustom', ['serviceid' => $sid, 'func_name' => 'SyncFromPanel']);
                case 'create':
                    return self::whmcs('ModuleCreate', ['serviceid' => $sid]);
                case 'relink':
                    $c->setExternalRef($line, (string) $sid, 'whmcs:' . $sid . ':relink:' . $line);
                    $this->record('fix-relink', $sid, $p, 'success', $c, $start);
                    return self::whmcs('ModuleCustom', ['serviceid' => $sid, 'func_name' => 'SyncFromPanel']);
                case 'suspend':
                    $c->suspend($line, 'WHMCS reconciliation', 'whmcs:' . $sid . ':suspend:fix-' . $stamp);
                    break;
                case 'unsuspend':
                    $c->unsuspend($line, 'whmcs:' . $sid . ':unsuspend:fix-' . $stamp);
                    break;
                case 'renew':
                    // the key of the module's own renewal: a renewal of this
                    // invoice that already ran is answered again, not charged
                    $invoice = Services::paidInvoice($sid);
                    $svc = Services::load(0, [$sid])[0] ?? null;
                    $pkg = $svc !== null && $svc->packageId > 0 ? $svc->packageId : null;
                    $c->renew($line, $pkg, 'whmcs:' . $sid . ':renew:' . ($invoice ?? 'fix-' . $stamp));
                    if ($c->replayed && $invoice !== null) {
                        // renewed once for the invoice: done, with a note
                        $this->record('fix-renew', $sid, $p, 'success', $c, $start, $l->t('err.renewed', ['invoice' => $invoice]));
                        return 'success';
                    }
                    break;
                case 'change_package':
                    $svc = Services::load(0, [$sid])[0] ?? null;
                    if ($svc === null || $svc->packageId <= 0) {
                        return $l->t('err.no_package');
                    }
                    $c->changePackage($line, $svc->packageId, 'whmcs:' . $sid . ':change-package:fix-' . $stamp);
                    break;
            }
        } catch (ApiError $e) {
            $this->record('fix-' . $fix, $sid, $p, $e->forWhmcs(), $c, $start);
            return $e->forWhmcs();
        }
        $this->record('fix-' . $fix, $sid, $p, 'success', $c, $start);
        return 'success';
    }

    /** @param array<string,mixed> $values */
    public static function whmcs(string $command, array $values): string
    {
        $r = Value::map(\localAPI($command, $values));
        if (Value::str($r['result'] ?? null) === 'success') {
            return 'success';
        }
        return Value::str($r['message'] ?? null, $command . ' failed');
    }

    private function record(string $action, int $sid, Panel $p, string $result, Client $c, float $start, string $note = ''): void
    {
        $this->log->record(Activity::fromResult(substr(str_replace('_', '-', $action), 0, 32), $sid, $result, $c->lastIdempotencyKey, $p->id, $this->adminId, (int) round((microtime(true) - $start) * 1000), $note));
    }
}
