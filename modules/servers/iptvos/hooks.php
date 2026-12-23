<?php
/**
 * IPTV OS – the provisioning module's hooks (MIT, see LICENSE). WHMCS loads
 * this file while the module is in use.
 *
 * EmailPreSend: the welcome e-mail "IPTV access details" (installed by the
 * setup wizard of IPTV OS Manager) gets the line's merge fields
 * {$iptv_server}, {$iptv_line_type}, {$iptv_m3u} and {$iptv_portal}
 * (lib/setup/WelcomeMail.php). Other e-mails are left alone.
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/autoload.php';

add_hook('EmailPreSend', 1, static function (array $vars): array {
    return \IptvOs\Whmcs\WelcomeMail::mergeFields(\IptvOs\Whmcs\Value::map($vars));
});
