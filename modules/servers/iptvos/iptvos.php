<?php
/**
 * IPTV OS – WHMCS provisioning module (MIT, see LICENSE).
 *
 * WHMCS creates, suspends, renews and deletes lines in an IPTV OS panel through
 * its Reseller API v1. The server in WHMCS: Hostname = the panel's address,
 * Access Hash (or Password) = an API key with the "WHMCS / provisioning"
 * preset, Username = the panel's access code (optional, for "Open in panel").
 *
 * The functions here only read WHMCS' $params; the work is in lib/.
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/autoload.php';

use IptvOs\Whmcs\Client;
use IptvOs\Whmcs\CurlTransport;
use IptvOs\Whmcs\Module;
use IptvOs\Whmcs\Provisioner;
use IptvOs\Whmcs\Service;
use IptvOs\Whmcs\Settings;
use IptvOs\Whmcs\WhmcsStore;

function iptvos_MetaData(): array
{
    return [
        'DisplayName' => 'IPTV OS',
        'APIVersion' => '1.1',
        'RequiresServer' => true,
        'DefaultSSLPort' => '443',
        'DefaultNonSSLPort' => '80',
    ];
}

function iptvos_ConfigOptions(): array
{
    $package = static fn (string $name, string $desc, bool $none): array => [
        'FriendlyName' => $name,
        'Type' => 'dropdown',
        'Loader' => $none ? 'iptvos_PackagesOrNone' : 'iptvos_Packages',
        'SimpleMode' => true,
        'Description' => $desc,
    ];
    $o = Settings::OPTIONS;
    return [
        'package' => $package($o['package'], 'The panel package of a new line and of every renewal.', false),
        'package_monthly' => $package($o['package_monthly'], 'Optional: when the service is billed monthly.', true),
        'package_quarterly' => $package($o['package_quarterly'], 'Optional: billed quarterly.', true),
        'package_semiannually' => $package($o['package_semiannually'], 'Optional: billed semi-annually.', true),
        'package_annually' => $package($o['package_annually'], 'Optional: billed annually.', true),
        'kind' => [
            'FriendlyName' => $o['kind'],
            'Type' => 'dropdown',
            'Options' => ['line' => 'Line (M3U / Xtream)', 'mag' => 'MAG box'],
            'Default' => 'line',
            'SimpleMode' => true,
            'Description' => 'MAG: the box\'s MAC comes from the configurable option or custom field "MAC address".',
        ],
        'username_style' => [
            'FriendlyName' => $o['username_style'],
            'Type' => 'dropdown',
            'Options' => ['whmcs' => 'The service\'s WHMCS username', 'random' => 'Random', 'email' => 'The client\'s e-mail prefix'],
            'Default' => 'whmcs',
            'SimpleMode' => true,
        ],
        'trial' => [
            'FriendlyName' => $o['trial'],
            'Type' => 'yesno',
            'SimpleMode' => true,
            'Description' => 'A trial package: the line is not renewed.',
        ],
    ];
}

/** @param array<string,mixed> $params */
function iptvos_Packages(array $params): array
{
    return iptvos_loadPackages($params, false);
}

/** @param array<string,mixed> $params */
function iptvos_PackagesOrNone(array $params): array
{
    return iptvos_loadPackages($params, true);
}

/** @param array<string,mixed> $params */
function iptvos_loadPackages(array $params, bool $withNone): array
{
    try {
        return iptvos_provisioner($params)->packageOptions($withNone);
    } catch (\IptvOs\Whmcs\ApiError $e) {
        throw new \Exception('IPTV OS: ' . $e->forWhmcs()); // WHMCS shows it at the dropdown
    }
}

/** @param array<string,mixed> $params */
function iptvos_TestConnection(array $params): array
{
    return iptvos_provisioner($params)->testConnection();
}

/** @param array<string,mixed> $params */
function iptvos_CreateAccount(array $params): string
{
    return iptvos_provisioner($params)->create(iptvos_service($params));
}

/** @param array<string,mixed> $params */
function iptvos_SuspendAccount(array $params): string
{
    return iptvos_provisioner($params)->suspend(iptvos_service($params));
}

/** @param array<string,mixed> $params */
function iptvos_UnsuspendAccount(array $params): string
{
    return iptvos_provisioner($params)->unsuspend(iptvos_service($params));
}

/** @param array<string,mixed> $params */
function iptvos_TerminateAccount(array $params): string
{
    return iptvos_provisioner($params)->terminate(iptvos_service($params));
}

/** @param array<string,mixed> $params */
function iptvos_Renew(array $params): string
{
    return iptvos_provisioner($params)->renew(iptvos_service($params));
}

/** @param array<string,mixed> $params */
function iptvos_ChangePackage(array $params): string
{
    return iptvos_provisioner($params)->changePackage(iptvos_service($params));
}

/** @param array<string,mixed> $params */
function iptvos_ChangePassword(array $params): string
{
    return iptvos_provisioner($params)->changePassword(iptvos_service($params));
}

function iptvos_AdminCustomButtonArray(): array
{
    return ['Sync from panel' => 'SyncFromPanel'];
}

/** @param array<string,mixed> $params */
function iptvos_SyncFromPanel(array $params): string
{
    return iptvos_provisioner($params)->sync(iptvos_service($params));
}

function iptvos_ClientAreaCustomButtonArray(): array
{
    return ['Reset password' => 'ResetPassword'];
}

/** @param array<string,mixed> $params */
function iptvos_ResetPassword(array $params): string
{
    return iptvos_provisioner($params)->resetPassword(iptvos_service($params));
}

/** @param array<string,mixed> $params */
function iptvos_AdminServicesTabFields(array $params): array
{
    return iptvos_provisioner($params)->adminFields(iptvos_service($params));
}

/** @param array<string,mixed> $params */
function iptvos_ClientArea(array $params): array
{
    $vars = iptvos_provisioner($params)->clientArea(iptvos_service($params));
    $vars['serviceid'] = (int) ($params['serviceid'] ?? 0);
    return [
        'tabOverviewModuleOutputTemplate' => 'templates/overview.tpl',
        'templateVariables' => $vars,
    ];
}

/**
 * The Provisioner of the server in $params.
 *
 * @param array<string,mixed> $params
 */
function iptvos_provisioner(array $params): Provisioner
{
    $key = trim((string) ($params['serveraccesshash'] ?? ''));
    if ($key === '') {
        $key = trim((string) ($params['serverpassword'] ?? ''));
    }
    $secure = $params['serversecure'] ?? true;
    $secure = $secure === true || $secure === 'on' || $secure === '1' || $secure === 1;
    $base = Client::baseUrl((string) ($params['serverhostname'] ?? ''), $secure, (string) ($params['serverport'] ?? ''));
    $log = static function (string $action, string $request, string $response, array $secrets): void {
        if (function_exists('logModuleCall')) {
            // the request and answer are masked already; WHMCS masks the rest too
            \logModuleCall('iptvos', $action, $request, $response, '', array_values(array_filter($secrets, static fn (string $s): bool => strlen($s) >= 4)));
        }
    };
    $client = new Client($base, $key, Module::$transport ?? new CurlTransport(), $log);
    return new Provisioner($client, new WhmcsStore($params), $key);
}

/**
 * The service in $params.
 *
 * @param array<string,mixed> $params
 */
function iptvos_service(array $params): Service
{
    $opts = is_array($params['configoptions'] ?? null) ? $params['configoptions'] : [];
    $fields = is_array($params['customfields'] ?? null) ? $params['customfields'] : [];
    $mac = (string) ($opts['MAC address'] ?? $fields['MAC address'] ?? $fields['MAC'] ?? '');
    $model = $params['model'] ?? null;
    $cycle = is_object($model) && isset($model->billingcycle) ? (string) $model->billingcycle : (string) ($params['billingcycle'] ?? '');
    $client = is_array($params['clientsdetails'] ?? null) ? $params['clientsdetails'] : [];
    return new Service(
        id: (int) ($params['serviceid'] ?? 0),
        settings: Settings::fromParams($params),
        username: (string) ($params['username'] ?? ''),
        password: (string) ($params['password'] ?? ''),
        clientEmail: (string) ($client['email'] ?? ''),
        cycle: $cycle,
        mac: $mac,
        suspendReason: (string) ($params['suspendreason'] ?? ''),
        accessCode: trim((string) ($params['serverusername'] ?? ''), " /"),
    );
}
