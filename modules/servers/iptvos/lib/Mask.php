<?php
// What the module log must not show: the API key, line passwords, MAG portal
// URLs (a secret like a password). Also in the forms they take inside URLs and JSON.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Mask
{
    public const STARS = '********';

    /**
     * A line's password in the panel's links whatever it is: the playlist
     * path's segment (/playlist/<user>/<password>/) and the password= value.
     */
    private const PATTERNS = [
        '~(/playlist/[^/"\s?]+/)[^/"\s?]+~',
        '~((?:[?&]|\\\\u0026)password=)[^&"\s\\\\]+~',
    ];

    /** @param list<string> $secrets */
    public static function apply(string $text, array $secrets): string
    {
        $forms = [];
        foreach ($secrets as $s) {
            if (strlen($s) < 4) {
                continue; // too short to mask without destroying the log
            }
            // the panel's links: Go's url.PathEscape and url.QueryEscape
            foreach ([$s, rawurlencode($s), urlencode($s), self::goPathEscape($s), str_replace('%7E', '~', urlencode($s))] as $u) {
                $json = substr(json_encode($u, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '""', 1, -1);
                // Go's encoding/json (the panel) writes & < > as & < >
                $go = strtr($json, ['&' => '\\u0026', '<' => '\\u003c', '>' => '\\u003e']);
                foreach ([$u, $json, $go] as $f) {
                    $forms[$f] = self::STARS;
                }
            }
        }
        $text = strtr($text, $forms); // the longest match first: a portal URL holds the password
        return (string) preg_replace(self::PATTERNS, '$1' . self::STARS, $text);
    }

    /** Go's url.PathEscape: unreserved and $ & + : = @ stay, the rest is %XX. */
    public static function goPathEscape(string $s): string
    {
        return (string) preg_replace_callback(
            '~[^A-Za-z0-9\-_.\~$&+:=@]~',
            static fn (array $m): string => sprintf('%%%02X', ord($m[0])),
            $s,
        );
    }
}
