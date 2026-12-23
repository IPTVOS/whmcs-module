<?php
// The bulk actions on selected services and the daily run on WHMCS' cron:
// the reconciliation of every panel, the low-credit alert and the summary
// e-mail to the admins when something is off.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Bulk
{
    public const ACTIONS = ['sync', 'welcome', 'reset'];

    public function __construct(private ActivityLog $log, private int $adminId = 0)
    {
    }

    /**
     * Runs an action on each service, through WHMCS' own commands: the
     * module's Sync (ModuleCustom), the product's welcome e-mail (SendEmail),
     * a new password in WHMCS and the panel (ModuleChangePw).
     *
     * @param list<ServiceRow> $services
     * @return array<int,string> service id → "success" or the error
     */
    public function run(string $action, array $services): array
    {
        $out = [];
        foreach ($services as $s) {
            $out[$s->id] = match ($action) {
                'sync' => Fixer::whmcs('ModuleCustom', ['serviceid' => $s->id, 'func_name' => 'SyncFromPanel']),
                'welcome' => $this->welcome($s),
                'reset' => Fixer::whmcs('ModuleChangePw', ['serviceid' => $s->id, 'servicepassword' => Provisioner::randomPassword()]),
                default => 'unknown action',
            };
        }
        return $out;
    }

    private function welcome(ServiceRow $s): string
    {
        $template = '';
        try {
            $id = Value::int(\WHMCS\Database\Capsule::table('tblproducts')->where('id', $s->productId)->value('welcomeemail'));
            if ($id > 0) {
                $template = Value::str(\WHMCS\Database\Capsule::table('tblemailtemplates')->where('id', $id)->value('name'));
            }
        } catch (\Throwable) {
            $template = '';
        }
        $result = $template === ''
            ? Lang::forAdmin()->t('mgr.bulk_no_welcome', ['product' => $s->product])
            : Fixer::whmcs('SendEmail', ['messagename' => $template, 'id' => $s->id]);
        $this->log->record(Activity::fromResult('welcome', $s->id, $result, '', $s->serverId, $this->adminId));
        return $result;
    }
}

final class Cron
{
    /**
     * WHMCS' daily cron (hook DailyCronJob).
     *
     * @param callable(Panel):Client|null $client the tests' clients
     * @return array<string,mixed> what ran
     */
    public static function daily(ManagerSettings $s, ?callable $client = null): array
    {
        $client ??= static fn (Panel $p): Client => Panels::client($p);
        $l = Lang::get(Whmcs::setting('Language'));
        $out = ['reconciled' => false, 'alerts' => [], 'summary_sent' => false];
        if (!\WHMCS\Database\Capsule::schema()->hasTable(Mismatches::TABLE)) {
            return $out; // the addon's tables are not there: activate it again
        }
        if ($s->get('schedule') === 'daily') {
            $run = Reconciler::runAll($s, $client);
            $out['reconciled'] = true;
            $open = Value::int(Value::map($run['open'] ?? null)['all'] ?? null);
            $failed = array_filter(Value::maps(array_values(Value::map($run['panels'] ?? null))), static fn (array $r): bool => empty($r['ok']));
            if (($open > 0 || $failed !== []) && $s->get('alert_to') !== 'none') {
                $out['summary_sent'] = self::mail($s, $l->t('mgr.mail_summary_subject', ['n' => $open]), self::summary($l, $run));
            }
        }
        $sent = Value::map(ManagerSettings::state('alerted'));
        $today = Db::now()->format('Y-m-d');
        foreach (Panels::all() as $p) {
            if ($p->disabled) {
                continue;
            }
            $h = Health::of($p, true, $client($p));
            if (Health::low($s, $h) && Value::str($sent[(string) $p->id] ?? null) !== $today && $s->get('alert_to') !== 'none') {
                $ok = self::mail($s, $l->t('mgr.mail_low_subject', ['panel' => $p->label()]), '<p>' . Html::e($l->t('mgr.mail_low_body', [
                    'panel' => $p->label(), 'credits' => Credits::format($h['credits'] ?? null), 'threshold' => Credits::format(Health::threshold($s, $h)),
                ])) . '</p>');
                if ($ok) {
                    $sent[(string) $p->id] = $today;
                    $out['alerts'][] = $p->id;
                }
            }
        }
        ManagerSettings::setState('alerted', $sent);
        return $out;
    }

    /** @param array<string,mixed> $run Reconciler::runAll's summary */
    public static function summary(Lang $l, array $run): string
    {
        $html = '<p>' . Html::e($l->t('mgr.mail_summary_intro')) . '</p><ul>';
        foreach (Value::map($run['panels'] ?? null) as $id => $raw) {
            $r = Value::map($raw);
            $name = Value::str($r['name'] ?? null);
            $html .= '<li><strong>' . Html::e($name) . '</strong>: ' . Html::e(!empty($r['ok'])
                ? $l->t('mgr.mail_summary_panel', ['n' => Value::int(Mismatches::counts((int) $id)['all'] ?? null)])
                : $l->t('mgr.mail_summary_failed', ['error' => Value::str($r['error'] ?? null)])) . '</li>';
        }
        $html .= '</ul><ul>';
        foreach (Value::map($run['open'] ?? null) as $kind => $n) {
            if ($kind !== 'all') {
                $html .= '<li>' . Html::e($l->t('mgr.kind_' . $kind)) . ': ' . Value::int($n) . '</li>';
            }
        }
        $url = rtrim(Whmcs::setting('SystemURL'), '/');
        return $html . '</ul><p>' . Html::e($l->t('mgr.mail_summary_open')) . ($url !== '' ? ' ' . Html::e($url . '/' . Html::adminFolder() . '/addonmodules.php?module=iptvos&page=reconcile') : '') . '</p>';
    }

    /** An e-mail to the admins of the setting "alert_to" (WHMCS' SendAdminEmail). */
    public static function mail(ManagerSettings $s, string $subject, string $html): bool
    {
        $r = Value::map(\localAPI('SendAdminEmail', ['customsubject' => $subject, 'custommessage' => $html, 'type' => $s->get('alert_to')]));
        return Value::str($r['result'] ?? null) === 'success';
    }
}
