<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use IptvOs\Whmcs\Response;
use IptvOs\Whmcs\Store;
use IptvOs\Whmcs\Transport;
use IptvOs\Whmcs\TransportError;

/** A panel that answers from a script: "METHOD /path" → answers in order (the last one repeats). */
final class FakePanel implements Transport
{
    /** @var array<string,list<Response|TransportError>> */
    private array $routes = [];
    /** @var list<array{method:string,url:string,path:string,headers:array<string,string>,body:?array}> */
    public array $requests = [];

    /** @param array<string,mixed>|null $json */
    public function on(string $route, int $status, ?array $json, array $headers = []): self
    {
        $this->routes[$route][] = new Response($status, $headers, $json === null ? '' : json_encode($json, JSON_UNESCAPED_SLASHES));
        return $this;
    }

    public function fail(string $route, string $code, string $message, int $status): self
    {
        return $this->on($route, $status, ['error' => ['code' => $code, 'message' => $message]]);
    }

    public function timeout(string $route): self
    {
        $this->routes[$route][] = new TransportError('Operation timed out after 30001 milliseconds');
        return $this;
    }

    /** @var list<int> the maxBytes of each request */
    public array $limits = [];

    public function send(string $method, string $url, array $headers, ?string $body, int $timeout, int $maxBytes = 0): Response
    {
        $this->limits[] = $maxBytes;
        $path = (string) preg_replace('~^https?://[^/]+(/.*?)?/api/v1~', '', $url);
        $route = $method . ' ' . (string) strtok($path, '?');
        $this->requests[] = [
            'method' => $method, 'url' => $url, 'path' => $path, 'headers' => $headers,
            'body' => $body === null ? null : json_decode($body, true),
        ];
        $queue = $this->routes[$route] ?? null;
        if ($queue === null) {
            return new Response(404, [], json_encode(['error' => ['code' => 'not_found', 'message' => 'no route ' . $route]]));
        }
        $next = count($queue) > 1 ? array_shift($this->routes[$route]) : $queue[0];
        if ($next instanceof TransportError) {
            throw $next;
        }
        if ($maxBytes > 0 && strlen($next->body) > $maxBytes) {
            throw new \IptvOs\Whmcs\TooLarge('Maximum file size exceeded'); // as cURL stops it
        }
        return $next;
    }

    /** @return list<array{method:string,url:string,path:string,headers:array<string,string>,body:?array}> */
    public function writes(): array
    {
        return array_values(array_filter($this->requests, static fn (array $r): bool => $r['method'] !== 'GET'));
    }
}

final class MemoryStore implements Store
{
    /** @var array<int,int> */
    public array $lines = [];
    /** @var list<array{int,string,string}> */
    public array $credentials = [];
    /** @var array<int,int> */
    public array $invoices = [];

    public function lineId(int $serviceId): ?int
    {
        return $this->lines[$serviceId] ?? null;
    }

    public function saveLineId(int $serviceId, ?int $lineId): void
    {
        if ($lineId === null) {
            unset($this->lines[$serviceId]);
        } else {
            $this->lines[$serviceId] = $lineId;
        }
    }

    public function saveCredentials(int $serviceId, string $username, string $password): void
    {
        $this->credentials[] = [$serviceId, $username, $password];
    }

    public function paidInvoiceId(int $serviceId): ?int
    {
        return $this->invoices[$serviceId] ?? null;
    }
}

/** WHMCS' $params['model'] as far as the module uses it. */
final class FakeModel
{
    public FakeProperties $serviceProperties;

    public function __construct(public string $billingcycle = 'Monthly')
    {
        $this->serviceProperties = new FakeProperties();
    }
}

final class FakeProperties
{
    /** @var array<string,string> */
    public array $values = [];

    public function get(string $name): string
    {
        return $this->values[$name] ?? '';
    }

    /** @param array<string,string> $values */
    public function save(array $values): void
    {
        $this->values = array_merge($this->values, $values);
    }
}

/** @return array<string,mixed> */
function line(int $id = 42, array $over = []): array
{
    return array_merge([
        'id' => $id, 'username' => 'demo1234', 'kind' => 'line', 'status' => 'active', 'expired' => false,
        'exp_date' => '2026-12-28T10:00:00Z', 'package_id' => 7, 'package_name' => 'Basic 30', 'max_connections' => 1,
        'is_trial' => false, 'macs' => [], 'external_ref' => '501', 'notes' => '', 'created_at' => '2026-11-28T10:00:00Z',
    ], $over);
}
