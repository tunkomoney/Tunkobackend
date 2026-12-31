<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigrationForeignKeyCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_deferred_foreign_keys_are_added_without_rewriting_existing_rows_or_migration_history(): void
    {
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'first_name' => 'Synthetic',
            'last_name' => 'Customer',
            'username' => 'migration_fixture',
            'email' => 'migration-fixture@example.test',
            'phone' => '+2348000000091',
            'password' => 'synthetic-test-hash',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $adminId = DB::table('admins')->insertGetId([
            'name' => 'Synthetic Reviewer',
            'email' => 'migration-reviewer@example.test',
            'password' => 'synthetic-test-hash',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $countryId = DB::table('countries')->insertGetId([
            'name' => 'Synthetic Country',
            'iso2' => 'ZZ',
            'iso3' => 'ZZZ',
            'currency' => 'XOF',
            'currency_name' => 'Synthetic Unit',
            'phone_code' => '+999',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $kycId = DB::table('kycs')->insertGetId([
            'user_id' => $userId,
            'first_name' => 'Synthetic',
            'last_name' => 'Customer',
            'reviewed_by' => $adminId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $exchangeRateId = DB::table('exchange_rates')->insertGetId([
            'from_country_id' => $countryId,
            'to_country_id' => $countryId,
            'from_currency' => 'XOF',
            'to_currency' => 'XOF',
            'buy_rate' => '1.000000',
            'sell_rate' => '1.000000',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Schema::table('kycs', fn (Blueprint $table) => $table->dropForeign('kycs_reviewed_by_foreign'));
        Schema::table('exchange_rates', function (Blueprint $table): void {
            $table->dropForeign('exchange_rates_from_country_id_foreign');
            $table->dropForeign('exchange_rates_to_country_id_foreign');
        });

        $migrationPath = base_path('database/migrations/2026_12_12_000001_ensure_deferred_foreign_keys_exist.php');
        $migration = require $migrationPath;
        $migration->up();
        $migration->up();

        $this->assertTrue($this->hasForeignKey('kycs', 'reviewed_by', 'admins', 'id'));
        $this->assertTrue($this->hasForeignKey('exchange_rates', 'from_country_id', 'countries', 'id'));
        $this->assertTrue($this->hasForeignKey('exchange_rates', 'to_country_id', 'countries', 'id'));
        $this->assertDatabaseHas('kycs', ['id' => $kycId, 'reviewed_by' => $adminId]);
        $this->assertDatabaseHas('exchange_rates', [
            'id' => $exchangeRateId,
            'from_country_id' => $countryId,
            'to_country_id' => $countryId,
        ]);
        $this->assertDatabaseHas('migrations', ['migration' => '2026_06_23_135803_create_kycs_table']);
        $this->assertDatabaseHas('migrations', ['migration' => '2026_06_23_232424_create_exchange_rates_table']);
    }

    public function test_orphaned_legacy_references_abort_before_any_constraint_is_added(): void
    {
        $now = now();
        $userId = DB::table('users')->insertGetId([
            'first_name' => 'Synthetic',
            'last_name' => 'Orphan',
            'username' => 'migration_orphan',
            'email' => 'migration-orphan@example.test',
            'phone' => '+2348000000092',
            'password' => 'synthetic-test-hash',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Schema::table('kycs', fn (Blueprint $table) => $table->dropForeign('kycs_reviewed_by_foreign'));
        $kycId = DB::table('kycs')->insertGetId([
            'user_id' => $userId,
            'first_name' => 'Synthetic',
            'last_name' => 'Orphan',
            'reviewed_by' => 999999,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $migration = require base_path('database/migrations/2026_12_12_000001_ensure_deferred_foreign_keys_exist.php');
        try {
            $migration->up();
            $this->fail('The compatibility migration must stop when legacy orphan references exist.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('orphaned', $exception->getMessage());
        }

        $this->assertDatabaseHas('kycs', ['id' => $kycId, 'reviewed_by' => 999999]);
        $this->assertFalse($this->hasForeignKey('kycs', 'reviewed_by', 'admins', 'id'));
    }

    private function hasForeignKey(string $table, string $column, string $referencedTable, string $referencedColumn): bool
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (
                ($foreignKey['columns'] ?? []) === [$column]
                && ($foreignKey['foreign_table'] ?? null) === $referencedTable
                && ($foreignKey['foreign_columns'] ?? []) === [$referencedColumn]
            ) {
                return true;
            }
        }

        return false;
    }
}
