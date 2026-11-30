<?php
// What the module reads from WHMCS itself: its settings, its version, the
// admin's language. Outside WHMCS (the tests without their fakes) each answers
// "unknown" instead of failing.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Whmcs
{
    /** null = ask WHMCS; the tests put a version here. */
    public static ?string $version = null;

    /** A setting of WHMCS (tblconfiguration, else $CONFIG), "" when there is none. */
    public static function setting(string $name): string
    {
        try {
            if (class_exists(\WHMCS\Config\Setting::class)) {
                $v = Value::str(\WHMCS\Config\Setting::getValue($name));
                if ($v !== '') {
                    return $v;
                }
            }
        } catch (\Throwable) {
            // no database (yet): as if unset
        }
        $config = Value::map($GLOBALS['CONFIG'] ?? null);
        return Value::str($config[$name] ?? null);
    }

    /** WHMCS' version ("9.0.1"), "" when it cannot be told. */
    public static function version(): string
    {
        if (self::$version !== null) {
            return self::$version;
        }
        try {
            if (class_exists(\WHMCS\Application::class)) {
                $v = \WHMCS\Application::getInstance()->getVersion()->getCanonical();
                if ($v !== '') {
                    return $v;
                }
            }
        } catch (\Throwable) {
            // older or changed API: the setting below
        }
        return self::setting('Version');
    }

    /** The language of a WHMCS admin (tbladmins), "" when unknown. */
    public static function adminLanguage(int $adminId): string
    {
        if ($adminId <= 0 || !class_exists(\WHMCS\Database\Capsule::class)) {
            return '';
        }
        try {
            return Value::str(\WHMCS\Database\Capsule::table('tbladmins')->where('id', $adminId)->value('language'));
        } catch (\Throwable) {
            return '';
        }
    }

    /** The newest unpaid invoice of a service, 0 for none. */
    public static function unpaidInvoiceId(int $serviceId): int
    {
        if ($serviceId <= 0 || !class_exists(\WHMCS\Database\Capsule::class)) {
            return 0;
        }
        try {
            return Value::int(\WHMCS\Database\Capsule::table('tblinvoiceitems')
                ->join('tblinvoices', 'tblinvoices.id', '=', 'tblinvoiceitems.invoiceid')
                ->where('tblinvoiceitems.relid', $serviceId)
                ->where('tblinvoiceitems.type', 'Hosting')
                ->where('tblinvoices.status', 'Unpaid')
                ->max('tblinvoices.id'));
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Whether a product has products to upgrade to (tblproduct_upgrade_products). */
    public static function hasUpgrades(int $productId): bool
    {
        if ($productId <= 0 || !class_exists(\WHMCS\Database\Capsule::class)) {
            return false;
        }
        try {
            return \WHMCS\Database\Capsule::table('tblproduct_upgrade_products')->where('product_id', $productId)->count() > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether WHMCS offers the service's on-demand renewal now, as its own
     * Renew button does: renewals switched on (Settings › Ordering or the
     * product's override), the cycle allowed, today inside the renewal period.
     * WHMCS decides (ServiceOnDemandRenewal); without it, false.
     */
    public static function renewable(int $serviceId): bool
    {
        if ($serviceId <= 0 || !class_exists(\WHMCS\Service\ServiceOnDemandRenewal::class)) {
            return false;
        }
        try {
            return \WHMCS\Service\ServiceOnDemandRenewal::factoryByServiceId($serviceId)?->isRenewable() ?? false;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The path of a WHMCS route (its routePath(), with the folder), "" when WHMCS has no such route. */
    public static function routePath(string $route, int|string ...$args): string
    {
        if (!function_exists('routePath')) {
            return '';
        }
        try {
            return Value::str(\routePath($route, ...$args));
        } catch (\Throwable) {
            return '';
        }
    }

    /** A setting of the addon IPTV OS Manager (tbladdonmodules), "" when unset or not active. */
    public static function addonSetting(string $name): string
    {
        if (!class_exists(\WHMCS\Database\Capsule::class)) {
            return '';
        }
        try {
            return Value::str(\WHMCS\Database\Capsule::table('tbladdonmodules')
                ->where('module', 'iptvos')->where('setting', $name)->value('value'));
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * WHMCS' path on its host without the trailing slash ("" at the root,
     * "/billing" in a folder), from the System URL; null when it is not set.
     */
    public static function webRoot(): ?string
    {
        $url = self::setting('SystemURL');
        if ($url === '') {
            return null;
        }
        $path = parse_url($url, PHP_URL_PATH);
        return rtrim(is_string($path) ? $path : '', '/');
    }

    /** The logged-in WHMCS admin, 0 for none (the client area, the cron). */
    public static function adminId(): int
    {
        return isset($_SESSION) ? Value::int(Value::map($_SESSION)['adminid'] ?? null) : 0;
    }

    /** Saves a setting of WHMCS (tblconfiguration); false when it cannot. */
    public static function saveSetting(string $name, string $value): bool
    {
        try {
            if (class_exists(\WHMCS\Config\Setting::class)) {
                \WHMCS\Config\Setting::setValue($name, $value);
                return true;
            }
        } catch (\Throwable) {
            // no database: the notice is asked again next time
        }
        return false;
    }

    /** Whether the admin has WHMCS' built-in Full Administrator role (role 1). */
    public static function isFullAdmin(int $adminId): bool
    {
        if ($adminId <= 0 || !class_exists(\WHMCS\Database\Capsule::class)) {
            return false;
        }
        try {
            return Value::int(\WHMCS\Database\Capsule::table('tbladmins')->where('id', $adminId)->value('roleid')) === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    /** The admin session's CSRF token (WHMCS' generate_token), "" outside WHMCS. */
    public static function token(): string
    {
        return function_exists('generate_token') ? Value::str(\generate_token('plain')) : '';
    }

    /** Whether a form sent the session's token. */
    public static function tokenOk(mixed $sent): bool
    {
        $token = self::token();
        return $token !== '' && is_string($sent) && hash_equals($token, $sent);
    }

    /** An entry in WHMCS' activity log (Utilities › Logs › Activity Log). */
    public static function logActivity(string $message): void
    {
        if (function_exists('logActivity')) {
            \logActivity($message);
        }
    }
}
