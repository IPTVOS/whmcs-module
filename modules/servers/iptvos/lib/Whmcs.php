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

    /** The logged-in WHMCS admin, 0 for none (the client area, the cron). */
    public static function adminId(): int
    {
        return isset($_SESSION) ? Value::int(Value::map($_SESSION)['adminid'] ?? null) : 0;
    }
}
