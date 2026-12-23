<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\ApiError;
use IptvOs\Whmcs\Client;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    private const KEY = 'ipk_testkey_0123456789abcdef';

    /** @var list<array{string,string,string,array<string>}> */
    private array $log = [];
    /** @var list<int> */
    private array $slept = [];

    private function client(FakePanel $p, int $retries = 2): Client
    {
        $this->log = [];
        $this->slept = [];
        return new Client('https://panel.example.com', self::KEY, $p, function (string $a, string $req, string $res, array $secrets): void {
            $this->log[] = [$a, $req, $res, $secrets];
        }, 30, $retries, function (int $s): void {
            $this->slept[] = $s;
        });
    }

    public function testBaseUrl(): void
    {
        $this->assertSame('https://panel.example.com', Client::baseUrl('panel.example.com'));
        $this->assertSame('http://panel.example.com', Client::baseUrl('panel.example.com', false));
        $this->assertSame('https://panel.example.com', Client::baseUrl('https://panel.example.com/'));
        $this->assertSame('https://panel.example.com', Client::baseUrl('https://panel.example.com/api/v1'));
        $this->assertSame('https://panel.example.com:8443', Client::baseUrl('panel.example.com', true, '8443'));
        $this->assertSame('https://panel.example.com', Client::baseUrl('panel.example.com', true, '443'));
        $this->assertSame('https://panel.example.com:9000', Client::baseUrl('https://panel.example.com:9000', true, '8443'));
        // WHMCS keeps an empty Port as 0 in tblservers: no port
        $this->assertSame('https://panel.example.com', Client::baseUrl('panel.example.com', true, '0'));
        $this->assertSame('http://panel.example.com', Client::baseUrl('panel.example.com', false, '0'));
        $this->assertSame('https://panel.example.com:8443', Client::baseUrl('panel.example.com', true, ' 08443 '));
        $this->assertSame('https://panel.example.com', Client::baseUrl('panel.example.com', true, '70000'));
    }

    public function testSendsKeyAndIdempotencyKey(): void
    {
        $p = (new FakePanel())->on('POST /lines/42/suspend', 200, line(42, ['status' => 'suspended']));
        $line = $this->client($p)->suspend(42, 'Overdue on Invoice #9', 'whmcs:501:suspend:1764300000');
        $this->assertSame('suspended', $line['status']);
        $r = $p->requests[0];
        $this->assertSame('https://panel.example.com/api/v1/lines/42/suspend', $r['url']);
        $this->assertSame('Bearer ' . self::KEY, $r['headers']['Authorization']);
        $this->assertSame('whmcs:501:suspend:1764300000', $r['headers']['Idempotency-Key']);
        $this->assertSame('application/json', $r['headers']['Content-Type']);
        $this->assertSame(['reason' => 'Overdue on Invoice #9'], $r['body']);
    }

    public function testRetriesATimeoutWithTheSameKey(): void
    {
        $p = (new FakePanel())->timeout('POST /lines/42/renew')->on('POST /lines/42/renew', 200, line(42), ['idempotent-replayed' => 'true']);
        $c = $this->client($p);
        $c->renew(42, 7, 'whmcs:501:renew:88');
        $this->assertCount(2, $p->requests);
        $this->assertSame('whmcs:501:renew:88', $p->requests[0]['headers']['Idempotency-Key']);
        $this->assertSame('whmcs:501:renew:88', $p->requests[1]['headers']['Idempotency-Key']);
        $this->assertSame($p->requests[0]['body'], $p->requests[1]['body']);
        $this->assertFalse($c->replayed, 'the replay of its own lost answer');
        $this->assertSame([1], $this->slept);

        $p2 = (new FakePanel())->on('POST /lines/42/renew', 200, line(42), ['idempotent-replayed' => 'true']);
        $c2 = $this->client($p2);
        $c2->renew(42, 7, 'whmcs:501:renew:88');
        $this->assertTrue($c2->replayed, 'an earlier call did it');
    }

    public function testRetriesWhileTheKeyIsInProgressAndOn503(): void
    {
        $p = (new FakePanel())
            ->fail('POST /lines', 'idempotency_in_progress', 'Still running.', 409)
            ->on('POST /lines', 503, null)
            ->on('POST /lines', 201, line(42));
        $this->assertSame(42, $this->client($p)->createLine(['package_id' => 7], 'whmcs:501:create:1')['id']);
        $this->assertCount(3, $p->requests);
        $this->assertSame([1, 2], $this->slept);
    }

    /** A 429 with a short Retry-After is retried; the panel's 60 seconds (the key's minute is used up) go to the caller. */
    public function testRateLimitTellsTheWait(): void
    {
        $limited = ['error' => ['code' => 'rate_limited', 'message' => 'Too many requests']];
        $p = (new FakePanel())->on('GET /lines/42', 429, $limited, ['retry-after' => '2'])->on('GET /lines/42', 200, line(42));
        $this->assertSame(42, $this->client($p)->getLine(42)['id']);
        $this->assertSame([1], $this->slept);

        $p = (new FakePanel())->on('GET /lines/42', 429, $limited, ['retry-after' => '60']);
        try {
            $this->client($p)->getLine(42);
            $this->fail('no error');
        } catch (ApiError $e) {
            $this->assertSame(['rate_limited', 429, 60], [$e->errorCode, $e->httpStatus, $e->retryAfter]);
        }
        $this->assertCount(1, $p->requests, 'not retried after 1 and 2 seconds');
        $this->assertSame([], $this->slept);
        $this->assertSame([0, 0, 3600, 5], [Client::retryAfter(''), Client::retryAfter('Wed, 21 Oct 2026 07:28:00 GMT'), Client::retryAfter('99999'), Client::retryAfter(' 5 ')]);
    }

    public function testGivesUpAfterTheRetries(): void
    {
        $p = (new FakePanel())->timeout('POST /lines');
        try {
            $this->client($p)->createLine(['package_id' => 7], 'whmcs:501:create:1');
            $this->fail('no error');
        } catch (ApiError $e) {
            $this->assertSame('network', $e->errorCode);
        }
        $this->assertCount(3, $p->requests);
    }

    public function testStableErrorCode(): void
    {
        $p = (new FakePanel())->fail('POST /lines', 'insufficient_credits', 'Not enough credits.', 422);
        try {
            $this->client($p)->createLine(['package_id' => 7], 'whmcs:501:create:1');
            $this->fail('no error');
        } catch (ApiError $e) {
            $this->assertSame('insufficient_credits', $e->errorCode);
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('Not enough credits. [insufficient_credits]', $e->forWhmcs());
        }
        $this->assertCount(1, $p->requests, 'a refusal is not retried');
    }

    public function testErrorWithoutJson(): void
    {
        $p = (new FakePanel())->on('GET /ping', 401, null);
        try {
            $this->client($p)->ping();
            $this->fail('no error');
        } catch (ApiError $e) {
            $this->assertSame('unauthorized', $e->errorCode);
        }
    }

    public function testNonJsonSuccessIsAnError(): void
    {
        $p = new FakePanel();
        $p->on('GET /ping', 200, null);
        $this->expectException(ApiError::class);
        $this->client($p)->ping();
    }

    public function testFindLinesQuery(): void
    {
        $p = (new FakePanel())->on('GET /lines', 200, ['lines' => [line(42)]]);
        $this->assertSame(42, $this->client($p)->findLines('external_ref', '501')[0]['id']);
        $this->assertSame('/lines?external_ref=501', $p->requests[0]['path']);
    }

    public function testFindLineByRefTakesTheOwnLine(): void
    {
        $p = (new FakePanel())->on('GET /lines', 200, ['lines' => [line(90, ['own' => false]), line(42, ['own' => true])]]);
        $this->assertSame(42, $this->client($p)->findLineByRef('501')['id'] ?? null);
        $p = (new FakePanel())->on('GET /lines', 200, ['lines' => [line(90, ['own' => false])]]);
        $this->assertNull($this->client($p)->findLineByRef('501'));
        $p = (new FakePanel())->on('GET /lines', 200, ['lines' => [line(42)]]);
        $this->assertSame(42, $this->client($p)->findLineByRef('501')['id'] ?? null, 'a panel that does not say "own": its one line');
        $p = (new FakePanel())->on('GET /lines', 200, ['lines' => [line(90), line(42)]]);
        try {
            $this->client($p)->findLineByRef('501');
            $this->fail('two lines with the ref');
        } catch (ApiError $e) {
            $this->assertSame('external_ref_ambiguous', $e->errorCode);
            $this->assertStringContainsString('2 lines', $e->getMessage());
        }
    }

    public function testSsoLinkMustBeThePanels(): void
    {
        $c = $this->client(new FakePanel());
        $this->assertTrue($c->panelLink('https://panel.example.com/api/auth/sso?t=Ab-9_x'));
        $this->assertTrue($c->panelLink('https://PANEL.example.com/api/auth/sso?t=Ab9'), 'the host in any case');
        foreach ([
            'javascript:alert(1)//https://panel.example.com/api/auth/sso?t=a',
            'https://evil.example.net/api/auth/sso?t=a',
            'https://panel.example.com.evil.example.net/api/auth/sso?t=a',
            'https://panel.example.com@evil.example.net/api/auth/sso?t=a',
            'https://user@panel.example.com/api/auth/sso?t=a',
            'https://panel.example.com/somewhere?t=a',
            'https://panel.example.com/api/auth/sso?t=a&next=//evil.example.net',
            'https://panel.example.com/api/auth/sso?t=a"onmouseover="x',
            'https://panel.example.com/api/auth/sso?t=a#x',
            'ftp://panel.example.com/api/auth/sso?t=a',
            '//panel.example.com/api/auth/sso?t=a',
            '',
        ] as $url) {
            $this->assertFalse($c->panelLink($url), $url);
        }
        $p = (new FakePanel())->on('POST /sso', 200, ['url' => 'javascript:alert(document.cookie)', 'expires_at' => '2026-11-29T09:01:00Z']);
        try {
            $this->client($p)->sso(42);
            $this->fail('a link that is not the panel\'s');
        } catch (ApiError $e) {
            $this->assertSame('bad_link', $e->errorCode);
            $this->assertStringContainsString('panel.example.com', $e->getMessage());
        }
    }

    public function testDownloadStopsAtTheLimit(): void
    {
        $p = (new FakePanel())->on('GET /whmcs-module/download', 200, ['zip' => str_repeat('x', 200)]);
        try {
            $this->client($p)->downloadModule(100);
            $this->fail('a download over the limit');
        } catch (ApiError $e) {
            $this->assertSame('too_large', $e->errorCode);
            $this->assertSame('The download is larger than 0 MB', $e->getMessage());
        }
        $this->assertSame([100], $p->limits, 'the transport is told the limit: cURL stops there');
        $this->assertSame('{"zip":"x"}', $this->client((new FakePanel())->on('GET /whmcs-module/download', 200, ['zip' => 'x']))->downloadModule(100));
    }

    public function testMaskGoEscapes(): void
    {
        $portal = 'https://tv.example.com/p/?a=1&b=Zx81kq';
        $this->assertSame('{"portal":"********"}', \IptvOs\Whmcs\Mask::apply('{"portal":"https://tv.example.com/p/?a=1\\u0026b=Zx81kq"}', [$portal]));
    }

    /**
     * IPT-574: the panel's access answer as Go writes it (url.PathEscape in the
     * playlist path, url.Values in the query, encoding/json's &).
     */
    public function testMaskPasswordInThePanelsLinks(): void
    {
        $pw = 'Ab+c%d!e@f=g:h;~&';
        $go = '{"legacy":"https://tv.example.com/get.php?password=Ab%2Bc%25d%21e%40f%3Dg%3Ah%3B~%26&type=m3u&username=demo1234",'
            . '"m3u":"https://tv.example.com/playlist/demo1234/Ab+c%25d%21e@f=g:h%3B~&/m3u?output=ts",'
            . '"password":"Ab+c%d!e@f=g:h;~&",'
            . '"player_api":"https://tv.example.com/player_api.php?password=Ab%2Bc%25d%21e%40f%3Dg%3Ah%3B~%26&username=demo1234"}';
        $want = '{"legacy":"https://tv.example.com/get.php?password=********&type=m3u&username=demo1234",'
            . '"m3u":"https://tv.example.com/playlist/demo1234/********/m3u?output=ts",'
            . '"password":"********",'
            . '"player_api":"https://tv.example.com/player_api.php?password=********&username=demo1234"}';
        $this->assertSame($want, \IptvOs\Whmcs\Mask::apply($go, [$pw]));
        $this->assertSame('Ab+c%25d%21e@f=g:h%3B~&', \IptvOs\Whmcs\Mask::goPathEscape($pw));
        // a password WHMCS does not know (changed in the panel): the links' shape still masks it
        $this->assertSame(
            '{"m3u":"https://tv.example.com/playlist/demo1234/********/m3u_plus?output=ts","player_api":"https://tv.example.com/player_api.php?password=********&username=demo1234"}',
            \IptvOs\Whmcs\Mask::apply('{"m3u":"https://tv.example.com/playlist/demo1234/Other%21pw/m3u_plus?output=ts","player_api":"https://tv.example.com/player_api.php?password=Other%21pw&username=demo1234"}', []),
        );
    }

    public function testLogMasksKeyPasswordAndPortal(): void
    {
        $access = [
            'kind' => 'line', 'server' => 'https://tv.example.com', 'username' => 'demo1234', 'password' => 'S3cret+Pass',
            'm3u' => 'https://tv.example.com/get.php?username=demo1234&password=S3cret%2BPass&type=m3u',
            'portal' => 'https://tv.example.com/p/Zx81kq/c/',
        ];
        $p = (new FakePanel())
            ->on('POST /lines/42/password', 200, line(42))
            ->on('GET /lines/42/access', 200, $access);
        $c = $this->client($p);
        $c->setPassword(42, 'N3wPassw0rd', 'whmcs:501:password:1');
        $c->access(42);
        $all = json_encode(array_map(static fn (array $l): array => [$l[1], $l[2]], $this->log), JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString(self::KEY, $all);
        $this->assertStringNotContainsString('N3wPassw0rd', $all);
        $this->assertStringNotContainsString('S3cret+Pass', $all);
        $this->assertStringNotContainsString('S3cret%2BPass', $all);
        $this->assertStringNotContainsString('Zx81kq', $all);
        $this->assertStringContainsString('demo1234', $all);
        $this->assertStringContainsString('Idempotency-Key: whmcs:501:password:1', $this->log[0][1]);
        $this->assertContains('S3cret+Pass', $this->log[1][3], 'the secrets go to logModuleCall\'s replace list too');
    }
}
