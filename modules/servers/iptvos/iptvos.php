<?php
/**
 * IPTV OS – WHMCS provisioning module (MIT, see LICENSE).
 *
 * WHMCS creates, suspends, renews and deletes lines in an IPTV OS panel through
 * its Reseller API v1. The server in WHMCS: Hostname = the panel's address,
 * Password (encrypted by WHMCS; not Access Hash, which it keeps unencrypted) =
 * an API key with the "WHMCS / provisioning" preset, Username = the panel's
 * access code (optional, for "Open in panel").
 *
 * The functions here only read WHMCS' $params; the work is in lib/.
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/autoload.php';

use IptvOs\Whmcs\ApiError;
use IptvOs\Whmcs\Client;
use IptvOs\Whmcs\ClientContext;
use IptvOs\Whmcs\ClientView;
use IptvOs\Whmcs\DbActivityLog;
use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\ManagerSettings;
use IptvOs\Whmcs\ModuleCall;
use IptvOs\Whmcs\Provisioner;
use IptvOs\Whmcs\Requirements;
use IptvOs\Whmcs\ServerSync;
use IptvOs\Whmcs\Service;
use IptvOs\Whmcs\ServiceTab;
use IptvOs\Whmcs\Settings;
use IptvOs\Whmcs\UpdatePage;
use IptvOs\Whmcs\Updates;
use IptvOs\Whmcs\Value;
use IptvOs\Whmcs\Whmcs;
use IptvOs\Whmcs\WhmcsStore;

/** @return array<string,string|bool> */
function iptvos_MetaData(): array
{
    return [
        'DisplayName' => 'IPTV OS',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultSSLPort' => '443',
        'DefaultNonSSLPort' => '80',
        // Server Sync (Products/Services › Servers › Sync): a line is matched
        // by its username, its product by the package (Module Settings' first option)
        'ListAccountsUniqueIdentifierDisplayName' => 'Username',
        'ListAccountsUniqueIdentifierField' => 'username',
        'ListAccountsProductField' => 'configoption1',
    ];
}

/** @return array<string,array<string,mixed>> */
function iptvos_ConfigOptions(): array
{
    $l = Lang::forAdmin();
    $defaults = ManagerSettings::load(); // IPTV OS Manager › Settings: the defaults of new products
    $package = static fn (string $name, string $desc, bool $none): array => [
        'FriendlyName' => $l->t('opt.' . $name),
        'Type' => 'dropdown',
        'Loader' => $none ? 'iptvos_PackagesOrNone' : 'iptvos_Packages',
        'SimpleMode' => true,
        'Description' => $l->t($desc),
    ];
    return [
        'package' => $package('package', 'opt.package_desc', false),
        'package_monthly' => $package('package_monthly', 'opt.package_monthly_desc', true),
        'package_quarterly' => $package('package_quarterly', 'opt.package_cycle_desc', true),
        'package_semiannually' => $package('package_semiannually', 'opt.package_cycle_desc', true),
        'package_annually' => $package('package_annually', 'opt.package_cycle_desc', true),
        'kind' => [
            'FriendlyName' => $l->t('opt.kind'),
            'Type' => 'dropdown',
            'Options' => ['line' => $l->t('opt.kind_line'), 'mag' => $l->t('opt.kind_mag')],
            'Default' => $defaults->get('line_kind'),
            'SimpleMode' => true,
            'Description' => $l->t('opt.kind_desc'),
        ],
        'username_style' => [
            'FriendlyName' => $l->t('opt.username_style'),
            'Type' => 'dropdown',
            'Options' => ['whmcs' => $l->t('opt.username_whmcs'), 'random' => $l->t('opt.username_random'), 'email' => $l->t('opt.username_email')],
            'Default' => $defaults->get('username_style'),
            'SimpleMode' => true,
        ],
        'trial' => [
            'FriendlyName' => $l->t('opt.trial'),
            'Type' => 'yesno',
            'SimpleMode' => true,
            'Description' => $l->t('opt.trial_desc'),
        ],
    ];
}

/**
 * @param array<string,mixed> $params
 * @return array<int|string,string>
 */
function iptvos_Packages(array $params): array
{
    return iptvos_loadPackages($params, false);
}

/**
 * @param array<string,mixed> $params
 * @return array<int|string,string>
 */
function iptvos_PackagesOrNone(array $params): array
{
    return iptvos_loadPackages($params, true);
}

/**
 * @param array<string,mixed> $params
 * @return array<int|string,string>
 */
function iptvos_loadPackages(array $params, bool $withNone): array
{
    $l = Lang::forAdmin();
    // kept for IPTV OS Manager › Settings' minutes (with the addon active): every product page asks for the list
    $minutes = ServiceTab::addonActive() ? ManagerSettings::load()->int('package_cache') : 0;
    $key = 'packages_' . substr(hash('sha256', iptvos_key($params) . '|' . Value::str($params['serverhostname'] ?? null) . '|' . $l->code . '|' . ($withNone ? '1' : '0')), 0, 16);
    $kept = Value::map(ManagerSettings::state($key));
    if ($minutes > 0 && Value::int($kept['at'] ?? null) > time() - 60 * $minutes && is_array($kept['options'] ?? null)) {
        $out = [];
        foreach (Value::map($kept['options']) as $id => $label) {
            $out[$id] = Value::str($label);
        }
        return $out;
    }
    try {
        $options = iptvos_provisioner($params, $l)->packageOptions($withNone);
    } catch (ApiError $e) {
        throw new \Exception('IPTV OS: ' . $e->forWhmcs()); // WHMCS shows it at the dropdown
    }
    if ($minutes > 0) {
        try {
            ManagerSettings::setState($key, ['at' => time(), 'options' => $options]);
        } catch (\Throwable) {
            // not kept: asked again next time
        }
    }
    return $options;
}

/**
 * WHMCS' Server Sync: every line of the server's panel account as an
 * account WHMCS can import or link (by username).
 *
 * @param array<string,mixed> $params
 * @return array{success:bool,error?:string,accounts?:list<array<string,string>>}
 */
function iptvos_ListAccounts(array $params): array
{
    try {
        $lines = iptvos_provisioner($params, Lang::forAdmin())->client()->allLines();
    } catch (ApiError $e) {
        return ['success' => false, 'error' => $e->forWhmcs()];
    }
    return ['success' => true, 'accounts' => ServerSync::accounts($lines)];
}

/**
 * The server's Test Connection: this WHMCS and PHP first, then the panel.
 *
 * @param array<string,mixed> $params
 * @return array{success:bool,error:string}
 */
function iptvos_TestConnection(array $params): array
{
    $l = Lang::forAdmin();
    $problem = Requirements::problem($l);
    if ($problem !== null) {
        return ['success' => false, 'error' => $problem];
    }
    $p = iptvos_provisioner($params, $l);
    $r = $p->testConnection();
    $serverId = Value::int($params['serverid'] ?? null);
    $updates = new Updates();
    $updates->record($serverId, $p->lastPing);
    $note = UpdatePage::note($l, $updates, $serverId);
    if (!$r['success'] && $note !== '') {
        // WHMCS shows only its own text on success; on failure the note goes with the error
        $r['error'] .= ' – ' . html_entity_decode(strip_tags($note), ENT_QUOTES, 'UTF-8');
    }
    return $r;
}

/** @param array<string,mixed> $params */
function iptvos_CreateAccount(array $params): string
{
    return iptvos_call($params, 'create', static fn (Provisioner $p, Service $s): string => $p->create($s));
}

/** @param array<string,mixed> $params */
function iptvos_SuspendAccount(array $params): string
{
    return iptvos_call($params, 'suspend', static fn (Provisioner $p, Service $s): string => $p->suspend($s));
}

/** @param array<string,mixed> $params */
function iptvos_UnsuspendAccount(array $params): string
{
    return iptvos_call($params, 'unsuspend', static fn (Provisioner $p, Service $s): string => $p->unsuspend($s));
}

/** @param array<string,mixed> $params */
function iptvos_TerminateAccount(array $params): string
{
    return iptvos_call($params, 'terminate', static fn (Provisioner $p, Service $s): string => $p->terminate($s));
}

/** @param array<string,mixed> $params */
function iptvos_Renew(array $params): string
{
    return iptvos_call($params, 'renew', static fn (Provisioner $p, Service $s): string => $p->renew($s));
}

/** @param array<string,mixed> $params */
function iptvos_ChangePackage(array $params): string
{
    return iptvos_call($params, 'change-package', static fn (Provisioner $p, Service $s): string => $p->changePackage($s));
}

/** @param array<string,mixed> $params */
function iptvos_ChangePassword(array $params): string
{
    return iptvos_call($params, 'password', static fn (Provisioner $p, Service $s): string => $p->changePassword($s));
}

/** @return array<string,string> */
function iptvos_AdminCustomButtonArray(): array
{
    return [Lang::forAdmin()->t('admin.btn_sync') => 'SyncFromPanel'];
}

/** @param array<string,mixed> $params */
function iptvos_SyncFromPanel(array $params): string
{
    return iptvos_call($params, 'sync', static fn (Provisioner $p, Service $s): string => $p->sync($s));
}

/**
 * The client area may call ResetPassword, but WHMCS shows no button for it:
 * WHMCS' buttons are links (GET, no token), and a page elsewhere could open
 * one for a signed-in client. The service page has a form instead (overview.tpl).
 *
 * @return array<string,string>
 */
function iptvos_ClientAreaAllowedFunctions(): array
{
    return [Lang::forClient()->t('client.btn_reset') => 'ResetPassword'];
}

/** @param array<string,mixed> $params */
function iptvos_ResetPassword(array $params): string
{
    $l = Lang::forClient($params);
    if (strtoupper(Value::str($_SERVER['REQUEST_METHOD'] ?? null)) !== 'POST' || !Whmcs::tokenOk($_POST['token'] ?? null)) {
        return $l->t('client.reset_form');
    }
    return iptvos_call($params, 'reset-password', static fn (Provisioner $p, Service $s): string => $p->resetPassword($s), $l);
}

/**
 * @param array<string,mixed> $params
 * @return array<string,string>
 */
function iptvos_AdminServicesTabFields(array $params): array
{
    $l = Lang::forAdmin();
    $p = iptvos_provisioner($params, $l);
    $service = iptvos_service($params);
    $fields = $p->adminFields($service);
    $serverId = Value::int($params['serverid'] ?? null);
    $updates = new Updates();
    $updates->record($serverId, $p->lastPing);
    $note = UpdatePage::note($l, $updates, $serverId);
    if ($note !== '') {
        $fields[$l->t('update.field')] = $note;
    }
    // with IPTV OS Manager: Open in panel (one-time sign-in), the sync state, the actions
    return ServiceTab::extend($fields, $service, Value::strings($p->lastPing['scopes'] ?? null), $l);
}

/**
 * @param array<string,mixed> $params
 * @return array{tabOverviewModuleOutputTemplate:string,templateVariables:array<string,mixed>}
 */
function iptvos_ClientArea(array $params): array
{
    $l = Lang::forClient($params);
    $raw = iptvos_provisioner($params, $l)->clientArea(iptvos_service($params));
    $vars = ClientView::build($raw, $l, ClientContext::fromParams($params));
    $vars['serviceid'] = Value::int($params['serviceid'] ?? null);
    $vars['lang'] = $l->section('client.');
    return [
        'tabOverviewModuleOutputTemplate' => 'templates/overview.tpl',
        'templateVariables' => $vars,
    ];
}

/**
 * A module function with its activity (mod_iptvos_activity, when the addon
 * made the table). Its answers are in the admin's language.
 *
 * @param array<string,mixed> $params
 * @param callable(Provisioner,Service):string $fn
 */
function iptvos_call(array $params, string $action, callable $fn, ?Lang $lang = null): string
{
    $p = iptvos_provisioner($params, $lang ?? Lang::forAdmin());
    $call = new ModuleCall($p, new DbActivityLog([iptvos_key($params)]), Value::int($params['serverid'] ?? null), Whmcs::adminId());
    return $call->run($action, iptvos_service($params), $fn);
}

/**
 * The API key of the server: Access Hash, else Password.
 *
 * @param array<string,mixed> $params
 */
function iptvos_key(array $params): string
{
    return Client::serverKey($params);
}

/**
 * The Provisioner of the server in $params.
 *
 * @param array<string,mixed> $params
 */
function iptvos_provisioner(array $params, Lang $lang): Provisioner
{
    return new Provisioner(Client::forServer($params, $lang), new WhmcsStore($params, $lang), iptvos_key($params), lang: $lang);
}

/**
 * The service in $params.
 *
 * @param array<string,mixed> $params
 */
function iptvos_service(array $params): Service
{
    $opts = Value::map($params['configoptions'] ?? null);
    $fields = Value::map($params['customfields'] ?? null);
    $mac = Value::str($opts['MAC address'] ?? $fields['MAC address'] ?? $fields['MAC'] ?? null);
    $model = $params['model'] ?? null;
    $cycle = is_object($model) && isset($model->billingcycle) ? Value::str($model->billingcycle) : Value::str($params['billingcycle'] ?? null);
    $client = Value::map($params['clientsdetails'] ?? null);
    return new Service(
        id: Value::int($params['serviceid'] ?? null),
        settings: Settings::fromParams($params),
        username: Value::str($params['username'] ?? null),
        password: Value::str($params['password'] ?? null),
        clientEmail: Value::str($client['email'] ?? null),
        cycle: $cycle,
        mac: $mac,
        suspendReason: Value::str($params['suspendreason'] ?? null),
        accessCode: trim(Value::str($params['serverusername'] ?? null), " /"),
    );
}
