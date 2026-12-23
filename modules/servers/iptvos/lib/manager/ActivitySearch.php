<?php
// The activity (mod_iptvos_activity) as the addon shows it: filtered by
// service, action, result, panel and day, a page at a time, and as CSV.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class ActivitySearch
{
    public const PAGE = 50;
    /** The CSV's most rows. */
    public const CSV_MAX = 20000;

    /**
     * @param array<string,mixed> $in the form: q, action, result, server, from, to
     */
    public function __construct(private array $in = [])
    {
    }

    /** @return array<string,string> the filters as given, for the form and the links */
    public function filters(): array
    {
        $out = [];
        foreach (['q', 'action', 'result', 'server', 'from', 'to'] as $k) {
            $v = trim(Value::str($this->in[$k] ?? null));
            if ($v !== '') {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    private function query(): \Illuminate\Database\Query\Builder
    {
        $f = $this->filters();
        $q = \WHMCS\Database\Capsule::table(Activity::TABLE);
        $term = $f['q'] ?? '';
        if ($term !== '') {
            if (ctype_digit(ltrim($term, '#'))) {
                $q->where('service_id', (int) ltrim($term, '#'));
            } elseif (str_starts_with($term, 'whmcs:')) {
                $q->where('idempotency_key', 'like', $term . '%');
            } else {
                $q->where('error_code', $term);
            }
        }
        if (isset($f['action'])) {
            $q->where('action', $f['action']);
        }
        if (in_array($f['result'] ?? '', ['success', 'error'], true)) {
            $q->where('result', $f['result']);
        }
        if (ctype_digit($f['server'] ?? '')) {
            $q->where('server_id', (int) $f['server']);
        }
        foreach (['from' => ['>=', ' 00:00:00'], 'to' => ['<=', ' 23:59:59']] as $k => [$op, $time]) {
            if (preg_match('/^\d{4}-\d\d-\d\d$/', $f[$k] ?? '')) {
                $q->where('created_at', $op, $f[$k] . $time);
            }
        }
        return $q;
    }

    public function total(): int
    {
        try {
            return $this->query()->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @return list<array<string,mixed>> newest first */
    public function page(int $page = 1, int $size = self::PAGE): array
    {
        try {
            return Db::rows($this->query()->orderBy('id', 'desc')->limit($size)->offset(max(0, $page - 1) * $size));
        } catch (\Throwable) {
            return [];
        }
    }

    /** The actions the module and the addon record, for the filter. */
    public const ACTIONS = [
        'create', 'suspend', 'unsuspend', 'terminate', 'renew', 'change-package', 'password', 'sync', 'reset-password',
        'import', 'welcome', 'fix-relink', 'fix-suspend', 'fix-unsuspend', 'fix-renew', 'fix-change-package',
    ];

    /**
     * The filtered activity as CSV (UTF-8, comma, a header line). A cell
     * that starts like a formula gets a quote, so a spreadsheet does not run it.
     *
     * @param array<int,string> $panels server id → name
     */
    public function csv(array $panels = []): string
    {
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            return '';
        }
        fputcsv($out, ['id', 'time_utc', 'action', 'service_id', 'panel', 'admin_id', 'result', 'error_code', 'message', 'idempotency_key', 'duration_ms'], ',', '"', '');
        try {
            $rows = Db::rows($this->query()->orderBy('id', 'desc')->limit(self::CSV_MAX));
        } catch (\Throwable) {
            $rows = [];
        }
        foreach ($rows as $r) {
            $server = Value::int($r['server_id'] ?? null);
            fputcsv($out, array_map([self::class, 'cell'], [
                Value::str($r['id'] ?? null), Value::str($r['created_at'] ?? null), Value::str($r['action'] ?? null),
                Value::str($r['service_id'] ?? null), $panels[$server] ?? ($server > 0 ? (string) $server : ''), Value::str($r['admin_id'] ?? null),
                Value::str($r['result'] ?? null), Value::str($r['error_code'] ?? null), Value::str($r['message'] ?? null),
                Value::str($r['idempotency_key'] ?? null), Value::str($r['duration_ms'] ?? null),
            ]), ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    public static function cell(string $v): string
    {
        return $v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $v : $v;
    }
}
