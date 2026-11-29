<?php
// The HTTP layer under the client: an interface, so the tests answer with a
// fake, and the cURL implementation WHMCS uses.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Response
{
    /** @param array<string,string> $headers lower-case names */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }
}

/** No answer at all: DNS, connection, TLS, timeout. */
class TransportError extends \RuntimeException
{
}

/** The answer is longer than the caller takes: stopped while it came. */
final class TooLarge extends TransportError
{
}

interface Transport
{
    /**
     * @param array<string,string> $headers
     * @param int $maxBytes the longest body taken (0 = any)
     * @throws TransportError
     */
    public function send(string $method, string $url, array $headers, ?string $body, int $timeout, int $maxBytes = 0): Response;
}

final class CurlTransport implements Transport
{
    public function send(string $method, string $url, array $headers, ?string $body, int $timeout, int $maxBytes = 0): Response
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new TransportError('curl_init failed');
        }
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        $got = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method !== '' ? $method : 'GET',
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$got): int {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $got[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $over = false;
        if ($maxBytes > 0) {
            // a Content-Length above it is refused at once, a longer body stopped as it comes
            curl_setopt_array($ch, [
                CURLOPT_MAXFILESIZE => $maxBytes,
                CURLOPT_NOPROGRESS => false,
                CURLOPT_PROGRESSFUNCTION => static function ($ch, $total, int|float $now) use ($maxBytes, &$over): int {
                    $over = $over || $now > $maxBytes;
                    return $over ? 1 : 0;
                },
            ]);
        }
        $out = curl_exec($ch);
        if ($out === false) {
            $err = curl_error($ch);
            $no = curl_errno($ch);
            curl_close($ch);
            if ($over || $no === CURLE_FILESIZE_EXCEEDED) {
                throw new TooLarge($err !== '' ? $err : 'too large');
            }
            throw new TransportError($err !== '' ? $err : 'no answer');
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return new Response($status, $got, (string) $out);
    }
}
