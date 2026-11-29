<?php
/**
 * IPTV OS Manager – the WHMCS addon of the IPTV OS module (MIT, see LICENSE).
 *
 * It comes in the same zip as the provisioning module (modules/servers/iptvos)
 * and uses its library (lib/: the API client, masking, the texts). Activate
 * makes its tables, Upgrade migrates them by version (lib/Migrations.php).
 * The provisioning module works without it.
 *
 * Function names: WHMCS calls the addon's iptvos_<name>, the provisioning
 * module's are iptvos_<Name> too, and PHP's function names ignore case, so
 * none of the names here may be one of the server module's (ModulesTest).
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use IptvOs\Whmcs\Activity;
use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\Manager;
use IptvOs\Whmcs\Migrations;
use IptvOs\Whmcs\Module;
use IptvOs\Whmcs\Page;
use IptvOs\Whmcs\Requirements;
use IptvOs\Whmcs\Value;
use IptvOs\Whmcs\Whmcs;

/** The text for a WHMCS folder without the provisioning module (its library is the addon's). */
function iptvos_addon_nolib(): string
{
    return 'IPTV OS Manager needs the provisioning module in modules/servers/iptvos: unpack the whole zip into the WHMCS folder.';
}

/** Loads the provisioning module's library; false when it is not there. */
function iptvos_addon_lib(): bool
{
    $lib = dirname(__DIR__, 2) . '/servers/iptvos/lib/autoload.php';
    if (!is_file($lib)) {
        return false;
    }
    require_once $lib;
    return true;
}

/** @return array<string,mixed> */
function iptvos_config(): array
{
    if (!iptvos_addon_lib()) {
        return ['name' => 'IPTV OS Manager', 'description' => iptvos_addon_nolib(), 'version' => '0', 'author' => 'IPTV OS', 'fields' => []];
    }
    $l = Lang::forAdmin();
    return [
        'name' => $l->t('addon.name'),
        'description' => $l->t('addon.description'),
        'version' => Module::VERSION,
        'author' => 'IPTV OS',
        'fields' => [], // its texts come from the shared lang/ (Lang), not WHMCS' addon language files
    ];
}

/** @return array{status:string,description:string} */
function iptvos_activate(): array
{
    if (!iptvos_addon_lib()) {
        return ['status' => 'error', 'description' => iptvos_addon_nolib()];
    }
    $l = Lang::forAdmin();
    $problem = Requirements::problem($l);
    if ($problem !== null) {
        return ['status' => 'error', 'description' => $problem];
    }
    try {
        (new Migrations(\WHMCS\Database\Capsule::schema()))->install();
    } catch (\Throwable $e) {
        return ['status' => 'error', 'description' => $l->t('addon.activate_failed', ['error' => $e->getMessage()])];
    }
    return ['status' => 'success', 'description' => $l->t('addon.activated')];
}

/**
 * Off: the tables stay (the activity is a record; activating again keeps it).
 *
 * @return array{status:string,description:string}
 */
function iptvos_deactivate(): array
{
    if (!iptvos_addon_lib()) {
        return ['status' => 'success', 'description' => ''];
    }
    return ['status' => 'success', 'description' => Lang::forAdmin()->t('addon.deactivated')];
}

/**
 * WHMCS calls it once after a newer zip was unpacked, with the version
 * that was installed before.
 *
 * @param array<string,mixed> $vars
 */
function iptvos_upgrade(array $vars): void
{
    if (!iptvos_addon_lib()) {
        return;
    }
    (new Migrations(\WHMCS\Database\Capsule::schema()))->upgrade(Value::str($vars['version'] ?? null));
}

/**
 * The addon's pages (Addons › IPTV OS Manager): Dashboard, Reconciliation,
 * Import, Activity, Settings (lib/manager/Manager.php).
 *
 * @param array<string,mixed> $vars
 */
function iptvos_output(array $vars): void
{
    if (!iptvos_addon_lib()) {
        echo '<div class="alert alert-danger">' . htmlspecialchars(iptvos_addon_nolib(), ENT_QUOTES, 'UTF-8') . '</div>';
        return;
    }
    $l = Lang::forAdmin();
    $m = new Manager(Value::str($vars['modulelink'] ?? null, 'addonmodules.php?module=iptvos'), Whmcs::adminId(), $l);
    $server = Value::map($_SERVER);
    $page = $m->handle(Value::map($_GET), Value::map($_POST), Value::str($server['REQUEST_METHOD'] ?? null, 'GET'));
    if (!iptvos_addon_send($page)) {
        $problem = Requirements::problem($l);
        echo $problem !== null ? '<div class="alert alert-danger">' . htmlspecialchars($problem, ENT_QUOTES, 'UTF-8') . '</div>' : '';
        echo $page->html;
        if (Value::str(Value::map($_GET)['page'] ?? null) === 'settings') {
            echo iptvos_addon_status($l);
        }
    }
}

/**
 * A redirect or a download leaves WHMCS' page: WHMCS buffers the addon's
 * output, so nothing was sent yet. false: an HTML page to print.
 */
function iptvos_addon_send(Page $page): bool
{
    if ($page->redirect === '' && $page->download === null) {
        return false;
    }
    if (headers_sent()) {
        $url = $page->redirect !== '' ? $page->redirect : '';
        echo '<p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Continue</a></p>';
        return true;
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if ($page->redirect !== '') {
        header('Location: ' . $page->redirect, true, 303);
    } elseif ($page->download !== null) {
        header('Content-Type: ' . $page->download['type']);
        header('Content-Disposition: attachment; filename="' . $page->download['name'] . '"');
        header('Cache-Control: no-store');
        echo $page->download['body'];
    }
    exit;
}

/** The status table: the module's version, WHMCS, PHP and the activity table. */
function iptvos_addon_status(Lang $l): string
{
    $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $whmcs = Whmcs::version();
    $problem = Requirements::problem($l, $whmcs);
    try {
        $activity = \WHMCS\Database\Capsule::schema()->hasTable(Activity::TABLE)
            ? $l->t('addon.activity_ready', ['n' => \WHMCS\Database\Capsule::table(Activity::TABLE)->count()])
            : $l->t('addon.activity_missing');
    } catch (\Throwable $e) {
        $activity = $e->getMessage();
    }
    $rows = [
        [$l->t('addon.version'), Module::VERSION],
        [$l->t('addon.whmcs'), ($whmcs !== '' ? $whmcs : $l->t('addon.unknown')) . ($problem === null ? ' – ' . $l->t('addon.supported') : '')],
        [$l->t('addon.php'), PHP_VERSION],
        [$l->t('addon.activity'), $activity],
    ];
    $out = '<div class="iptvos-admin iptvos-addon">';
    if ($problem !== null) {
        $out .= '<div class="alert alert-danger">' . $h($problem) . '</div>';
    }
    $out .= '<h2>' . $h($l->t('addon.status')) . '</h2><table class="table table-condensed" style="max-width:40rem"><tbody>';
    foreach ($rows as [$k, $v]) {
        $out .= '<tr><th style="width:14rem">' . $h($k) . '</th><td>' . $h($v) . '</td></tr>';
    }
    return $out . '</tbody></table></div>';
}
