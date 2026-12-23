<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PostgresDatabaseCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_gateway_migrations_run_in_the_private_postgres_schema(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver !== 'pgsql') {
            if (filter_var(env('REQUIRE_POSTGRES_COMPATIBILITY_TEST', false), FILTER_VALIDATE_BOOLEAN)) {
                $this->fail("The PostgreSQL CI job must use the pgsql driver; it connected using [{$driver}].");
            }

            $this->markTestSkipped('This compatibility test runs only against PostgreSQL.');
        }

        $schema = DB::connection()->selectOne('SELECT current_schema() AS schema_name');
        $this->assertSame('upi_gateway', $schema->schema_name);

        foreach ([
            'users',
            'payment_accounts',
            'orders',
            'webhook_logs',
            'webhook_outbox',
            'verification_nodes',
            'invoices',
            'billing_payments',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Expected {$table} in the upi_gateway schema.");
        }

        DB::table('installation_guards')->insert([
            'name' => 'postgres_compatibility_probe',
            'created_at' => now(),
        ]);

        $this->assertDatabaseHas('installation_guards', [
            'name' => 'postgres_compatibility_probe',
        ]);
    }
}
