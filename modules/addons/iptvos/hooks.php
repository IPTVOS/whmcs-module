<?php
/**
 * IPTV OS Manager's hooks (WHMCS loads them while the addon is active): the
 * daily reconciliation and alerts on WHMCS' cron, and the admin home widget.
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

if (is_file(dirname(__DIR__, 2) . '/servers/iptvos/lib/autoload.php')) {
    require_once dirname(__DIR__, 2) . '/servers/iptvos/lib/autoload.php';

    add_hook('DailyCronJob', 1, static function (array $vars): void {
        try {
            \IptvOs\Whmcs\Cron::daily(\IptvOs\Whmcs\ManagerSettings::load());
        } catch (\Throwable $e) {
            if (function_exists('logActivity')) {
                \logActivity('IPTV OS Manager: the daily run failed: ' . $e->getMessage());
            }
        }
    });

    add_hook('AdminHomeWidgets', 1, static function (): IptvOsManagerWidget {
        return new IptvOsManagerWidget();
    });

    /** The widget on WHMCS' admin home (Dashboard). */
    final class IptvOsManagerWidget extends \WHMCS\Module\AbstractWidget
    {
        protected $title = 'IPTV OS';
        protected $description = 'Credits per panel, open mismatches, failed calls and the last error of the IPTV OS module.';
        protected $weight = 150;
        protected $columns = 1;
        protected $cache = false;

        /** @return array<string,mixed> */
        public function getData()
        {
            if (!\IptvOs\Whmcs\Roles::canSee(\IptvOs\Whmcs\Roles::of(\IptvOs\Whmcs\Whmcs::adminId()))) {
                return ['hidden' => true];
            }
            return \IptvOs\Whmcs\WidgetView::data(\IptvOs\Whmcs\ManagerSettings::load());
        }

        /** @param array<string,mixed> $data */
        public function generateOutput($data)
        {
            $l = \IptvOs\Whmcs\Lang::forAdmin();
            if (!empty($data['hidden'])) {
                return '<div class="widget-content-padded">' . htmlspecialchars($l->t('mgr.no_access'), ENT_QUOTES, 'UTF-8') . '</div>';
            }
            return \IptvOs\Whmcs\WidgetView::render($l, $data);
        }
    }
}
