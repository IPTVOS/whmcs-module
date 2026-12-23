<?php
/**
 * IPTV OS Manager's hooks (WHMCS loads them while the addon is active):
 * the admin dashboard's widget (the panels' credits, open mismatches, failed
 * calls, the last error and the update notice), and the daily cron: the
 * reconciliation with its summary e-mail and the low-credit alert
 * (lib/manager/Jobs.php), and the update check, which asks the panels (at
 * most every 12 hours) and, when the addon's setting says so, e-mails the
 * admins once per new module version. EmailPreSend: during an import of
 * the panel's lines, WHMCS' admin "New Order Notification" of each line's
 * order is held back (lib/manager/Import.php).
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use IptvOs\Whmcs\Cron;
use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\ManagerSettings;
use IptvOs\Whmcs\PanelServer;
use IptvOs\Whmcs\Roles;
use IptvOs\Whmcs\UpdatePage;
use IptvOs\Whmcs\Updates;
use IptvOs\Whmcs\Value;
use IptvOs\Whmcs\Whmcs;
use IptvOs\Whmcs\WidgetView;

$iptvosLib = dirname(__DIR__, 2) . '/servers/iptvos/lib/autoload.php';
if (!is_file($iptvosLib)) {
    return; // the addon's page tells what is missing
}
require_once $iptvosLib;

if (class_exists(\WHMCS\Module\AbstractWidget::class) && !class_exists('IptvOsWidget', false)) {
    /** The dashboard widget. */
    final class IptvOsWidget extends \WHMCS\Module\AbstractWidget
    {
        protected $title = 'IPTV OS';
        protected $description = 'Credits per panel, open mismatches, failed calls, the last error and module updates of the IPTV OS module.';
        protected $weight = 150;
        protected $columns = 1;
        protected $cache = false;

        /** @return array<string,mixed> */
        public function getData()
        {
            if (!Roles::canSee(Roles::of(Whmcs::adminId()))) {
                return ['hidden' => true];
            }
            $data = WidgetView::data(ManagerSettings::load());
            $updates = new Updates();
            $updates->refresh(PanelServer::all(), UpdatePage::pingClient(...));
            $data['update'] = $updates->available() !== null ? UpdatePage::widget(Lang::forAdmin(), $updates) : '';
            return $data;
        }

        /** @param array<string,mixed> $data */
        public function generateOutput($data)
        {
            $l = Lang::forAdmin();
            if (!empty(Value::map($data)['hidden'])) {
                return '<div class="widget-content-padded">' . htmlspecialchars($l->t('mgr.no_access'), ENT_QUOTES, 'UTF-8') . '</div>';
            }
            return WidgetView::render($l, Value::map($data));
        }
    }
}

if (class_exists('IptvOsWidget', false)) {
    add_hook('AdminHomeWidgets', 1, static fn (): IptvOsWidget => new IptvOsWidget());
}

add_hook('EmailPreSend', 1, static fn (array $vars): array => \IptvOs\Whmcs\Importer::emailPreSend(Value::map($vars)));

add_hook('DailyCronJob', 1, static function (): void {
    iptvos_hook_daily();
});

/** The daily cron: the panels are asked when due, the admins e-mailed when the addon's setting is on. */
function iptvos_hook_daily(): void
{
    try {
        $updates = new Updates();
        $updates->refresh(PanelServer::all(), UpdatePage::pingClient(...));
        if (Value::bool(Whmcs::addonSetting('update_email'))) {
            UpdatePage::mailAdmins(Lang::get(Whmcs::setting('Language')), $updates);
        }
    } catch (\Throwable) {
        // the cron goes on; the widget shows what the check found
    }
    try {
        Cron::daily(ManagerSettings::load());
    } catch (\Throwable $e) {
        if (function_exists('logActivity')) {
            \logActivity('IPTV OS Manager: the daily run failed: ' . $e->getMessage());
        }
    }
}
