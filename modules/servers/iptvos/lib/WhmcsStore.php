<?php
// The Store inside WHMCS: the line id as the service property "Line ID" (an
// admin-only custom field of the product), the login in the service's
// Username and Password, the invoices from WHMCS' tables.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class WhmcsStore implements Store
{
    public const LINE_ID = 'Line ID';

    /** @param array<string,mixed> $params */
    public function __construct(private array $params)
    {
    }

    public function lineId(int $serviceId): ?int
    {
        $model = $this->params['model'] ?? null;
        if (!is_object($model)) {
            return null;
        }
        $v = trim((string) $model->serviceProperties->get(self::LINE_ID));
        return ctype_digit($v) && (int) $v > 0 ? (int) $v : null;
    }

    public function saveLineId(int $serviceId, ?int $lineId): void
    {
        $model = $this->params['model'] ?? null;
        if (is_object($model)) {
            $model->serviceProperties->save([self::LINE_ID => $lineId === null ? '' : (string) $lineId]);
        }
    }

    public function saveCredentials(int $serviceId, string $username, string $password): void
    {
        $res = \localAPI('UpdateClientProduct', [
            'serviceid' => $serviceId,
            'serviceusername' => $username,
            'servicepassword' => $password,
        ]);
        if (($res['result'] ?? '') !== 'success') {
            throw new ApiError('whmcs', 'WHMCS did not save the username and password: ' . ($res['message'] ?? 'unknown error'));
        }
    }

    public function paidInvoiceId(int $serviceId): ?int
    {
        try {
            $id = \WHMCS\Database\Capsule::table('tblinvoiceitems')
                ->join('tblinvoices', 'tblinvoices.id', '=', 'tblinvoiceitems.invoiceid')
                ->where('tblinvoiceitems.relid', $serviceId)
                ->where('tblinvoiceitems.type', 'Hosting')
                ->where('tblinvoices.status', 'Paid')
                ->max('tblinvoices.id');
        } catch (\Throwable) {
            return null; // the key falls back to the time
        }
        return $id ? (int) $id : null;
    }
}
