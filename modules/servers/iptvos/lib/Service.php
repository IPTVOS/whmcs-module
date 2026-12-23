<?php
// What a call knows about the WHMCS service, read from WHMCS' $params by
// iptvos.php, and where the module keeps its own state (Store).

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Module
{
    public const VERSION = '1.1.0';
    /**
     * The newest api_version of the panel this module was made for. 2: every
     * credit amount is a decimal with one place (2.5); 1 sent whole credits.
     * The module reads both (Credits).
     */
    public const API_VERSION = 2;
    /**
     * The lowest api_version of a panel this module works with: below it,
     * "update your panel first" (the panel reads it for ping's whmcs_module).
     */
    public const MIN_API_VERSION = 1;
    /** null = cURL; the tests put a fake here. */
    public static ?Transport $transport = null;
}

/** The product's Module Settings (ConfigOptions, in this order). */
final class Settings
{
    public const OPTIONS = [
        'package' => 'Package',
        'package_monthly' => 'Package (monthly)',
        'package_quarterly' => 'Package (quarterly)',
        'package_semiannually' => 'Package (semi-annually)',
        'package_annually' => 'Package (annually)',
        'kind' => 'Line type',
        'username_style' => 'Username',
        'trial' => 'Trial product',
    ];
    /** WHMCS' billing cycle → its own package option */
    private const CYCLES = [
        'monthly' => 'package_monthly',
        'quarterly' => 'package_quarterly',
        'semi-annually' => 'package_semiannually',
        'semiannually' => 'package_semiannually',
        'annually' => 'package_annually',
    ];

    /** @param array<string,int> $packages option name → package id (0 = none) */
    public function __construct(
        public readonly array $packages,
        public readonly string $kind = 'line',
        public readonly string $usernameStyle = 'whmcs',
        public readonly bool $trial = false,
    ) {
    }

    /** @param array<string,mixed> $params WHMCS' configoption1…N */
    public static function fromParams(array $params): self
    {
        $v = [];
        $i = 1;
        foreach (array_keys(self::OPTIONS) as $name) {
            $v[$name] = trim(Value::str($params['configoption' . $i++] ?? null));
        }
        $packages = [];
        foreach (['package', 'package_monthly', 'package_quarterly', 'package_semiannually', 'package_annually'] as $p) {
            $packages[$p] = self::packageId($v[$p]);
        }
        $kind = str_starts_with(strtolower($v['kind']), 'mag') ? 'mag' : 'line';
        $style = match (true) {
            str_starts_with(strtolower($v['username_style']), 'random') => 'random',
            str_starts_with(strtolower($v['username_style']), 'email') => 'email',
            default => 'whmcs',
        };
        return new self($packages, $kind, $style, Value::bool($v['trial']));
    }

    /** A dropdown's value: the package id ("12"), or "12|Gold" as older WHMCS store it. */
    private static function packageId(string $v): int
    {
        return preg_match('/^(\d+)/', $v, $m) ? (int) $m[1] : 0;
    }

    /** The package of a billing cycle: its own one, else "Package". */
    public function packageFor(string $cycle): int
    {
        $opt = self::CYCLES[strtolower(trim($cycle))] ?? null;
        if ($opt !== null && ($this->packages[$opt] ?? 0) > 0) {
            return $this->packages[$opt];
        }
        return $this->packages['package'] ?? 0;
    }
}

final class Service
{
    public function __construct(
        public readonly int $id,
        public readonly Settings $settings,
        public readonly string $username = '',
        public readonly string $password = '',
        public readonly string $clientEmail = '',
        public readonly string $cycle = '',
        public readonly string $mac = '',
        public readonly string $suspendReason = '',
        /** The panel's access code (WHMCS server: Username), for "Open in panel". */
        public readonly string $accessCode = '',
    ) {
    }

    /** The billing system's reference of the line in the panel. */
    public function externalRef(): string
    {
        return (string) $this->id;
    }
}

/** The module's state in WHMCS. */
interface Store
{
    public function lineId(int $serviceId): ?int;

    public function saveLineId(int $serviceId, ?int $lineId): void;

    /** The service's Username and Password in WHMCS. */
    public function saveCredentials(int $serviceId, string $username, string $password): void;

    /** The newest paid invoice of the service, the Idempotency-Key of a renewal. */
    public function paidInvoiceId(int $serviceId): ?int;
}
