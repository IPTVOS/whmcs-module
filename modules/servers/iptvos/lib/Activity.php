<?php
// The module's own record of every call (Create, Renew…): the service, the
// result, the panel's error code and the Idempotency-Key, in the table
// mod_iptvos_activity (Migrations). It does not depend on WHMCS' module log
// being switched on. The table comes with the addon (IPTV OS Manager); without
// it the server module records nothing and works as before.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Activity
{
    public const TABLE = 'mod_iptvos_activity';

    public function __construct(
        public readonly string $action,
        public readonly int $serviceId,
        public readonly bool $ok,
        public readonly string $message = '',
        public readonly string $errorCode = '',
        public readonly string $idempotencyKey = '',
        public readonly int $serverId = 0,
        public readonly int $adminId = 0,
        public readonly int $durationMs = 0,
    ) {
    }

    /**
     * The activity of a module function from what it answered to WHMCS:
     * "success", or the error with the panel's code at the end ("… [insufficient_credits]").
     */
    public static function fromResult(string $action, int $serviceId, string $result, string $idempotencyKey = '', int $serverId = 0, int $adminId = 0, int $durationMs = 0, string $note = ''): self
    {
        $ok = $result === 'success';
        $code = !$ok && preg_match('/\[([a-z0-9_]+)\]$/', $result, $m) ? $m[1] : '';
        return new self($action, $serviceId, $ok, $ok ? $note : $result, $code, $idempotencyKey, $serverId, $adminId, $durationMs);
    }

    /** @return array<string,string|int|null> the table's row */
    public function row(\DateTimeInterface $at): array
    {
        return [
            'created_at' => $at->format('Y-m-d H:i:s'),
            'action' => substr($this->action, 0, 32),
            'service_id' => $this->serviceId > 0 ? $this->serviceId : null,
            'server_id' => $this->serverId > 0 ? $this->serverId : null,
            'admin_id' => $this->adminId > 0 ? $this->adminId : null,
            'result' => $this->ok ? 'success' : 'error',
            'error_code' => substr($this->errorCode, 0, 64),
            'message' => mb_substr($this->message, 0, 2000),
            'idempotency_key' => substr($this->idempotencyKey, 0, 128),
            'duration_ms' => max(0, $this->durationMs),
        ];
    }
}

interface ActivityLog
{
    public function record(Activity $a): void;
}

/** The activity in WHMCS' database. A missing table (no addon) or a failed write never fails the call. */
final class DbActivityLog implements ActivityLog
{
    private static ?bool $hasTable = null;

    /** @param list<string> $secrets masked in the message */
    public function __construct(private array $secrets = [])
    {
    }

    public function record(Activity $a): void
    {
        try {
            self::$hasTable ??= \WHMCS\Database\Capsule::schema()->hasTable(Activity::TABLE);
            if (!self::$hasTable) {
                return;
            }
            $row = $a->row(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            $row['message'] = Mask::apply((string) $row['message'], $this->secrets);
            \WHMCS\Database\Capsule::table(Activity::TABLE)->insert($row);
        } catch (\Throwable) {
            // the call itself counts, not its record
        }
    }

    /** For the tests and after the addon made the table. */
    public static function forget(): void
    {
        self::$hasTable = null;
    }
}

final class NullActivityLog implements ActivityLog
{
    public function record(Activity $a): void
    {
    }
}
