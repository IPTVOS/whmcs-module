<?php
// What the module runs on: WHMCS 9.0 or newer on PHP 8.2 or newer. The addon
// refuses to activate below that, Test Connection fails with the reason.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Requirements
{
    public const MIN_WHMCS = '9.0.0';
    public const MIN_PHP = '8.2.0';

    /**
     * Why the module cannot run here, null when it can. A WHMCS version that
     * cannot be told is not refused (the setting may be missing on a
     * fresh install).
     */
    public static function problem(Lang $lang, ?string $whmcs = null, string $php = PHP_VERSION): ?string
    {
        $whmcs ??= Whmcs::version();
        $w = self::numeric($whmcs);
        if ($w !== '' && version_compare($w, self::MIN_WHMCS, '<')) {
            return $lang->t('req.whmcs', ['version' => $whmcs, 'min' => self::short(self::MIN_WHMCS)]);
        }
        if (version_compare(self::numeric($php), self::MIN_PHP, '<')) {
            return $lang->t('req.php', ['version' => $php, 'min' => self::short(self::MIN_PHP)]);
        }
        return null;
    }

    /** "9.0.1-release.1" → "9.0.1", "8.13" → "8.13"; "" when it is no version. */
    public static function numeric(string $v): string
    {
        return preg_match('/^\s*v?(\d+(?:\.\d+){0,2})/', $v, $m) ? $m[1] : '';
    }

    private static function short(string $v): string
    {
        return (string) preg_replace('/\.0$/', '', $v);
    }
}
