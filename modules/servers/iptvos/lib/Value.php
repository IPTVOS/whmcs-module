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
