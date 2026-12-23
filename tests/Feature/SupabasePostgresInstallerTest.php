<?php

namespace Tests\Feature;

use App\Support\InstallationManager;
use Tests\TestCase;

class SupabasePostgresInstallerTest extends TestCase
{
    public function test_only_supabase_direct_and_session_pooler_hosts_are_allowed_for_postgres(): void
    {
        $installer = app(InstallationManager::class);

        $this->assertTrue($installer->isAllowedDatabaseHost('db.abcdefghijklmnopqrst.supabase.co', 'pgsql'));
        $this->assertTrue($installer->isAllowedDatabaseHost('aws-0-ap-south-1.pooler.supabase.com', 'pgsql'));
        $this->assertFalse($installer->isAllowedDatabaseHost('localhost', 'pgsql'));
        $this->assertFalse($installer->isAllowedDatabaseHost('example.com', 'pgsql'));
        $this->assertFalse($installer->isAllowedDatabaseHost('db.abcdefghijklmnopqrst.supabase.co.attacker.example', 'pgsql'));
        $this->assertFalse($installer->isAllowedDatabaseHost('aws-0-ap-south-1.pooler.supabase.com.attacker.example', 'pgsql'));
    }

    public function test_existing_mysql_local_host_rules_remain_unchanged(): void
    {
        $installer = app(InstallationManager::class);

        $this->assertTrue($installer->isAllowedDatabaseHost('127.0.0.1', 'mysql'));
        $this->assertTrue($installer->isAllowedDatabaseHost('localhost', 'mysql'));
        $this->assertFalse($installer->isAllowedDatabaseHost('example.com', 'mysql'));
    }
}
