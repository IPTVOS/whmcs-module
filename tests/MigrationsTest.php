<?php

declare(strict_types=1);

namespace IptvOs\Whmcs\Tests;

use Illuminate\Database\Schema\Builder;
use IptvOs\Whmcs\Activity;
use IptvOs\Whmcs\Health;
use IptvOs\Whmcs\Importer;
use IptvOs\Whmcs\Migrations;
use IptvOs\Whmcs\Mismatches;
use IptvOs\Whmcs\Module;
use PHPUnit\Framework\TestCase;

final class MigrationsTest extends TestCase
{
    public function testInstallMakesTheActivityTable(): void
    {
        $schema = new Builder();
        $this->assertSame(['1.0.0'], (new Migrations($schema))->install());
        $t = $schema->tables[Activity::TABLE];
        $this->assertSame(
            ['id', 'created_at', 'action', 'service_id', 'server_id', 'admin_id', 'result', 'error_code', 'message', 'idempotency_key', 'duration_ms'],
            array_keys($t->columns),
        );
        $this->assertTrue($t->columns['service_id']->nullable);
        $this->assertSame(128, $t->columns['idempotency_key']->length);
        $this->assertSame('', $t->columns['error_code']->default);
        $this->assertSame(['created_at', 'service_id'], $t->indexes);
        // the row of an activity fits the table
        $row = Activity::fromResult('create', 501, 'success')->row(new \DateTimeImmutable());
        $this->assertSame([], array_values(array_diff(array_keys($row), array_keys($t->columns))));
    }

    public function testInstallMakesTheManagersTables(): void
    {
        $schema = new Builder();
        (new Migrations($schema))->install();
        $this->assertSame([Activity::TABLE, Mismatches::TABLE, Importer::TABLE, Health::TABLE], array_keys($schema->tables));
        $m = $schema->tables[Mismatches::TABLE];
        $this->assertSame(['id', 'server_id', 'ref', 'kind', 'service_id', 'line_id', 'order_id', 'fix', 'detail', 'first_seen', 'last_seen', 'reviewed_at', 'reviewed_by'], array_keys($m->columns));
        $this->assertSame(['unique:server_id,ref', 'reviewed_at'], $m->indexes);
        $this->assertTrue($m->columns['reviewed_at']->nullable);
        $this->assertSame(['id', 'batch', 'server_id', 'line_id', 'state', 'client_id', 'product_id', 'service_id', 'plan', 'message', 'updated_at'], array_keys($schema->tables[Importer::TABLE]->columns));
        $this->assertSame(['unique:server_id'], $schema->tables[Health::TABLE]->indexes);

        // a 1.0.0 that made only the activity table (a pre-release) gets the others
        $old = new Builder();
        $old->tables[Activity::TABLE] = $schema->tables[Activity::TABLE];
        (new Migrations($old))->upgrade('1.0.0-beta.1');
        $this->assertSame(3, $old->creates);
    }

    public function testRunningTwiceChangesNothing(): void
    {
        $schema = new Builder();
        $m = new Migrations($schema);
        $m->install();
        $m->install();
        $this->assertSame(4, $schema->creates, 'each table once');
    }

    public function testUpgradeRunsTheNewerSteps(): void
    {
        $schema = new Builder();
        $m = new Migrations($schema);
        $this->assertSame([], $m->upgrade('1.0.0'), 'from this version: nothing');
        $this->assertSame(['1.0.0'], $m->upgrade('1.0.0-beta.1'), 'a pre-release is older than its version');
        $this->assertSame(['1.0.0'], $m->upgrade('0.9.0'));
        $this->assertSame(['1.0.0'], $m->upgrade('garbage'), 'an unknown version: every step (each checks first)');
        $this->assertSame(4, $schema->creates);
    }

    /** The steps are in version order, and none is newer than the module. */
    public function testStepsInOrder(): void
    {
        $versions = array_keys((new Migrations(new Builder()))->steps());
        $sorted = $versions;
        usort($sorted, 'version_compare');
        $this->assertSame($sorted, $versions);
        $this->assertTrue(version_compare((string) end($versions), Module::VERSION, '<='));
    }
}
