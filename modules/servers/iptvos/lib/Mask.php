<?php
// What the module log must not show: the API key, line passwords, MAG portal
// URLs (a secret like a password). Also in the forms they take inside URLs and JSON.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Mask
{
    public const STARS = '********';

    /** @param list<string> $secrets */
    public static function apply(string $text, array $secrets): string
    {
        $forms = [];
        foreach ($secrets as $s) {
            if (strlen($s) < 4) {
                continue; // too short to mask without destroying the log
            }
            $json = substr(json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '""', 1, -1);
            // Go's encoding/json (the panel) writes & < > as \u0026 \u003c \u003e
            $go = strtr($json, ['&' => '\\u0026', '<' => '\\u003c', '>' => '\\u003e']);
            foreach ([$s, rawurlencode($s), urlencode($s), $json, $go] as $f) {
                $forms[$f] = self::STARS;
            }
        }
        return strtr($text, $forms); // the longest match first: a portal URL holds the password
    }
}
