<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\ApiError;
use IptvOs\Whmcs\Lang;
use IptvOs\Whmcs\WhmcsStore;
use PHPUnit\Framework\TestCase;
use WHMCS\Database\Capsule;

final class WhmcsStoreTest extends TestCase
{
    protected function setUp(): void
    {
        Capsule::reset();
        $GLOBALS['iptvos_test_localapi'] = [];
        $GLOBALS['iptvos_test_localapi_answer'] = ['result' => 'success'];
    }

    public function testLineIdInTheServiceProperty(): void
    {
        $model = new FakeModel();
        $s = new WhmcsStore(['model' => $model]);
        $this->assertNull($s->lineId(501));
        $s->saveLineId(501, 42);
        $this->assertSame('42', $model->serviceProperties->get('Line ID'));
        $this->assertSame(42, $s->lineId(501));
        $model->serviceProperties->save(['Line ID' => ' #42']);
        $this->assertNull($s->lineId(501), 'not a number');
        $s->saveLineId(501, null);
        $this->assertSame('', $model->serviceProperties->get('Line ID'));
    }

    public function testWithoutAModel(): void
    {
        foreach ([[], ['model' => 'x'], ['model' => new \stdClass()], ['model' => (object) ['serviceProperties' => new \stdClass()]]] as $params) {
            $s = new WhmcsStore($params);
            $this->assertNull($s->lineId(501));
            $s->saveLineId(501, 42); // nothing to save into, no error
        }
    }

    public function testSaveCredentials(): void
    {
        (new WhmcsStore([]))->saveCredentials(501, 'tvuser', 'Secret12');
        $this->assertSame([['UpdateClientProduct', ['serviceid' => 501, 'serviceusername' => 'tvuser', 'servicepassword' => 'Secret12']]], $GLOBALS['iptvos_test_localapi']);

        $GLOBALS['iptvos_test_localapi_answer'] = ['result' => 'error', 'message' => 'Service ID Not Found'];
        try {
            (new WhmcsStore([], Lang::get('fr')))->saveCredentials(501, 'tvuser', 'Secret12');
            $this->fail('no error');
        } catch (ApiError $e) {
            $this->assertSame('whmcs', $e->errorCode);
            $this->assertSame('WHMCS n\'a pas enregistré le nom d\'utilisateur et le mot de passe : Service ID Not Found', $e->getMessage());
        }
    }

    public function testPaidInvoice(): void
    {
        Capsule::$tables['tblinvoices'] = [
            ['id' => 10, 'status' => 'Paid'], ['id' => 11, 'status' => 'Paid'], ['id' => 12, 'status' => 'Unpaid'], ['id' => 13, 'status' => 'Paid'],
        ];
        Capsule::$tables['tblinvoiceitems'] = [
            ['invoiceid' => 10, 'relid' => 501, 'type' => 'Hosting'],
            ['invoiceid' => 11, 'relid' => 501, 'type' => 'Hosting'],
            ['invoiceid' => 12, 'relid' => 501, 'type' => 'Hosting'],
            ['invoiceid' => 13, 'relid' => 501, 'type' => 'Addon'],
            ['invoiceid' => 13, 'relid' => 502, 'type' => 'Hosting'],
        ];
        $s = new WhmcsStore([]);
        $this->assertSame(11, $s->paidInvoiceId(501), 'the newest paid Hosting invoice of the service');
        $this->assertSame(13, $s->paidInvoiceId(502));
        $this->assertNull($s->paidInvoiceId(503));
        Capsule::$fail = new \RuntimeException('down');
        $this->assertNull($s->paidInvoiceId(501), 'no database: the key falls back to the time');
    }
}
