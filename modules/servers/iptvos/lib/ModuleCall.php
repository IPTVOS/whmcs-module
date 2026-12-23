<?php
// A module function (Create, Renew…) as WHMCS calls it, with its activity:
// the result, the panel's error code, the Idempotency-Key and how long it took.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class ModuleCall
{
    /** @var callable():float */
    private $clock;

    /** @param callable():float|null $clock seconds (microtime) */
    public function __construct(
        private Provisioner $provisioner,
        private ActivityLog $log,
        private int $serverId = 0,
        private int $adminId = 0,
        ?callable $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /** @param callable(Provisioner,Service):string $fn */
    public function run(string $action, Service $s, callable $fn): string
    {
        $client = $this->provisioner->client();
        $client->lastIdempotencyKey = '';
        $this->provisioner->note = '';
        $start = ($this->clock)();
        try {
            $result = $fn($this->provisioner, $s);
        } catch (\Throwable $e) {
            $this->record($action, $s, 'error: ' . $e->getMessage(), $client->lastIdempotencyKey, $start);
            throw $e;
        }
        $this->record($action, $s, $result, $client->lastIdempotencyKey, $start, $this->provisioner->note);
        return $result;
    }

    private function record(string $action, Service $s, string $result, string $key, float $start, string $note = ''): void
    {
        $ms = (int) round((($this->clock)() - $start) * 1000);
        $this->log->record(Activity::fromResult($action, $s->id, $result, $key, $this->serverId, $this->adminId, $ms, $note));
    }
}
