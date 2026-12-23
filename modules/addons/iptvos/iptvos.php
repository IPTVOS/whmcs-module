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

use IptvOs\Whmcs\Access;
use IptvOs\Whmcs\Activity;
use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\Manager;
use IptvOs\Whmcs\Migrations;
use IptvOs\Whmcs\Module;
use IptvOs\Whmcs\Page;
use IptvOs\Whmcs\PanelServer;
use IptvOs\Whmcs\Requirements;
use IptvOs\Whmcs\SetupPage;
use IptvOs\Whmcs\SetupWizard;
use IptvOs\Whmcs\UpdatePage;
use IptvOs\Whmcs\Updater;
use IptvOs\Whmcs\Updates;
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
        // the client area's look (ClientContext reads them) and the update
        // e-mail (hooks.php); the texts come from the shared lang/ (Lang),
        // not WHMCS' addon language files
        'fields' => [
            'client_accent' => [
                'FriendlyName' => $l->t('addon.field_accent'),
                'Type' => 'text',
                'Size' => '10',
                'Default' => '',
                'Description' => $l->t('addon.field_accent_desc'),
            ],
            'client_powered' => [
                'FriendlyName' => $l->t('addon.field_powered'),
                'Type' => 'yesno',
                'Default' => '',
                'Description' => $l->t('addon.field_powered_desc'),
            ],
            'update_email' => [
                'FriendlyName' => $l->t('addon.update_email'),
                'Type' => 'yesno',
                'Default' => '',
                'Description' => $l->t('addon.update_email_desc'),
            ],
        ],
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
    // Addons › IPTV OS Manager in the menu right away (Access, lib/manager/Access.php)
    Access::grant(Whmcs::adminId(), $l->t('addon.name'));
    // WHMCS shows this after Activate; the addon's page then opens the setup
    return ['status' => 'success', 'description' => $l->t('addon.activated') . ' ' . $l->t('setup.activated_hint')];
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
 * that was installed before. An addon activated before 1.0.1 may have no
 * role in the Addons menu: Access gives it the Full Administrator's.
 *
 * @param array<string,mixed> $vars
 */
function iptvos_upgrade(array $vars): void
{
    if (!iptvos_addon_lib()) {
        return;
    }
    (new Migrations(\WHMCS\Database\Capsule::schema()))->upgrade(Value::str($vars['version'] ?? null));
    Access::grant(Whmcs::adminId(), Lang::forAdmin()->t('addon.name'));
}

/**
 * The addon's pages (Addons › IPTV OS Manager): the setup wizard (page=setup;
 * it opens by itself while WHMCS has no IPTV OS server yet), else the update
 * notice on top (UpdatePage; its steps alone with ?update=…), then Dashboard,
 * Reconciliation, Import, Activity and Settings (lib/manager/Manager.php),
 * the status table (with Roll back after an update) below.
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
    $link = Value::str($vars['modulelink'] ?? null, UpdatePage::ADDON_LINK);
    $request = Value::map($_REQUEST);
    $method = Value::str(Value::map($_SERVER)['REQUEST_METHOD'] ?? null, 'GET');
    $get = Value::map($_GET);
    $page = Value::str($get['page'] ?? null);
    if ($page === 'setup' || ($page === '' && SetupWizard::needed())) {
        $wizard = new SetupWizard($link, Whmcs::adminId(), $l);
        iptvos_addon_setup_send($wizard->handle($get, Value::map($_POST), $method));
        return;
    }
    $updates = new UpdatePage($l, new Updates(), Updater::forWhmcs(), PanelServer::all(), $link, Whmcs::adminId());
    $top = $updates->handle($method, $request);
    $problem = Requirements::problem($l);
    $problem = $problem !== null ? '<div class="alert alert-danger">' . htmlspecialchars($problem, ENT_QUOTES, 'UTF-8') . '</div>' : '';
    if (Value::str($request['update'] ?? null) !== '') {
        // an update's step: its result, the status with Roll back
        echo $problem . $top . iptvos_addon_status($l, $updates->backupRow(), $updates->installed ?? Module::VERSION);
        return;
    }
    $m = new Manager($link, Whmcs::adminId(), $l, banner: $top);
    $out = $m->handle($get, Value::map($_POST), $method);
    if (!iptvos_addon_send($out)) {
        echo $problem . $out->html . iptvos_addon_status($l, $updates->backupRow());
    }
}

/**
 * The addon's own links in WHMCS' sidebar ({$addon_module_sidebar}, above
 * the list of addons): the pages, the setup and the updates, each for the
 * roles that may use it (Manager::sidebar).
 *
 * @param array<string,mixed> $vars
 */
function iptvos_sidebar(array $vars): string
{
    if (!iptvos_addon_lib()) {
        return '';
    }
    $get = Value::map($_GET);
    $page = Value::str($get['page'] ?? null);
    $current = match (true) {
        Value::str($get['update'] ?? null) !== '' => 'updates',
        $page === 'setup' || ($page === '' && SetupWizard::needed()) => 'setup',
        default => $page !== '' ? $page : 'dashboard',
    };
    return (new Manager(Value::str($vars['modulelink'] ?? null, UpdatePage::ADDON_LINK), Whmcs::adminId(), Lang::forAdmin()))->sidebar($current);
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
    if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $page->redirect) && !preg_match('~^https?://~i', $page->redirect)) {
        return false; // WHMCS' own pages and http(s) links (Client::panelLink), never javascript: and the like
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

/**
 * The wizard's answer: its HTML, or after a POST the redirect to the next
 * step. WHMCS buffers the addon's output, so nothing was sent yet; where it
 * was, a link does it.
 */
function iptvos_addon_setup_send(SetupPage $page): void
{
    if ($page->redirect === '') {
        echo $page->html;
        return;
    }
    if (headers_sent()) {
        echo '<p><a href="' . htmlspecialchars($page->redirect, ENT_QUOTES, 'UTF-8') . '">Continue</a></p>';
        return;
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Location: ' . $page->redirect, true, 303);
    exit;
}

/**
 * The status table: the module's version, WHMCS, PHP, the activity table
 * and the backup of the last update.
 *
 * @param array{string,string}|null $backup label, HTML
 */
function iptvos_addon_status(Lang $l, ?array $backup = null, string $version = Module::VERSION): string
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
        [$l->t('addon.version'), $version],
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
    if ($backup !== null) {
        $out .= '<tr><th>' . $h($backup[0]) . '</th><td>' . $backup[1] . '</td></tr>';
    }
    return $out . '</tbody></table></div>';
}
