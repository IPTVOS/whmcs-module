<?php
// The Reseller API v1 of an IPTV OS panel (core/internal/apiv1/openapi.json).

declare(strict_types=1);

namespace IptvOs\Whmcs;

/** A failed call: the panel's stable error code, or "network" without an answer. */
final class ApiError extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 0,
    ) {
        parent::__construct($message);
    }

    /** For WHMCS: the panel's message and the code ("Not enough credits. [insufficient_credits]"). */
    public function forWhmcs(): string
    {
        return rtrim($this->getMessage(), ' .') . '. [' . $this->errorCode . ']';
    }
}

final class Client
{
    /** The calls of one answer: retried with the same Idempotency-Key, so they cannot charge twice. */
    private const RETRY_STATUS = [429, 502, 503, 504];

    /** @var callable(string,string,string,array<string>):void|null */
    private $log;
    /** @var callable(int):void */
    private $sleep;
    /**
     * Whether the last write was answered from the panel's idempotency store
     * on its first try: an earlier call did the work. (A replay after a lost
     * answer of this call is this call's own result.)
     */
    public bool $replayed = false;
    /** The Idempotency-Key of the last write, for the activity ("" before one). */
    public string $lastIdempotencyKey = '';
    private Lang $lang;

    /**
     * @param callable(string,string,string,array<string>):void|null $log  action, request, response, secrets to mask
     * @param callable(int):void|null $sleep  seconds (the tests do not wait)
     */
    public function __construct(
        private string $base,
        private string $apiKey,
        private Transport $transport,
        ?callable $log = null,
        private int $timeout = 30,
        private int $retries = 2,
        ?callable $sleep = null,
        ?Lang $lang = null,
    ) {
        $this->log = $log;
        $this->lang = $lang ?? Lang::get('en');
        $this->sleep = $sleep ?? static function (int $s): void {
            sleep($s);
        };
    }

    /**
     * The panel's address from WHMCS' server: the hostname (maybe with a
     * scheme, a port or a path) and "Secure". Without a scheme: https.
     */
    public static function baseUrl(string $hostname, bool $secure = true, string $port = ''): string
    {
        $h = trim($hostname);
        if (!preg_match('~^https?://~i', $h)) {
            $h = ($secure ? 'https://' : 'http://') . $h;
        }
        $h = rtrim($h, '/');
        $h = preg_replace('~/api(/v1)?$~', '', $h) ?? $h;
        if ($port !== '' && ctype_digit($port) && !preg_match('~^https?://[^/]+:\d+~i', $h)) {
            $default = str_starts_with(strtolower($h), 'https://') ? '443' : '80';
            if ($port !== $default) {
                $h = preg_replace('~^(https?://[^/]+)~i', '$1:' . $port, $h) ?? $h;
            }
        }
        return $h;
    }

    public function panelUrl(): string
    {
        return $this->base;
    }

    /** @return array<string,mixed> */
    public function ping(): array
    {
        return $this->call('GET', '/ping', 'ping');
    }

    /** @return list<array<string,mixed>> */
    public function packages(): array
    {
        return Value::maps($this->call('GET', '/packages', 'packages')['packages'] ?? null);
    }

    /** @return array<string,mixed> */
    public function credits(): array
    {
        return $this->call('GET', '/credits', 'credits');
    }

    /** @return list<array<string,mixed>> */
    public function findLines(string $field, string $value): array
    {
        return Value::maps($this->call('GET', '/lines?' . http_build_query([$field => $value]), 'find-lines')['lines'] ?? null);
    }

    /** @return array<string,mixed> */
    public function getLine(int $id): array
    {
        return $this->call('GET', '/lines/' . $id, 'get-line');
    }

    /** @return array<string,mixed> */
    public function access(int $id): array
    {
        return $this->call('GET', '/lines/' . $id . '/access', 'access');
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    public function createLine(array $body, string $idemKey): array
    {
        return $this->call('POST', '/lines', 'create', $body, $idemKey);
    }

    /** @return array<string,mixed> */
    public function deleteLine(int $id, string $idemKey): array
    {
        return $this->call('DELETE', '/lines/' . $id, 'terminate', null, $idemKey);
    }

    /** @return array<string,mixed> */
    public function suspend(int $id, string $reason, string $idemKey): array
    {
        return $this->call('POST', '/lines/' . $id . '/suspend', 'suspend', $reason !== '' ? ['reason' => $reason] : [], $idemKey);
    }

    /** @return array<string,mixed> */
    public function unsuspend(int $id, string $idemKey): array
    {
        return $this->call('POST', '/lines/' . $id . '/unsuspend', 'unsuspend', [], $idemKey);
    }

    /** @return array<string,mixed> */
    public function renew(int $id, ?int $packageId, string $idemKey): array
    {
        return $this->call('POST', '/lines/' . $id . '/renew', 'renew', $packageId ? ['package_id' => $packageId] : [], $idemKey);
    }

    /** @return array<string,mixed> {line, charged} */
    public function changePackage(int $id, int $packageId, string $idemKey): array
    {
        return $this->call('POST', '/lines/' . $id . '/change-package', 'change-package', ['package_id' => $packageId], $idemKey);
    }

    /** @return array<string,mixed> */
    public function setPassword(int $id, string $password, string $idemKey): array
    {
        return $this->call('POST', '/lines/' . $id . '/password', 'password', ['password' => $password], $idemKey);
    }

    /**
     * One page of the account's lines by id (limit 1–500), for the
     * reconciliation, the import and WHMCS' Server Sync.
     *
     * @return array{lines:list<array<string,mixed>>,next:int|null}
     */
    public function linesPage(int $after = 0, int $limit = 500): array
    {
        $r = $this->call('GET', '/lines?' . http_build_query(['after' => $after, 'limit' => $limit]), 'list-lines');
        $next = $r['next_after'] ?? null;
        return ['lines' => Value::maps($r['lines'] ?? null), 'next' => $next === null ? null : Value::int($next)];
    }

    /**
     * Every line of the account (pages of 500).
     *
     * @return list<array<string,mixed>>
     */
    public function allLines(): array
    {
        $out = [];
        $after = 0;
        for ($pages = 0; $pages < 1000; $pages++) {
            $page = $this->linesPage($after);
            $out = array_merge($out, $page['lines']);
            if ($page['next'] === null || $page['next'] <= $after) {
                break;
            }
            $after = $page['next'];
        }
        return $out;
    }

    /**
     * The panel's own pending and paid orders on lines that have an
     * external_ref (lines WHMCS bills), every page.
     *
     * @return list<array<string,mixed>>
     */
    public function panelOrders(): array
    {
        $out = [];
        $after = 0;
        for ($pages = 0; $pages < 1000; $pages++) {
            $r = $this->call('GET', '/lines/panel-orders?' . http_build_query(['after' => $after, 'limit' => 500]), 'panel-orders');
            $out = array_merge($out, Value::maps($r['orders'] ?? null));
            $next = Value::int($r['next_after'] ?? null);
            if ($next <= $after) {
                break;
            }
            $after = $next;
        }
        return $out;
    }

    /**
     * Links a line to a WHMCS service ("" unlinks it); nothing is charged.
     *
     * @return array<string,mixed>
     */
    public function setExternalRef(int $id, string $ref, string $idemKey): array
    {
        return $this->call('POST', '/lines/' . $id . '/external-ref', 'external-ref', ['external_ref' => $ref], $idemKey);
    }

    /**
     * A one-time sign-in link to the panel, valid 60 seconds (on a line's
     * page when $lineId > 0). Needs the key's scope panel:login.
     *
     * @return array{url:string,expires_at:string}
     */
    public function sso(int $lineId = 0): array
    {
        $r = $this->call('POST', '/sso', 'sso', $lineId > 0 ? ['line_id' => $lineId] : []);
        return ['url' => Value::str($r['url'] ?? null), 'expires_at' => Value::str($r['expires_at'] ?? null)];
    }

    /**
     * One API call. Without an answer, on 429, 502–504 and while the same
     * key still runs (409 idempotency_in_progress) it is retried with the
     * same Idempotency-Key: the panel then answers the first result again
     * instead of charging a second time. Writes without a key are not retried.
     *
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function call(string $method, string $path, string $action, ?array $body = null, ?string $idemKey = null): array
    {
        $url = $this->base . '/api/v1' . $path;
        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => 'IPTVOS-WHMCS/' . Module::VERSION,
        ];
        $json = null;
        if ($body !== null) {
            $json = json_encode((object) $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $headers['Content-Type'] = 'application/json';
        }
        if ($idemKey !== null) {
            $headers['Idempotency-Key'] = $idemKey;
            $this->lastIdempotencyKey = $idemKey;
        }
        $retryable = $method === 'GET' || $idemKey !== null;
        $secrets = [$this->apiKey];
        if (is_array($body) && isset($body['password']) && is_string($body['password'])) {
            $secrets[] = $body['password'];
        }
        $this->replayed = false;

        for ($attempt = 0; ; $attempt++) {
            $again = $retryable && $attempt < $this->retries;
            $request = $method . ' ' . $url . ($idemKey !== null ? "\nIdempotency-Key: " . $idemKey : '') . ($json !== null ? "\n\n" . $json : '');
            try {
                $res = $this->transport->send($method, $url, $headers, $json, $this->timeout);
            } catch (TransportError $e) {
                $this->logCall($action, $request, 'no answer: ' . $e->getMessage(), $secrets);
                if ($again) {
                    ($this->sleep)($attempt + 1);
                    continue;
                }
                throw new ApiError('network', $this->lang->t('api.no_answer', ['error' => $e->getMessage()]));
            }
            $raw = json_decode($res->body, true);
            $data = is_array($raw) ? Value::map($raw) : null;
            if ($data !== null) {
                // a sign-in link is a login of its own: never in a log
                foreach ($action === 'sso' ? ['password', 'portal', 'url'] : ['password', 'portal'] as $k) {
                    if (isset($data[$k]) && is_string($data[$k]) && $data[$k] !== '') {
                        $secrets[] = $data[$k];
                    }
                }
            }
            $this->logCall($action, $request, 'HTTP ' . $res->status . "\n\n" . $res->body, $secrets);

            if ($res->status >= 200 && $res->status < 300) {
                if ($data === null) {
                    throw new ApiError('bad_answer', $this->lang->t('api.not_json'), $res->status);
                }
                $this->replayed = $attempt === 0 && ($res->headers['idempotent-replayed'] ?? '') === 'true';
                return $data;
            }
            $error = Value::map($data['error'] ?? null);
            $code = isset($error['code']) && is_string($error['code']) ? $error['code'] : '';
            $msg = isset($error['message']) && is_string($error['message']) ? $error['message'] : '';
            if ($again && (in_array($res->status, self::RETRY_STATUS, true) || $code === 'idempotency_in_progress')) {
                ($this->sleep)($attempt + 1);
                continue;
            }
            if ($code === '') {
                $code = match (true) {
                    $res->status === 401 => 'unauthorized',
                    $res->status === 403 => 'forbidden',
                    $res->status === 404 => 'not_found',
                    $res->status === 429 => 'rate_limited',
                    $res->status >= 500 => 'internal_error',
                    default => 'http_' . $res->status,
                };
            }
            if ($msg === '') {
                $msg = $res->status === 404 && $data === null
                    ? $this->lang->t('api.not_found')
                    : $this->lang->t('api.http', ['status' => $res->status]);
            }
            throw new ApiError($code, $msg, $res->status);
        }
    }

    /** @param list<string> $secrets */
    private function logCall(string $action, string $request, string $response, array $secrets): void
    {
        if ($this->log === null) {
            return;
        }
        ($this->log)($action, Mask::apply($request, $secrets), Mask::apply($response, $secrets), $secrets);
    }
}
