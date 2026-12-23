<?php
// What the setup wizard reads and writes in WHMCS: the IPTV OS servers and
// the server group, the product group, the products with their Module
// Settings and custom fields, the welcome e-mail and the wizard's own state.
// WHMCS has an API call for products (AddProduct) and for the key's
// encryption, not for servers, groups, custom fields or e-mail templates:
// those are rows in WHMCS' tables, written the way WHMCS' own forms write
// them. Every write first looks for what is there, so a second run updates
// instead of adding.

declare(strict_types=1);

namespace IptvOs\Whmcs;

use Illuminate\Database\Query\Builder;

final class SetupWhmcs
{
    public const GROUP = 'IPTV OS';
    public const PRODUCT_GROUP = 'IPTV';
    public const MAIL = 'IPTV access details';
    public const MAC = 'MAC address';
    /** WHMCS' billing cycles a product's price can be in (tblpricing's columns). */
    public const CYCLES = ['monthly', 'quarterly', 'semiannually', 'annually'];
    /** The languages of the welcome e-mail: WHMCS' name of each ("" = the default row, English). */
    public const MAIL_LANGUAGES = ['en' => '', 'de' => 'german', 'tr' => 'turkish', 'fr' => 'french', 'es' => 'spanish'];
    private const STATE = 'setup_state';

    private static function table(string $name): Builder
    {
        return \WHMCS\Database\Capsule::table($name);
    }

    /** @return list<array<string,mixed>> */
    private static function rows(Builder $q): array
    {
        $out = [];
        foreach ($q->get() as $row) {
            $out[] = Value::map(get_object_vars($row));
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    private static function row(Builder $q): ?array
    {
        $row = $q->first();
        return $row === null ? null : Value::map(get_object_vars($row));
    }

    private static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    // ---- the wizard's state ---------------------------------------------------

    /**
     * What the wizard did (tbladdonmodules, "setup_state", JSON): server_id,
     * products (key → product id), group_id, mail, billing, test, published.
     *
     * @return array<string,mixed>
     */
    public static function state(): array
    {
        try {
            $v = self::table('tbladdonmodules')->where('module', 'iptvos')->where('setting', self::STATE)->value('value');
        } catch (\Throwable) {
            return [];
        }
        return is_string($v) && $v !== '' ? Value::map(json_decode($v, true)) : [];
    }

    /** @param array<string,mixed> $changes merged into the state */
    public static function saveState(array $changes): void
    {
        $value = (string) json_encode($changes + self::state(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $q = static fn (): Builder => self::table('tbladdonmodules')->where('module', 'iptvos')->where('setting', self::STATE);
        if ($q()->count() > 0) {
            $q()->update(['value' => $value]);
        } else {
            self::table('tbladdonmodules')->insert(['module' => 'iptvos', 'setting' => self::STATE, 'value' => $value]);
        }
    }

    // ---- the key ----------------------------------------------------------------

    /** WHMCS' own encryption (EncryptPassword), as it keeps a server's password. */
    public static function encrypt(string $plain): string
    {
        $r = Value::map(\localAPI('EncryptPassword', ['password2' => $plain]));
        $enc = Value::str($r['password'] ?? null);
        if (($r['result'] ?? '') !== 'success' || $enc === '') {
            throw new ApiError('whmcs', 'EncryptPassword: ' . Value::str($r['message'] ?? null, 'no answer'));
        }
        return $enc;
    }

    public static function decrypt(string $enc): string
    {
        if ($enc === '') {
            return '';
        }
        $r = Value::map(\localAPI('DecryptPassword', ['password2' => $enc]));
        return ($r['result'] ?? '') === 'success' ? Value::str($r['password'] ?? null) : '';
    }

    // ---- servers ----------------------------------------------------------------

    /**
     * The IPTV OS servers, each with its panel address (base).
     *
     * @return list<array{id:int,name:string,hostname:string,base:string}>
     */
    public static function servers(): array
    {
        $out = [];
        foreach (self::rows(self::table('tblservers')->where('type', 'iptvos')->orderBy('id')) as $r) {
            $out[] = [
                'id' => Value::int($r['id'] ?? null),
                'name' => Value::str($r['name'] ?? null),
                'hostname' => Value::str($r['hostname'] ?? null),
                'base' => Client::baseUrl(Value::str($r['hostname'] ?? null), Value::bool($r['secure'] ?? null), Value::str($r['port'] ?? null)),
            ];
        }
        return $out;
    }

    /** @return array{id:int,name:string,hostname:string,base:string}|null */
    public static function server(int $id): ?array
    {
        foreach (self::servers() as $s) {
            if ($s['id'] === $id) {
                return $s;
            }
        }
        return null;
    }

    /** @return array{id:int,name:string,hostname:string,base:string}|null the server of a panel address */
    public static function serverFor(string $base): ?array
    {
        foreach (self::servers() as $s) {
            if (strcasecmp(rtrim($s['base'], '/'), rtrim($base, '/')) === 0) {
                return $s;
            }
        }
        return null;
    }

    /** The key of a server: its Access Hash, else its (encrypted) Password, as the module reads it. */
    public static function serverKey(int $id): string
    {
        $r = self::row(self::table('tblservers')->where('id', $id));
        if ($r === null) {
            return '';
        }
        $hash = trim(Value::str($r['accesshash'] ?? null));
        return $hash !== '' ? $hash : trim(self::decrypt(Value::str($r['password'] ?? null)));
    }

    /** A server's name: "IPTV OS – panel.example.com". */
    public static function serverName(string $base): string
    {
        $host = parse_url($base, PHP_URL_HOST);
        return 'IPTV OS – ' . (is_string($host) ? $host : $base);
    }

    /**
     * Makes or updates the server of a panel: hostname (with its scheme,
     * port and path), the key in the encrypted Password (an old Access Hash
     * is emptied, it would win), Secure. Returns the server's id.
     */
    public static function saveServer(string $base, string $key): int
    {
        $parts = parse_url($base);
        $secure = strtolower(Value::str(is_array($parts) ? ($parts['scheme'] ?? null) : null)) !== 'http';
        $host = (string) preg_replace('~^https?://~i', '', rtrim($base, '/'));
        $values = [
            'hostname' => $host,
            'password' => self::encrypt($key),
            'accesshash' => '',
            'secure' => $secure ? 'on' : '',
            'port' => '',
            'disabled' => 0,
        ];
        $existing = self::serverFor($base);
        if ($existing !== null) {
            self::table('tblservers')->where('id', $existing['id'])->update($values);
            return $existing['id'];
        }
        $first = self::table('tblservers')->where('type', 'iptvos')->count() === 0;
        return self::table('tblservers')->insertGetId($values + [
            'name' => self::serverName($base),
            'type' => 'iptvos',
            'username' => '',
            'ipaddress' => '',
            'assignedips' => '',
            'monthlycost' => 0,
            'noc' => '',
            'statusaddress' => '',
            'nameserver1' => '', 'nameserver1ip' => '',
            'nameserver2' => '', 'nameserver2ip' => '',
            'nameserver3' => '', 'nameserver3ip' => '',
            'nameserver4' => '', 'nameserver4ip' => '',
            'nameserver5' => '', 'nameserver5ip' => '',
            'maxaccounts' => 0,
            'active' => $first ? 1 : 0, // the default server of the module type
        ]);
    }

    /** @return array{id:int,servers:list<int>}|null the server group "IPTV OS" */
    public static function group(): ?array
    {
        $g = self::row(self::table('tblservergroups')->where('name', self::GROUP));
        if ($g === null) {
            return null;
        }
        $id = Value::int($g['id'] ?? null);
        $servers = [];
        foreach (self::rows(self::table('tblservergroupsrel')->where('groupid', $id)) as $r) {
            $servers[] = Value::int($r['serverid'] ?? null);
        }
        return ['id' => $id, 'servers' => $servers];
    }

    /** Makes the group (fill type 1: the least full server first) and puts the server in it. */
    public static function saveGroup(int $serverId): int
    {
        $g = self::group();
        $id = $g['id'] ?? self::table('tblservergroups')->insertGetId(['name' => self::GROUP, 'filltype' => 1]);
        if (!in_array($serverId, $g['servers'] ?? [], true)) {
            self::table('tblservergroupsrel')->insert(['groupid' => $id, 'serverid' => $serverId]);
        }
        return $id;
    }

    // ---- products ---------------------------------------------------------------

    /** @return array{id:int,code:string} WHMCS' default currency */
    public static function currency(): array
    {
        $c = self::row(self::table('tblcurrencies')->where('default', 1)) ?? self::row(self::table('tblcurrencies')->orderBy('id'));
        return ['id' => Value::int($c['id'] ?? null, 1), 'code' => Value::str($c['code'] ?? null)];
    }

    public static function productGroupId(): int
    {
        return Value::int(self::table('tblproductgroups')->where('name', self::PRODUCT_GROUP)->value('id'));
    }

    /** Makes the product group "IPTV" when it is missing. */
    public static function saveProductGroup(): int
    {
        $id = self::productGroupId();
        if ($id > 0) {
            return $id;
        }
        $slug = 'iptv';
        for ($i = 2; self::table('tblproductgroups')->where('slug', $slug)->count() > 0; $i++) {
            $slug = 'iptv-' . $i;
        }
        $now = self::now();
        return self::table('tblproductgroups')->insertGetId([
            'name' => self::PRODUCT_GROUP,
            'slug' => $slug,
            'headline' => '',
            'tagline' => '',
            'orderfrmtpl' => '',
            'disabledgateways' => '',
            'hidden' => 0,
            'order' => Value::int(self::table('tblproductgroups')->max('order')) + 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * The IPTV OS products, with their Module Settings by name
     * (Settings::OPTIONS) and whether they are hidden.
     *
     * @return list<array{id:int,name:string,gid:int,hidden:bool,welcomeemail:int,options:array<string,string>}>
     */
    public static function products(): array
    {
        $out = [];
        foreach (self::rows(self::table('tblproducts')->where('servertype', 'iptvos')->orderBy('id')) as $r) {
            $opts = [];
            $i = 1;
            foreach (array_keys(Settings::OPTIONS) as $name) {
                $opts[$name] = trim(Value::str($r['configoption' . $i++] ?? null));
            }
            $out[] = [
                'id' => Value::int($r['id'] ?? null),
                'name' => Value::str($r['name'] ?? null),
                'gid' => Value::int($r['gid'] ?? null),
                'hidden' => Value::bool($r['hidden'] ?? null),
                'welcomeemail' => Value::int($r['welcomeemail'] ?? null),
                'options' => $opts,
            ];
        }
        return $out;
    }

    /**
     * Module Settings as WHMCS keeps them (configoption1…8, in
     * Settings::OPTIONS' order).
     *
     * @param array<string,string> $options name → value
     * @return array<string,string>
     */
    public static function configOptions(array $options): array
    {
        $out = [];
        $i = 1;
        foreach (array_keys(Settings::OPTIONS) as $name) {
            $out['configoption' . $i++] = $options[$name] ?? '';
        }
        return $out;
    }

    /**
     * A new product, hidden, through WHMCS' AddProduct: type Other, module
     * IPTV OS on the server group, created on payment.
     *
     * @param array<string,string> $options Module Settings by name
     * @param array<string,float> $prices cycle → price in the default currency ([] = free, "onetime" = one payment)
     */
    public static function addProduct(int $gid, int $serverGroup, string $name, array $options, array $prices): int
    {
        $currency = self::currency()['id'];
        $paytype = $prices === [] ? 'free' : (isset($prices['onetime']) ? 'onetime' : 'recurring');
        $pricing = [];
        if ($paytype === 'onetime') {
            $pricing = ['monthly' => self::money($prices['onetime'])];
        } elseif ($paytype === 'recurring') {
            foreach (self::CYCLES as $c) {
                $pricing[$c] = isset($prices[$c]) ? self::money($prices[$c]) : '-1';
            }
        }
        $r = Value::map(\localAPI('AddProduct', [
            'type' => 'other',
            'gid' => $gid,
            'name' => $name,
            'hidden' => true,
            'paytype' => $paytype,
            'autosetup' => $paytype === 'free' ? 'order' : 'payment',
            'module' => 'iptvos',
            'servergroupid' => $serverGroup,
            'pricing' => $pricing === [] ? [] : [$currency => $pricing],
        ] + self::configOptions($options)));
        $id = Value::int($r['pid'] ?? null);
        if (($r['result'] ?? '') !== 'success' || $id <= 0) {
            throw new ApiError('whmcs', 'AddProduct: ' . Value::str($r['message'] ?? null, 'no answer'));
        }
        return $id;
    }

    /**
     * An existing product gets the wizard's Module Settings and server
     * group; its name, price, visibility and e-mail stay.
     *
     * @param array<string,string> $options
     */
    public static function updateProduct(int $id, int $serverGroup, array $options): void
    {
        self::table('tblproducts')->where('id', $id)->update(['servertype' => 'iptvos', 'servergroup' => $serverGroup] + self::configOptions($options));
    }

    /**
     * WHMCS loads a server module's hooks.php only when "ModuleHooks" (a
     * comma list) names the module, and adds it there only when an admin
     * saves a product in Setup › Products – not for products made through
     * the API. Without it the welcome e-mail has no access details
     * (WelcomeMail, EmailPreSend). The other modules in the list stay.
     * true = it was added.
     */
    public static function loadModuleHooks(): bool
    {
        $list = array_values(array_filter(array_map('trim', explode(',', Whmcs::setting('ModuleHooks'))), static fn (string $m): bool => $m !== ''));
        if (in_array('iptvos', $list, true)) {
            return false;
        }
        $list[] = 'iptvos';
        return Whmcs::saveSetting('ModuleHooks', implode(',', $list));
    }

    public static function money(float $v): string
    {
        return number_format(max(0.0, $v), 2, '.', '');
    }

    /**
     * Puts the products on sale: visible, and their product group too.
     *
     * @param list<int> $ids
     */
    public static function publish(array $ids): int
    {
        $ids = array_values(array_filter(array_map([Value::class, 'int'], $ids), static fn (int $i): bool => $i > 0));
        if ($ids === []) {
            return 0;
        }
        $n = self::table('tblproducts')->whereIn('id', $ids)->update(['hidden' => 0]);
        $groups = [];
        foreach (self::rows(self::table('tblproducts')->whereIn('id', $ids)) as $r) {
            $groups[] = Value::int($r['gid'] ?? null);
        }
        if ($groups !== []) {
            self::table('tblproductgroups')->whereIn('id', array_values(array_unique($groups)))->update(['hidden' => 0]);
        }
        return $n;
    }

    // ---- custom fields ------------------------------------------------------------

    /** @return list<string> the names of a product's custom fields */
    public static function fields(int $productId): array
    {
        $out = [];
        foreach (self::rows(self::table('tblcustomfields')->where('type', 'product')->where('relid', $productId)) as $r) {
            $out[] = self::fieldName(Value::str($r['fieldname'] ?? null));
        }
        return $out;
    }

    /** "Line ID|Line" (WHMCS' name|friendly name) → "Line ID". */
    public static function fieldName(string $name): string
    {
        return trim(explode('|', $name, 2)[0]);
    }

    /**
     * The product's custom field when it is missing: "Line ID" (admin only)
     * or "MAC address" (the client fills it in at the order). true = made.
     */
    public static function saveField(int $productId, string $name): bool
    {
        if (in_array($name, self::fields($productId), true)) {
            return false;
        }
        $mac = $name === self::MAC;
        $now = self::now();
        self::table('tblcustomfields')->insert([
            'type' => 'product',
            'relid' => $productId,
            'fieldname' => $name,
            'fieldtype' => 'text',
            'description' => '',
            'fieldoptions' => '',
            'regexpr' => $mac ? '/^([0-9A-Fa-f]{2}[:-]?){5}[0-9A-Fa-f]{2}$/' : '',
            'adminonly' => $mac ? '' : 'on',
            'required' => $mac ? 'on' : '',
            'showorder' => $mac ? 'on' : '',
            'showinvoice' => '',
            'sortorder' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return true;
    }

    // ---- the welcome e-mail ---------------------------------------------------------

    /** @return array<string,int> the template's rows: language code → id */
    public static function mail(): array
    {
        $out = [];
        $codes = array_flip(self::MAIL_LANGUAGES);
        foreach (self::rows(self::table('tblemailtemplates')->where('type', 'product')->where('name', self::MAIL)) as $r) {
            $code = $codes[strtolower(Value::str($r['language'] ?? null))] ?? null;
            if ($code !== null) {
                $out[$code] = Value::int($r['id'] ?? null);
            }
        }
        return $out;
    }

    /**
     * Adds the template's missing languages; an existing one stays as the
     * admin edited it. Returns the id of the default (English) row.
     *
     * @param array<string,array{subject:string,message:string}> $texts language code → text
     */
    public static function saveMail(array $texts): int
    {
        $have = self::mail();
        $now = self::now();
        foreach (self::MAIL_LANGUAGES as $code => $whmcsName) {
            if (isset($have[$code]) || !isset($texts[$code])) {
                continue;
            }
            $have[$code] = self::table('tblemailtemplates')->insertGetId([
                'type' => 'product',
                'name' => self::MAIL,
                'subject' => $texts[$code]['subject'],
                'message' => $texts[$code]['message'],
                'attachments' => '',
                'fromname' => '',
                'fromemail' => '',
                'disabled' => 0,
                'custom' => 1,
                'language' => $whmcsName,
                'copyto' => '',
                'blind_copy_to' => '',
                'plaintext' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        return $have['en'] ?? 0;
    }

    /**
     * The template becomes the welcome e-mail of these products, unless an
     * admin chose another one for a product. Returns how many changed.
     *
     * @param list<int> $productIds
     */
    public static function useMail(int $mailId, array $productIds): int
    {
        $n = 0;
        foreach (self::products() as $p) {
            if (in_array($p['id'], $productIds, true) && $p['welcomeemail'] === 0) {
                self::table('tblproducts')->where('id', $p['id'])->update(['welcomeemail' => $mailId]);
                $n++;
            }
        }
        return $n;
    }

    /** WHMCS' address (System URL) with a trailing slash, "" when unset. */
    public static function systemUrl(): string
    {
        $u = trim(Whmcs::setting('SystemURL'));
        return $u === '' ? '' : rtrim($u, '/') . '/';
    }
}
