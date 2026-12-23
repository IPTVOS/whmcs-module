<?php
// Typed reads of what WHMCS and the panel hand over as mixed: $params, the
// panel's JSON, localAPI's answers.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Value
{
    public static function str(mixed $v, string $default = ''): string
    {
        return match (true) {
            is_string($v) => $v,
            is_int($v), is_float($v) => (string) $v,
            is_bool($v) => $v ? '1' : '',
            is_object($v) && method_exists($v, '__toString') => (string) $v,
            default => $default,
        };
    }

    public static function int(mixed $v, int $default = 0): int
    {
        return match (true) {
            is_int($v) => $v,
            is_float($v) => (int) $v,
            is_string($v) && is_numeric(trim($v)) => (int) trim($v),
            is_bool($v) => (int) $v,
            default => $default,
        };
    }

    /** WHMCS' yes/no forms: true, 1, "1", "on", "yes", "true". */
    public static function bool(mixed $v): bool
    {
        if (is_string($v)) {
            return in_array(strtolower(trim($v)), ['1', 'on', 'yes', 'true'], true);
        }
        return $v === true || $v === 1;
    }

    /** @return array<string,mixed> */
    public static function map(mixed $v): array
    {
        if (!is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $k => $item) {
            $out[(string) $k] = $item;
        }
        return $out;
    }

    /** @return list<array<string,mixed>> the items that are objects */
    public static function maps(mixed $v): array
    {
        if (!is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $item) {
            if (is_array($item)) {
                $out[] = self::map($item);
            }
        }
        return $out;
    }

    /** @return list<string> */
    public static function strings(mixed $v): array
    {
        if (!is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $item) {
            if (is_string($item) || is_int($item) || is_float($item)) {
                $out[] = (string) $item;
            }
        }
        return $out;
    }
}

/**
 * Credits as the panel counts them: one decimal place (2.5). A panel with
 * api_version 2 sends decimals, one with api_version 1 whole numbers; both
 * read the same here. Never truncated to a whole credit: 0.5 credit is not
 * free and 2.5 credits are not 2.
 */
final class Credits
{
    /** A credit amount the panel or a setting gave, to one decimal place; $default when it is no number. */
    public static function of(mixed $v, float $default = 0.0): float
    {
        $f = match (true) {
            is_int($v), is_float($v) => (float) $v,
            is_string($v) && is_numeric(trim($v)) => (float) trim($v),
            is_bool($v) => (float) $v,
            default => $default,
        };
        if (!is_finite($f)) {
            return $default;
        }
        $f = round($f, 1);
        return $f === 0.0 ? 0.0 : $f; // -0.0 === 0.0: no "-0"
    }

    /**
     * Credits people typed ("2.5", "2,5", "3"), as the panel takes them: at
     * most one decimal place, a second one is refused (null), not rounded.
     */
    public static function parse(string $s): ?float
    {
        if (preg_match('/^(-?\d{1,10})(?:[.,](\d)0*)?$/', trim($s), $m) !== 1) {
            return null;
        }
        return self::of((float) ($m[1] . '.' . ($m[2] ?? '0')));
    }

    /**
     * Without thousands separators, a point for the decimal ("2.5", "1234",
     * "3"): for a form field, a data attribute, a request to the panel (at
     * most one decimal place, as the panel takes it).
     */
    public static function plain(mixed $v): string
    {
        $c = self::of($v);
        return number_format($c, self::fractional($c) ? 1 : 0, '.', '');
    }

    /** For display: "1,234.5", "3" – the decimal only when there is one. */
    public static function format(mixed $v): string
    {
        $c = self::of($v);
        return number_format($c, self::fractional($c) ? 1 : 0);
    }

    /** A credit amount × a money factor: the price, to the cent (2.5 × 3.996 = 9.99). */
    public static function price(mixed $credits, float $factor): float
    {
        return round(self::of($credits) * $factor, 2);
    }

    private static function fractional(float $c): bool
    {
        return ((int) round(abs($c) * 10)) % 10 !== 0;
    }
}
