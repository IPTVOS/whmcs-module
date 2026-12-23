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
        /** The panel's Retry-After in seconds (a 429), 0 = none. */
        public readonly int $retryAfter = 0,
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
    /**
     * A 429 whose Retry-After is longer is not retried here: the key's
     * minute is used up (the panel says 60), and a retry after 1 and 2
     * seconds only fails again. The caller gets rate_limited and the wait.
     */
    private const RETRY_AFTER_MAX = 5;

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
     * scheme, a port or a path) and "Secure". Without a scheme: https. An
     * empty Port is kept as 0 in tblservers: no port, like ''.
     */
    public static function baseUrl(string $hostname, bool $secure = true, string $port = ''): string
    {
        $h = trim($hostname);
        if (!preg_match('~^https?://~i', $h)) {
            $h = ($secure ? 'https://' : 'http://') . $h;
        }
        $h = rtrim($h, '/');
        $h = preg_replace('~/api(/v1)?$~', '', $h) ?? $h;
        $port = trim($port);
        $port = ctype_digit($port) && (int) $port > 0 && (int) $port <= 65535 ? (string) (int) $port : '';
        if ($port !== '' && !preg_match('~^https?://[^/]+:\d+~i', $h)) {
            $default = str_starts_with(strtolower($h), 'https://') ? '443' : '80';
            if ($port !== $default) {
                $h = preg_replace('~^(https?://[^/]+)~i', '$1:' . $port, $h) ?? $h;
            }
        }
        return $h;
    }

    /**
     * The client of the WHMCS server in $params (a module call's, or
     * PanelServer's): its address and key, its calls in WHMCS' module log.
     *
     * @param array<string,mixed> $params
     */
    public static function forServer(array $params, Lang $lang, int $timeout = 30, int $retries = 2): self
    {
        $key = self::serverKey($params);
        $secure = $params['serversecure'] ?? true;
        $secure = $secure === true || Value::bool($secure);
        $base = self::baseUrl(Value::str($params['serverhostname'] ?? null), $secure, Value::str($params['serverport'] ?? null));
        $log = static function (string $action, string $request, string $response, array $secrets): void {
            if (function_exists('logModuleCall')) {
                // the request and answer are masked already; WHMCS masks the rest too
                $replace = [];
                foreach ($secrets as $secret) {
                    if (is_string($secret) && strlen($secret) >= 4) {
                        $replace[] = $secret;
                    }
                }
                \logModuleCall('iptvos', $action, $request, $response, '', $replace);
            }
        };
        return new self($base, $key, Module::$transport ?? new CurlTransport(), $log, $timeout, $retries, lang: $lang);
    }

    /**
     * The API key of a WHMCS server: Access Hash, else Password.
     *
     * @param array<string,mixed> $params
     */
    public static function serverKey(array $params): string
    {
        $key = trim(Value::str($params['serveraccesshash'] ?? null));
        return $key !== '' ? $key : trim(Value::str($params['serverpassword'] ?? null));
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

    /**
     * The account's storefronts and how each sells through another shop
     * (scope storefront:write).
     *
     * @return list<array<string,mixed>>
     */
    public function storefronts(): array
    {
        return Value::maps($this->call('GET', '/storefront/external-urls', 'storefronts')['storefronts'] ?? null);
    }

    /**
     * Sets a storefront's external-shop addresses (it replaces them all):
     * storefront_id, external, url, packages (id → address), renew_url,
     * panel_trials, panel_login.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed> the storefront as it is now
     */
    public function setStorefront(array $body, string $idemKey): array
    {
        return $this->call('PUT', '/storefront/external-urls', 'storefront', $body, $idemKey);
    }

    /** @return list<array<string,mixed>> */
    public function findLines(string $field, string $value): array
    {
        return Value::maps($this->call('GET', '/lines?' . http_build_query([$field => $value]), 'find-lines')['lines'] ?? null);
    }

    /**
     * The line of a service by its external_ref, null = none. external_ref
     * is unique only per owning account, and the key also sees the lines of
     * the accounts below its own (a team key every line): only the key's
     * own lines count. A panel that does not tell (no "own") must have just
     * one line with the ref.
     *
     * @return array<string,mixed>|null
     */
    public function findLineByRef(string $ref): ?array
    {
        $own = self::ownLines($this->findLines('external_ref', $ref));
        if (count($own) > 1) {
            throw new ApiError('external_ref_ambiguous', $this->lang->t('api.ref_ambiguous', ['ref' => $ref, 'n' => count($own)]));
        }
        return $own[0] ?? null;
    }

    /**
     * The lines that are the key's account's own: without the panel's "own"
     * (before it told) every line.
     *
     * @param list<array<string,mixed>> $lines
     * @return list<array<string,mixed>>
     */
    public static function ownLines(array $lines): array
    {
        return array_values(array_filter($lines, static fn (array $l): bool => ($l['own'] ?? true) === true));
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
        $url = Value::str($r['url'] ?? null);
        if (!$this->panelLink($url)) {
            throw new ApiError('bad_link', $this->lang->t('api.bad_link', ['host' => (string) parse_url($this->base, PHP_URL_HOST)]));
        }
        return ['url' => $url, 'expires_at' => Value::str($r['expires_at'] ?? null)];
    }

    /**
     * A sign-in link the module sends a browser to: http(s), on the host of
     * the server's address, the panel's sign-in path – nothing else (no
     * javascript:, no other site).
     */
    public function panelLink(string $url): bool
    {
        $u = parse_url($url);
        if (!is_array($u) || !in_array(strtolower($u['scheme'] ?? ''), ['https', 'http'], true) || isset($u['user']) || isset($u['pass'])) {
            return false;
        }
        $host = strtolower((string) parse_url($this->base, PHP_URL_HOST));
        return $host !== '' && strtolower($u['host'] ?? '') === $host && ($u['path'] ?? '') === '/api/auth/sso'
            && preg_match('/^t=[A-Za-z0-9_-]+$/', $u['query'] ?? '') === 1 && !isset($u['fragment'])
            && preg_match('/[\x00-\x20"\'<>\\\\]/', $url) !== 1;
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
            $wait = self::retryAfter($res->headers['retry-after'] ?? '');
            if ($again && $res->status === 429 && $wait > self::RETRY_AFTER_MAX) {
                $again = false;
            }
            if ($again && (in_array($res->status, self::RETRY_STATUS, true) || $code === 'idempotency_in_progress')) {
                ($this->sleep)($attempt + 1);
                continue;
            }
            throw $this->failure($res->status, $data, $res->status === 429 ? $wait : 0);
        }
    }

    /**
     * The zip of ping's whmcs_module (GET /api/v1/whmcs-module/download). It
     * is always fetched from this panel's address, never from a URL in an
     * answer, so the key goes nowhere else. Not retried; the caller checks
     * the zip (Updater).
     */
    public function downloadModule(int $maxBytes = Updater::MAX_ZIP): string
    {
        $url = $this->base . '/api/v1/whmcs-module/download';
        $headers = ['Authorization' => 'Bearer ' . $this->apiKey, 'Accept' => 'application/zip', 'User-Agent' => 'IPTVOS-WHMCS/' . Module::VERSION];
        $secrets = [$this->apiKey];
        try {
            $res = $this->transport->send('GET', $url, $headers, null, max($this->timeout, 60), $maxBytes);
        } catch (TooLarge $e) {
            $this->logCall('module-download', 'GET ' . $url, 'stopped: ' . $e->getMessage(), $secrets);
            throw new ApiError('too_large', $this->lang->t('api.too_large', ['max' => intdiv($maxBytes, 1 << 20)]));
        } catch (TransportError $e) {
            $this->logCall('module-download', 'GET ' . $url, 'no answer: ' . $e->getMessage(), $secrets);
            throw new ApiError('network', $this->lang->t('api.no_answer', ['error' => $e->getMessage()]));
        }
        $ok = $res->status === 200;
        $this->logCall('module-download', 'GET ' . $url, 'HTTP ' . $res->status . "\n\n" . ($ok ? strlen($res->body) . ' bytes' : $res->body), $secrets);
        if (!$ok) {
            $raw = json_decode($res->body, true);
            throw $this->failure($res->status, is_array($raw) ? Value::map($raw) : null);
        }
        if (strlen($res->body) > $maxBytes) {
            throw new ApiError('too_large', $this->lang->t('api.too_large', ['max' => intdiv($maxBytes, 1 << 20)]), $res->status);
        }
        return $res->body;
    }

    /** Retry-After in seconds (the panel sends seconds; a date or nothing = 0). */
    public static function retryAfter(string $v): int
    {
        $v = trim($v);
        return ctype_digit($v) ? min((int) $v, 3600) : 0;
    }

    /**
     * The error of an answer that is not 2xx: the panel's code and message,
     * else one from the status.
     *
     * @param array<string,mixed>|null $data
     */
    private function failure(int $status, ?array $data, int $retryAfter = 0): ApiError
    {
        $error = Value::map($data['error'] ?? null);
        $code = isset($error['code']) && is_string($error['code']) ? $error['code'] : '';
        $msg = isset($error['message']) && is_string($error['message']) ? $error['message'] : '';
        if ($code === '') {
            $code = match (true) {
                $status === 401 => 'unauthorized',
                $status === 403 => 'forbidden',
                $status === 404 => 'not_found',
                $status === 429 => 'rate_limited',
                $status >= 500 => 'internal_error',
                default => 'http_' . $status,
            };
        }
        if ($msg === '') {
            $msg = $status === 404 && $data === null
                ? $this->lang->t('api.not_found')
                : $this->lang->t('api.http', ['status' => $status]);
        }
        return new ApiError($code, $msg, $status, $retryAfter);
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
