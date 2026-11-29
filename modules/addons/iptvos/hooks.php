<?php
/**
 * IPTV OS Manager's hooks (WHMCS loads them while the addon is active):
 * the admin dashboard's widget with the update notice, and the daily cron,
 * which asks the panels (at most every 12 hours) and, when the addon's
 * setting says so, e-mails the admins once per new module version.
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\PanelServer;
use IptvOs\Whmcs\UpdatePage;
use IptvOs\Whmcs\Updates;
use IptvOs\Whmcs\Value;
use IptvOs\Whmcs\Whmcs;

$iptvosLib = dirname(__DIR__, 2) . '/servers/iptvos/lib/autoload.php';
if (!is_file($iptvosLib)) {
    return; // the addon's page tells what is missing
}
require_once $iptvosLib;

if (class_exists(\WHMCS\Module\AbstractWidget::class) && !class_exists('IptvOsWidget', false)) {
    /** The dashboard widget: is a newer module available? */
    final class IptvOsWidget extends \WHMCS\Module\AbstractWidget
    {
        protected $title = 'IPTV OS';
        protected $description = 'IPTV OS module updates';
        protected $weight = 150;
        protected $columns = 1;
        protected $cache = false;

        /** @return array<string,mixed> */
        public function getData()
        {
            $updates = new Updates();
            $updates->refresh(PanelServer::all(), UpdatePage::pingClient(...));
            return ['html' => UpdatePage::widget(Lang::forAdmin(), $updates)];
        }

        /** @param array<string,mixed> $data */
        public function generateOutput($data)
        {
            return '<div class="widget-content-padded">' . Value::str($data['html'] ?? null) . '</div>';
        }
    }
}

if (class_exists('IptvOsWidget', false)) {
    add_hook('AdminHomeWidgets', 1, static fn (): IptvOsWidget => new IptvOsWidget());
}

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
}
