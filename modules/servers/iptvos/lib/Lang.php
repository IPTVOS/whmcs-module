<?php
// The module's texts in the panel's languages (lang/<code>.php: en, de, tr,
// fr, es), for both modules. WHMCS names its languages ("english",
// "german"…); normalize() maps those, ISO codes and locales to a code. A key
// a language lacks comes in English.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Lang
{
    public const CODES = ['en', 'de', 'tr', 'fr', 'es'];
    private const NAMES = [
        'english' => 'en', 'german' => 'de', 'deutsch' => 'de', 'turkish' => 'tr', 'turkce' => 'tr', 'türkçe' => 'tr',
        'french' => 'fr', 'francais' => 'fr', 'français' => 'fr', 'spanish' => 'es', 'espanol' => 'es', 'español' => 'es',
        'castellano' => 'es',
    ];

    /** @var array<string,array<string,string>> code → key → text */
    private static array $files = [];

    /**
     * @param array<string,string> $strings
     * @param array<string,string> $fallback English
     */
    private function __construct(public readonly string $code, private array $strings, private array $fallback)
    {
    }

    public static function get(string $language): self
    {
        $code = self::normalize($language);
        return new self($code, self::file($code), self::file('en'));
    }

    /** "german", "de", "de_DE", "Deutsch" → "de"; anything else → "en". */
    public static function normalize(string $language): string
    {
        $l = strtolower(trim($language));
        if (isset(self::NAMES[$l])) {
            return self::NAMES[$l];
        }
        $iso = (string) preg_replace('/[^a-z].*$/', '', $l); // "de_DE" → "de"
        return in_array($iso, self::CODES, true) ? $iso : 'en';
    }

    /**
     * The client's language: the one IPTV OS Manager's settings fix, else
     * the client's own, else the one the visitor chose, else WHMCS' default.
     *
     * @param array<string,mixed> $params
     */
    public static function forClient(array $params = []): self
    {
        $fixed = ManagerSettings::load()->get('client_language'); // IPTV OS Manager › Settings
        if ($fixed !== '') {
            return self::get($fixed);
        }
        $client = Value::map($params['clientsdetails'] ?? null);
        $session = isset($_SESSION) ? Value::map($_SESSION) : [];
        foreach ([$client['language'] ?? null, $session['Language'] ?? null] as $l) {
            if (Value::str($l) !== '') {
                return self::get(Value::str($l));
            }
        }
        return self::get(Whmcs::setting('Language'));
    }

    /** The admin's language: the one of the logged-in admin, else WHMCS' default. */
    public static function forAdmin(): self
    {
        $session = isset($_SESSION) ? Value::map($_SESSION) : [];
        $l = Value::str($session['adminlang'] ?? null);
        if ($l === '') {
            $l = Whmcs::adminLanguage(Value::int($session['adminid'] ?? null));
        }
        return self::get($l !== '' ? $l : Whmcs::setting('Language'));
    }

    /**
     * The text of $key with {name} replaced from $vars.
     *
     * @param array<string,string|int> $vars
     */
    public function t(string $key, array $vars = []): string
    {
        $text = $this->strings[$key] ?? $this->fallback[$key] ?? $key;
        if ($vars === []) {
            return $text;
        }
        $repl = [];
        foreach ($vars as $k => $v) {
            $repl['{' . $k . '}'] = (string) $v;
        }
        return strtr($text, $repl);
    }

    /**
     * Every text whose key starts with $prefix, without it (a template's $lang).
     *
     * @return array<string,string>
     */
    public function section(string $prefix): array
    {
        $out = [];
        foreach ($this->fallback + $this->strings as $k => $_) {
            if (str_starts_with($k, $prefix)) {
                $out[substr($k, strlen($prefix))] = $this->t($k);
            }
        }
        return $out;
    }

    /** @return array<string,string> */
    public static function file(string $code): array
    {
        if (!isset(self::$files[$code])) {
            $strings = [];
            // the modules' texts, then IPTV OS Manager's pages (lang/manager/) and the setup wizard's (lang/setup/)
            foreach (['/lang/', '/lang/manager/', '/lang/setup/'] as $dir) {
                $path = dirname(__DIR__) . $dir . $code . '.php';
                $raw = in_array($code, self::CODES, true) && is_file($path) ? require $path : [];
                foreach (Value::map($raw) as $k => $v) {
                    if (is_string($v)) {
                        $strings[$k] = $v;
                    }
                }
            }
            self::$files[$code] = $strings;
        }
        return self::$files[$code];
    }
}
