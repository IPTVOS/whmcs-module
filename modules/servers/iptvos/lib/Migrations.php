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

    /**
     * The activity, the mismatches of the reconciliation, the import's
     * batches and the panels' kept health. Each table is made when missing.
     */
    private function v1_0_0(): void
    {
        $this->table(Activity::TABLE, static function (Blueprint $t): void {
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
        $this->table(Mismatches::TABLE, static function (Blueprint $t): void {
            $t->increments('id');
            $t->unsignedInteger('server_id');
            $t->string('ref', 128);
            $t->string('kind', 32);
            $t->unsignedInteger('service_id')->nullable();
            $t->unsignedInteger('line_id')->nullable();
            $t->unsignedInteger('order_id')->nullable();
            $t->string('fix', 32)->default('');
            $t->text('detail');
            $t->dateTime('first_seen');
            $t->dateTime('last_seen');
            $t->dateTime('reviewed_at')->nullable();
            $t->unsignedInteger('reviewed_by')->nullable();
            $t->unique(['server_id', 'ref']);
            $t->index('reviewed_at');
        });
        $this->table(Importer::TABLE, static function (Blueprint $t): void {
            $t->increments('id');
            $t->string('batch', 32);
            $t->unsignedInteger('server_id');
            $t->unsignedInteger('line_id');
            $t->string('state', 16);
            $t->unsignedInteger('client_id')->nullable();
            $t->unsignedInteger('product_id')->nullable();
            $t->unsignedInteger('service_id')->nullable();
            $t->text('plan');
            $t->text('message');
            $t->dateTime('updated_at');
            $t->index('batch');
        });
        $this->table(Health::TABLE, static function (Blueprint $t): void {
            $t->unsignedInteger('server_id');
            $t->dateTime('checked_at');
            $t->text('data');
            $t->unique('server_id');
        });
    }

    /** @param \Closure(Blueprint):void $columns */
    private function table(string $name, \Closure $columns): void
    {
        if (!$this->schema->hasTable($name)) {
            $this->schema->create($name, $columns);
        }
    }
}
