<?php
// The admin's service tab with IPTV OS Manager active: "Open in panel" as a
// one-time sign-in link (the key needs panel:login), whether the service is
// in sync, and Reset password / Resend welcome e-mail. The tab sits inside
// WHMCS' own service form, so its buttons post a form of their own (made by
// a few lines of script) to the addon instead of nesting a <form>; the
// addon's Reconciliation page shows the result.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class ServiceTab
{
    public const LINK = 'addonmodules.php?module=iptvos';

    /** Whether IPTV OS Manager is active (WHMCS keeps its version while it is). */
    public static function addonActive(): bool
    {
        try {
            return Value::str(\WHMCS\Database\Capsule::table('tbladdonmodules')->where('module', 'iptvos')->where('setting', 'version')->value('value')) !== '';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param array<string,string> $fields the provisioning module's (label → HTML)
     * @param list<string> $scopes the key's
     * @return array<string,string>
     */
    public static function extend(array $fields, Service $s, array $scopes, Lang $l): array
    {
        if (!self::addonActive() || $s->id <= 0) {
            return $fields;
        }
        $settings = ManagerSettings::load();
        $role = Roles::of(Whmcs::adminId());
        $fix = Roles::may($settings, 'fix', $role);
        $post = static function (array $values, string $label, string $icon, bool $primary = false, bool $blank = false) use ($s): string {
            $values += ['iptvos_csrf' => Csrf::token(), 'services[]' => (string) $s->id, 'service' => (string) $s->id];
            if (function_exists('generate_token')) {
                $values['token'] = \generate_token('plain');
            }
            return '<button type="button" class="btn btn-' . ($primary ? 'primary' : 'default') . ' btn-sm" data-iptvos-post="' . Html::e((string) json_encode($values)) . '"'
                . ($blank ? ' data-iptvos-blank="1"' : '') . ' onclick="iptvosPost(this)"><i class="fas fa-' . $icon . '"></i> ' . Html::e($label) . '</button> ';
        };
        $script = '<script>function iptvosPost(b){var f=document.createElement("form"),v=JSON.parse(b.getAttribute("data-iptvos-post"));f.method="post";f.action="' . self::LINK . '&page=reconcile";'
            . 'if(b.getAttribute("data-iptvos-blank")){f.target="_blank";}for(var k in v){var i=document.createElement("input");i.type="hidden";i.name=k;i.value=v[k];f.appendChild(i);}document.body.appendChild(f);f.submit();f.remove();}</script>';
        $open = $l->t('admin.open');
        if ($fix && in_array('panel:login', $scopes, true)) {
            $fields[$open] = $post(['do' => 'sso'], $open, 'external-link-alt', true, true) . '<span class="help-block" style="margin:4px 0 0">' . Html::e($l->t('mgr.st_sso_hint')) . '</span>' . $script;
        } elseif ($fix) {
            $fields[$open] = ($fields[$open] ?? '') . '<span class="help-block" style="margin:4px 0 0">' . Html::e($l->t('mgr.st_sso_scope')) . '</span>';
        }
        $open = array_values(array_filter(Mismatches::list(), static fn (array $r): bool => Value::int($r['service_id'] ?? null) === $s->id));
        $last = Value::map(ManagerSettings::state('last_run'));
        $fields[$l->t('mgr.st_sync')] = $open === []
            ? Html::chip('ok', $l->t('mgr.st_in_sync')) . (isset($last['at']) ? ' <span class="iptvos-muted">' . Html::e($l->t('mgr.kpi_last_check', ['when' => Html::when(Value::str($last['at']))])) . '</span>' : '')
            : '<a href="' . Html::e(self::LINK . '&page=reconcile') . '">' . Html::chip('warn', $l->t('mgr.st_open', ['n' => count($open)])) . '</a> '
                . Html::e(implode(', ', array_map(static fn (array $r): string => $l->t('mgr.kind_' . Value::str($r['kind'] ?? null)), $open)));
        if ($fix) {
            $fields[$l->t('mgr.st_actions')] = $post(['do' => 'bulk', 'action' => 'reset'], $l->t('mgr.bulk_reset'), 'key') . $post(['do' => 'bulk', 'action' => 'welcome'], $l->t('mgr.bulk_welcome'), 'envelope') . (str_contains(implode('', $fields), 'function iptvosPost') ? '' : $script);
        }
        return $fields;
    }
}
