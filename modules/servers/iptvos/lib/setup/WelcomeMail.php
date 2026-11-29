<?php
// The product welcome e-mail "IPTV access details": its text in the five
// languages (WHMCS' template editor keeps it, the admin may change it) and
// the merge fields the module adds to it (hooks.php, EmailPreSend):
//
//   {$iptv_server}     the address players connect to (Xtream server)
//   {$iptv_line_type}  line | mag
//   {$iptv_m3u}        the M3U playlist link – it holds the login
//   {$iptv_portal}     MAG: the portal address – a secret like a password
//
// WHMCS' own fields do the rest: {$service_username} and
// {$service_password} are the line's login (the module keeps them in the
// service), {$service_product_name}, {$client_first_name}, {$whmcs_url},
// {$service_id}, {$signature}. The text the wizard installs leaves the
// password, the playlist and the portal out: they are in the client area.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class WelcomeMail
{
    public const FIELDS = ['iptv_server', 'iptv_line_type', 'iptv_m3u', 'iptv_portal'];

    /**
     * The template's subject and HTML (Smarty) in one language.
     *
     * @return array{subject:string,message:string}
     */
    public static function text(Lang $l): array
    {
        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $area = '{$whmcs_url}clientarea.php?action=productdetails&amp;id={$service_id}';
        $message = '<p>' . $h($l->t('mail.hello', ['name' => '§name§'])) . '</p>'
            . '<p>' . $h($l->t('mail.ready', ['product' => '§product§'])) . '</p>'
            . '{if $iptv_line_type eq "mag"}'
            . '<p>' . $h($l->t('mail.mag')) . '</p>'
            . '{else}'
            . '<p>' . $h($l->t('mail.login')) . '</p>'
            . '<table cellpadding="4" cellspacing="0">'
            . '{if $iptv_server}<tr><td>' . $h($l->t('mail.server')) . '</td><td><code>{$iptv_server}</code></td></tr>{/if}'
            . '<tr><td>' . $h($l->t('mail.username')) . '</td><td><code>{$service_username}</code></td></tr>'
            . '<tr><td>' . $h($l->t('mail.password')) . '</td><td>' . $h($l->t('mail.password_where')) . '</td></tr>'
            . '</table>'
            . '{/if}'
            . '<p>' . $h($l->t('mail.client_area')) . '<br><a href="' . $area . '">' . $area . '</a></p>'
            . '<p>{$signature}</p>';
        return [
            'subject' => $l->t('mail.subject'),
            'message' => strtr($message, ['§name§' => '{$client_first_name}', '§product§' => '<strong>{$service_product_name}</strong>']),
        ];
    }

    /** @return array<string,array{subject:string,message:string}> language code → text */
    public static function texts(): array
    {
        $out = [];
        foreach (array_keys(SetupWhmcs::MAIL_LANGUAGES) as $code) {
            $out[$code] = self::text(Lang::get($code));
        }
        return $out;
    }

    /**
     * The preview of the wizard: the text with sample values (Smarty's
     * if/else resolved for a line).
     */
    public static function preview(Lang $l): string
    {
        $t = self::text($l);
        $html = (string) preg_replace('~\{if \$iptv_line_type eq "mag"\}.*?\{else\}(.*?)\{/if\}(?=<p>)~s', '$1', $t['message']);
        $html = (string) preg_replace('~\{if \$iptv_server\}(.*?)\{/if\}~s', '$1', $html);
        return strtr($html, [
            '{$client_first_name}' => 'Alex',
            '{$service_product_name}' => 'Family · 12 months',
            '{$iptv_server}' => 'http://tv.example.net',
            '{$service_username}' => 'demo4821',
            '{$whmcs_url}' => 'https://billing.example.com/',
            '{$service_id}' => '2311',
            '{$signature}' => '',
        ]);
    }

    /**
     * EmailPreSend: the module's merge fields for a product e-mail of an
     * IPTV OS service. Without the service, its line or an answer of the
     * panel the fields are empty and the e-mail still goes out.
     *
     * @param array<string,mixed> $vars WHMCS' hook vars (messagename, relid)
     * @param (callable(string,string):Client)|null $client base, key → client (the tests)
     * @return array<string,string>
     */
    public static function mergeFields(array $vars, ?callable $client = null): array
    {
        $empty = array_fill_keys(self::FIELDS, '');
        $serviceId = Value::int($vars['relid'] ?? null);
        if (Value::str($vars['messagename'] ?? null) !== SetupWhmcs::MAIL || $serviceId <= 0) {
            return [];
        }
        try {
            $q = \WHMCS\Database\Capsule::table('tblhosting')->where('id', $serviceId)->first();
            $service = $q === null ? [] : Value::map(get_object_vars($q));
            $productId = Value::int($service['packageid'] ?? null);
            $type = \WHMCS\Database\Capsule::table('tblproducts')->where('id', $productId)->value('servertype');
            if ($service === [] || Value::str($type) !== 'iptvos') {
                return $empty;
            }
            $lineId = self::lineId($productId, $serviceId);
            $server = SetupWhmcs::server(Value::int($service['server'] ?? null));
            if ($lineId <= 0 || $server === null) {
                return $empty;
            }
            $key = SetupWhmcs::serverKey($server['id']);
            $c = $client !== null ? $client($server['base'], $key) : new Client($server['base'], $key, Module::$transport ?? new CurlTransport(), timeout: 10, retries: 0);
            $a = $c->access($lineId);
        } catch (\Throwable) {
            return $empty;
        }
        $kind = Value::str($a['kind'] ?? null) === 'mag' ? 'mag' : 'line';
        $portal = Value::str($a['portal'] ?? null);
        return [
            'iptv_server' => Value::str($a['server'] ?? null),
            'iptv_line_type' => $kind,
            'iptv_m3u' => $kind === 'line' ? Value::str($a['m3u_plus'] ?? null, Value::str($a['m3u'] ?? null)) : '',
            'iptv_portal' => $kind === 'mag' ? ($portal !== '' ? $portal : Value::str($a['portal_shared'] ?? null)) : '',
        ];
    }

    /** The service's "Line ID" (the product's custom field), 0 when none. */
    private static function lineId(int $productId, int $serviceId): int
    {
        foreach (\WHMCS\Database\Capsule::table('tblcustomfields')->where('type', 'product')->where('relid', $productId)->get() as $f) {
            $f = Value::map(get_object_vars($f));
            if (SetupWhmcs::fieldName(Value::str($f['fieldname'] ?? null)) === WhmcsStore::LINE_ID) {
                $v = trim(Value::str(\WHMCS\Database\Capsule::table('tblcustomfieldsvalues')
                    ->where('fieldid', Value::int($f['id'] ?? null))->where('relid', $serviceId)->value('value')));
                return ctype_digit($v) ? (int) $v : 0;
            }
        }
        return 0;
    }
}
