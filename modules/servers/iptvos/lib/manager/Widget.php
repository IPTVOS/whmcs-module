<?php
// The admin home widget (hook AdminHomeWidgets, modules/addons/iptvos/hooks.php):
// credits per panel, open mismatches, failed calls today, the last error and
// the update notice. Its data comes from what the addon keeps (the panels'
// health is checked again after Health::MAX_AGE), so the home page stays fast.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class WidgetView
{
    /**
     * @param callable(Panel):Client|null $client the tests' clients
     * @return array<string,mixed>
     */
    public static function data(ManagerSettings $s, ?callable $client = null): array
    {
        $panels = [];
        foreach (Panels::all() as $p) {
            if ($p->disabled) {
                continue;
            }
            $h = Health::of($p, false, $client !== null ? $client($p) : null);
            $panels[] = [
                'name' => $p->label(), 'ok' => !empty($h['ok']), 'latency_ms' => Value::int($h['latency_ms'] ?? null), 'api_version' => Value::int($h['api_version'] ?? null),
                'credits' => ($h['credits'] ?? null) === null ? null : Value::int($h['credits']), 'low' => Health::low($s, $h), 'error_code' => Value::str($h['error_code'] ?? null),
            ];
        }
        $today = Db::now()->format('Y-m-d') . ' 00:00:00';
        $failed = 0;
        $last = null;
        try {
            $failed = \WHMCS\Database\Capsule::table(Activity::TABLE)->where('result', 'error')->where('created_at', '>=', $today)->count();
            $last = Db::row(\WHMCS\Database\Capsule::table(Activity::TABLE)->where('result', 'error')->orderBy('id', 'desc'));
        } catch (\Throwable) {
            // no table yet
        }
        $names = [];
        foreach (Panels::all() as $p) {
            $names[$p->id] = $p->label();
        }
        return [
            'panels' => $panels,
            'open' => Mismatches::counts()['all'],
            'failed_today' => $failed,
            'last_error' => $last === null ? null : [
                'at' => Value::str($last['created_at'] ?? null), 'code' => Value::str($last['error_code'] ?? null), 'action' => Value::str($last['action'] ?? null),
                'service' => Value::int($last['service_id'] ?? null), 'panel' => $names[Value::int($last['server_id'] ?? null)] ?? '',
            ],
            'update' => Slots::update(),
        ];
    }

    /** @param array<string,mixed> $d */
    public static function render(Lang $l, array $d, string $link = 'addonmodules.php?module=iptvos'): string
    {
        $out = '<link rel="stylesheet" href="../modules/addons/iptvos/assets/iptvos-admin.css?v=' . Html::e(Module::VERSION) . '"><div class="iptvos-widget">';
        $u = Value::map($d['update'] ?? null);
        if ($u !== []) {
            $out .= '<div class="iptvos-widget__note iptvos-widget__note--update"><i class="fas fa-arrow-circle-up" aria-hidden="true"></i><div>'
                . Html::e($l->t('mgr.update_available', ['version' => Value::str($u['version'] ?? null), 'current' => Value::str($u['current'] ?? null)]))
                . ' <a href="' . Html::e(Value::str($u['url'] ?? null)) . '">' . Html::e($l->t('mgr.update_open')) . '</a></div></div>';
        }
        $open = Value::int($d['open'] ?? null);
        $failed = Value::int($d['failed_today'] ?? null);
        $out .= '<div class="iptvos-widget__stats"><a href="' . Html::e(Html::link($link, ['page' => 'reconcile'])) . '"><b' . ($open > 0 ? ' style="color:#b42318"' : '') . '>' . $open . '</b><span>' . Html::e($l->t('mgr.w_open')) . '</span></a>'
            . '<a href="' . Html::e(Html::link($link, ['page' => 'activity', 'result' => 'error', 'from' => Db::now()->format('Y-m-d')])) . '"><b>' . $failed . '</b><span>' . Html::e($l->t('mgr.w_failed')) . '</span></a></div>';
        $panels = Value::maps($d['panels'] ?? null);
        $out .= '<ul class="iptvos-widget__rows">';
        if ($panels === []) {
            $out .= '<li><div class="iptvos-widget__name">' . Html::e($l->t('mgr.no_panels')) . '</div></li>';
        }
        foreach ($panels as $p) {
            $credits = $p['credits'] ?? null;
            $chip = empty($p['ok']) ? Html::chip('danger', $l->t('mgr.unreachable')) : (!empty($p['low']) ? Html::chip('warn', $l->t('mgr.w_low')) : Html::chip('ok', $l->t('mgr.ok')));
            $out .= '<li><div class="iptvos-widget__name">' . Html::e(Value::str($p['name'] ?? null)) . '<small>' . (empty($p['ok']) ? Html::e(Value::str($p['error_code'] ?? null))
                : Value::int($p['latency_ms'] ?? null) . ' ms · v' . Value::int($p['api_version'] ?? null)) . '</small></div>' . $chip
                . '<div class="iptvos-widget__val">' . ($credits === null ? '<span class="iptvos-muted">–</span>' : '<strong' . (!empty($p['low']) ? ' style="color:#93400d"' : '') . '>' . number_format(Value::int($credits)) . '</strong><small>' . Html::e($l->t('mgr.w_credits')) . '</small>') . '</div></li>';
        }
        $out .= '</ul>';
        $e = Value::map($d['last_error'] ?? null);
        if ($e !== []) {
            $out .= '<div class="iptvos-widget__note iptvos-widget__note--error"><i class="fas fa-exclamation-circle" aria-hidden="true"></i><div>' . Html::e($l->t('mgr.w_last_error', [
                'when' => Html::when(Value::str($e['at'] ?? null)), 'code' => Value::str($e['code'] ?? null, $l->t('mgr.error')), 'action' => Value::str($e['action'] ?? null),
                'service' => Value::int($e['service'] ?? null), 'panel' => Value::str($e['panel'] ?? null),
            ])) . '</div></div>';
        }
        return $out . '<div class="iptvos-widget__foot"><a href="' . Html::e($link) . '">' . Html::e($l->t('mgr.w_dashboard')) . '</a><a href="' . Html::e(Html::link($link, ['page' => 'reconcile'])) . '">' . Html::e($l->t('mgr.tab_reconcile')) . '</a></div></div>';
    }
}
