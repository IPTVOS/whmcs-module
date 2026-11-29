<?php
// The addon's tables, by module version. Activate runs every step, Upgrade
// (WHMCS calls it with the version installed before) the newer ones. Each
// step checks what is there first, so running it twice changes nothing. A new
// version that changes the schema adds a step here; a step never changes an
// earlier one. Deactivate keeps the tables (the activity is a record).

declare(strict_types=1);

namespace IptvOs\Whmcs;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

final class Migrations
{
    public function __construct(private Builder $schema)
    {
    }

    /** @return array<string,callable():void> version → step, in version order */
    public function steps(): array
    {
        return [
            '1.0.0' => $this->v1_0_0(...),
        ];
    }

    /** @return list<string> the versions whose step ran */
    public function install(): array
    {
        return $this->upgrade('0');
    }

    /** @return list<string> the versions whose step ran */
    public function upgrade(string $from): array
    {
        $from = preg_match('/^\d+(\.\d+)*(-[0-9A-Za-z.]+)?$/', trim($from)) ? trim($from) : ''; // "1.0.0-beta.1" is older than "1.0.0"
        $ran = [];
        foreach ($this->steps() as $version => $step) {
            if ($from === '' || version_compare($version, $from, '>')) {
                $step();
                $ran[] = $version;
            }
        }
        DbActivityLog::forget();
        return $ran;
    }

    /** The activity table. */
    private function v1_0_0(): void
    {
        if ($this->schema->hasTable(Activity::TABLE)) {
            return;
        }
        $this->schema->create(Activity::TABLE, static function (Blueprint $t): void {
            $t->increments('id');
            $t->dateTime('created_at');
            $t->string('action', 32);
            $t->unsignedInteger('service_id')->nullable();
            $t->unsignedInteger('server_id')->nullable();
            $t->unsignedInteger('admin_id')->nullable();
            $t->string('result', 16);
            $t->string('error_code', 64)->default('');
            $t->text('message');
            $t->string('idempotency_key', 128)->default('');
            $t->unsignedInteger('duration_ms')->default(0);
            $t->index('created_at');
            $t->index('service_id');
        });
    }
}
