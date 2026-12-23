<?php
// The Store inside WHMCS: the line id as the service property "Line ID" (an
// admin-only custom field of the product), the login in the service's
// Username and Password, the invoices from WHMCS' tables.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class WhmcsStore implements Store
{
    public const LINE_ID = 'Line ID';

    private Lang $lang;

    /** @param array<string,mixed> $params */
    public function __construct(private array $params, ?Lang $lang = null)
    {
        $this->lang = $lang ?? Lang::get('en');
    }

    public function lineId(int $serviceId): ?int
    {
        $props = $this->properties();
        if ($props === null) {
            return null;
        }
        $v = trim(Value::str($props->get(self::LINE_ID)));
        return ctype_digit($v) && (int) $v > 0 ? (int) $v : null;
    }

    public function saveLineId(int $serviceId, ?int $lineId): void
    {
        $this->properties()?->save([self::LINE_ID => $lineId === null ? '' : (string) $lineId]);
    }

    public function saveCredentials(int $serviceId, string $username, string $password): void
    {
        $res = Value::map(\localAPI('UpdateClientProduct', [
            'serviceid' => $serviceId,
            'serviceusername' => $username,
            'servicepassword' => $password,
        ]));
        if (($res['result'] ?? '') !== 'success') {
            throw new ApiError('whmcs', $this->lang->t('err.whmcs_save', ['error' => Value::str($res['message'] ?? null, 'unknown error')]));
        }
    }

    public function paidInvoiceId(int $serviceId): ?int
    {
        try {
            $id = Value::int(\WHMCS\Database\Capsule::table('tblinvoiceitems')
                ->join('tblinvoices', 'tblinvoices.id', '=', 'tblinvoiceitems.invoiceid')
                ->where('tblinvoiceitems.relid', $serviceId)
                ->where('tblinvoiceitems.type', 'Hosting')
                ->where('tblinvoices.status', 'Paid')
                ->max('tblinvoices.id'));
        } catch (\Throwable) {
            return null; // the key falls back to the time
        }
        return $id > 0 ? $id : null;
    }

    /** The service's properties ($params['model']->serviceProperties: get, save). */
    private function properties(): ?ServiceProperties
    {
        $model = $this->params['model'] ?? null;
        if (!is_object($model) || !isset($model->serviceProperties)) {
            return null;
        }
        $p = $model->serviceProperties;
        return is_object($p) && method_exists($p, 'get') && method_exists($p, 'save') ? new ServiceProperties($p) : null;
    }
}

/** WHMCS' service properties (WHMCS\Service\Properties) behind a typed face. */
final class ServiceProperties
{
    public function __construct(private object $props)
    {
    }

    public function get(string $name): mixed
    {
        $fn = [$this->props, 'get'];
        return is_callable($fn) ? $fn($name) : null;
    }

    /** @param array<string,string> $values */
    public function save(array $values): void
    {
        $fn = [$this->props, 'save'];
        if (is_callable($fn)) {
            $fn($values);
        }
    }
}
