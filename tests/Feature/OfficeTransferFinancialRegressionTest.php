<?php

namespace Tests\Feature;

use App\Models\OfficeStaff;
use App\Models\OfficeTransfer;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Office\OfficeTransferService as OfficeStaffTransferService;
use App\Services\OfficeTransferService;
use App\Services\PlatformFeeLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
use Throwable;

class OfficeTransferFinancialRegressionTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    public function test_office_transfer_charges_two_percent_and_is_idempotent_and_office_scoped(): void
    {
        [$sender, $wallet] = $this->party('office_sender', '5000.00');
        [$countryId, $officeId, $otherOfficeId] = $this->destinationFixtures();
        $data = [
            'destination_office_id' => $officeId,
            'recipient_phone' => '+2348000001234',
            'recipient_first_name' => 'Synthetic',
            'recipient_last_name' => 'Recipient',
            'amount' => '1000.00',
            'currency' => 'NGN',
            'fees_included' => true,
            'fee' => '999999.00',
            'pin' => '1234',
            'idempotency_key' => '550e8400-e29b-41d4-a716-446655440001',
        ];
        $service = app(OfficeTransferService::class);
        $quote = $service->quote($sender, $data);
        $first = $service->send($sender, $data);
        $replay = $service->send($sender->fresh(), $data);

        $this->assertSame('20.00', $quote['fee']);
        $this->assertSame('1020.00', $quote['total']);
        $this->assertTrue($quote['fees_included']);
        $this->assertSame('20.00', $first['fee']);
        $this->assertSame('1020.00', $first['total']);
        \Laravel\Sanctum\Sanctum::actingAs($sender);
        $this->getJson('/api/v1/transfer-attempts/office/550e8400-e29b-41d4-a716-446655440001')
            ->assertOk()
            ->assertJsonPath('data.reference', $first['reference'])
            ->assertJsonPath('data.status', 'pending');
        $this->assertTrue($replay['idempotent_replay']);
        $this->assertSame($first['reference'], $replay['reference']);
        $this->assertSame('3980.00', $wallet->fresh()->balance);
        $this->assertSame(1, OfficeTransfer::query()->count());
        $this->assertDatabaseHas('office_transfers', [
            'reference' => $first['reference'],
            'destination_country_id' => $countryId,
            'destination_office_id' => $officeId,
            'amount' => '1000.00',
            'fee' => '20.00',
            'total' => '1020.00',
            'status' => 'pending',
        ]);

        $revenue = DB::table('platform_revenue_accounts')
            ->join('admin_wallets', 'admin_wallets.id', '=', 'platform_revenue_accounts.admin_wallet_id')
            ->where('platform_revenue_accounts.currency', 'NGN')
            ->first();
        $this->assertNotNull($revenue);
        $this->assertSame('20.00', $revenue->balance);
        $entries = DB::table('financial_journals')
            ->join('financial_journal_entries', 'financial_journal_entries.journal_id', '=', 'financial_journals.id')
            ->where('financial_journals.reference', $first['reference'])
            ->get(['financial_journal_entries.side', 'financial_journal_entries.amount']);
        $this->assertCount(3, $entries);
        $debits = $entries->where('side', 'debit')->sum(fn ($entry) => (int) round((float) $entry->amount * 100));
        $credits = $entries->where('side', 'credit')->sum(fn ($entry) => (int) round((float) $entry->amount * 100));
        $this->assertSame($debits, $credits);

        try {
            $service->send($sender->fresh(), array_merge($data, ['fees_included' => false]));
            $this->fail('The fee option must be part of the idempotent request fingerprint.');
        } catch (Throwable $exception) {
            $this->assertStringContainsString('different transfer', $exception->getMessage());
        }

        $staff = $this->staff($officeId, 'destination_agent');
        $otherStaff = $this->staff($otherOfficeId, 'other_agent');
        $transfer = OfficeTransfer::query()->where('reference', $first['reference'])->firstOrFail();
        $officeService = app(OfficeStaffTransferService::class);
        $processing = $officeService->updateStatus($staff, $transfer, 'processing');
        $completed = $officeService->updateStatus($staff, $processing, 'completed');
        $this->assertSame('completed', $completed->status);
        $this->assertSame($staff->id, $completed->processed_by_staff_id);

        try {
            $officeService->show($otherStaff, $completed);
            $this->fail('A staff member from another office must not access this transfer.');
        } catch (Throwable $exception) {
            $this->assertStringContainsString('does not belong', $exception->getMessage());
        }
    }

    public function test_insufficient_office_transfer_funds_include_the_fee(): void
    {
        [$sender, $wallet] = $this->party('office_small', '1019.99');
        [, $officeId] = $this->destinationFixtures();

        try {
            app(OfficeTransferService::class)->send($sender, [
                'destination_office_id' => $officeId,
                'recipient_phone' => '+2348000005678',
                'recipient_first_name' => 'Synthetic',
                'recipient_last_name' => 'Recipient',
                'amount' => '1000.00',
                'currency' => 'NGN',
                'fees_included' => true,
                'pin' => '1234',
            ]);
            $this->fail('Balance below principal plus fee must be rejected.');
        } catch (Throwable $exception) {
            $this->assertStringContainsString('Insufficient', $exception->getMessage());
        }

        $this->assertSame('1019.99', $wallet->fresh()->balance);
        $this->assertSame(0, OfficeTransfer::query()->count());
        $this->assertSame(0, DB::table('financial_journals')->count());
    }

    public function test_office_transfer_wallet_and_fee_ledger_roll_back_together_on_ledger_failure(): void
    {
        [$sender, $wallet] = $this->party('office_rollback', '2000.00');
        [, $officeId] = $this->destinationFixtures();
        $this->inactiveRevenueAccount('NGN');

        try {
            app(OfficeTransferService::class)->send($sender, [
                'destination_office_id' => $officeId,
                'recipient_phone' => '+2348000009012',
                'recipient_first_name' => 'Synthetic',
                'recipient_last_name' => 'Recipient',
                'amount' => '1000.00',
                'currency' => 'NGN',
                'fees_included' => true,
                'pin' => '1234',
            ]);
            $this->fail('The injected ledger failure must abort the office transfer.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('inactive', $exception->getMessage());
        }

        $this->assertSame('2000.00', $wallet->fresh()->balance);
        $this->assertSame(0, OfficeTransfer::query()->count());
        $this->assertSame(0, DB::table('financial_journals')->count());
        $this->assertSame('0.00', DB::table('admin_wallets')->value('balance'));
        $this->assertSame(0, DB::table('transactions')->count());
    }

    public function test_fee_switch_off_charges_principal_only_and_does_not_post_fee_revenue(): void
    {
        [$sender, $wallet] = $this->party('office_fee_off', '1000.00');
        [, $officeId] = $this->destinationFixtures();
        $data = [
            'destination_office_id' => $officeId,
            'recipient_phone' => '+2348000003456',
            'recipient_first_name' => 'Synthetic',
            'recipient_last_name' => 'Recipient',
            'amount' => '1000.00',
            'currency' => 'NGN',
            'fees_included' => false,
            'fee' => '999999.00',
            'pin' => '1234',
        ];
        $service = app(OfficeTransferService::class);
        $quote = $service->quote($sender, $data);
        $transfer = $service->send($sender, $data);

        $this->assertFalse($quote['fees_included']);
        $this->assertSame('0.00', $quote['fee']);
        $this->assertSame('1000.00', $quote['total']);
        $this->assertSame('0.00', $transfer['fee']);
        $this->assertSame('1000.00', $transfer['total']);
        $this->assertSame('0.00', $wallet->fresh()->balance);
        $this->assertDatabaseHas('office_transfers', [
            'reference' => $transfer['reference'],
            'fees_included' => false,
            'amount' => '1000.00',
            'fee' => '0.00',
            'total' => '1000.00',
        ]);
        $this->assertSame(0, DB::table('platform_revenue_accounts')->count());
        $this->assertSame(0, DB::table('financial_journals')->count());
    }

    public function test_destinations_include_inactive_locations_for_discovery(): void
    {
        [$countryId, $officeId, $otherOfficeId] = $this->destinationFixtures();
        DB::table('offices')->where('id', $otherOfficeId)->update(['is_active' => false]);
        $service = app(OfficeTransferService::class);
        $destinations = $service->destinations();
        $this->assertCount(1, $destinations);
        $this->assertSame($countryId, $destinations[0]['country_id']);
        $this->assertEqualsCanonicalizing([$officeId, $otherOfficeId], array_column($destinations[0]['offices'], 'id'));
        $this->assertEqualsCanonicalizing(['North City', 'South City'], $destinations[0]['cities']);
        DB::table('countries')->where('id', $countryId)->update(['is_active' => false]);
        $this->assertFalse($service->destinations()[0]['is_active']);
    }

    public function test_selected_office_must_match_country_and_city_and_receipt_is_owned(): void
    {
        [$sender] = $this->party('office_selected', '5000.00');
        [$other] = $this->party('office_other', '5000.00');
        [$countryId, $officeId] = $this->destinationFixtures();
        $service = app(OfficeTransferService::class);
        $data = [
            'destination_office_id' => $officeId,
            'destination_country_id' => $countryId,
            'destination_city' => 'South City',
            'recipient_phone' => '+2348000001234',
            'recipient_first_name' => 'Synthetic',
            'recipient_last_name' => 'Recipient',
            'amount' => '1000.00', 'currency' => 'NGN',
            'fees_included' => true, 'pin' => '1234',
        ];
        try {
            $service->quote($sender, $data);
            $this->fail('A mismatched office city must be rejected.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('does not match', $e->getMessage());
        }
        $data['destination_city'] = 'North City';
        $transfer = $service->send($sender, $data);
        $receipt = $service->receipt($transfer['reference'], $sender);
        $this->assertNotEmpty($receipt['transaction_id']);
        $this->assertSame('office_transfer', $receipt['receipt_type']);
        $this->assertSame('debit', $receipt['direction']);
        $this->assertEquals($transfer['fee'], $receipt['fee']);
        $this->assertEquals($transfer['total'], $receipt['total']);
        try {
            $service->receipt($transfer['reference'], $other);
            $this->fail('Another customer must not access the receipt.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('not found', $e->getMessage());
        }
    }

    public function test_existing_exchange_rate_table_is_preserved_by_historical_migration(): void
    {
        $before = DB::table('exchange_rates')->count();
        $migration = require database_path('migrations/2026_06_23_232424_create_exchange_rates_table.php');
        $migration->up();
        $this->assertSame($before, DB::table('exchange_rates')->count());
    }

    private function party(string $prefix, string $balance): array
    {
        $suffix = (string) ++$this->sequence;
        $user = User::create([
            'first_name' => 'Synthetic',
            'last_name' => 'Office Sender',
            'username' => $prefix.'_'.$suffix,
            'email' => $prefix.'_'.$suffix.'@example.test',
            'phone' => '+234800001'.str_pad($suffix, 4, '0', STR_PAD_LEFT),
            'country' => 'Syntheticland',
            'password' => 'synthetic-test-password',
            'transaction_pin' => Hash::make('1234'),
            'is_verified' => true,
            'is_active' => true,
        ]);
        $wallet = Wallet::create([
            'user_id' => $user->id,
            'wallet_number' => 'SYNTHETIC-'.$prefix.'-'.$suffix,
            'balance' => $balance,
            'currency' => 'NGN',
            'is_active' => true,
        ]);

        return [$user->fresh(), $wallet];
    }

    public function test_unconfigured_cross_currency_office_cannot_quote_or_debit(): void
    {
        [$sender, $wallet] = $this->party('currency_guard', '5000.00');
        [$countryId, $officeId] = $this->destinationFixtures();
        DB::table('countries')->where('id', $countryId)->update(['currency' => 'XAF']);
        DB::table('offices')->where('id', $officeId)->update(['currency' => 'XAF']);
        $data = [
            'destination_office_id' => $officeId,
            'recipient_phone' => '+2348000001234',
            'recipient_first_name' => 'Synthetic',
            'recipient_last_name' => 'Recipient',
            'amount' => '1000.00', 'currency' => 'NGN',
            'fees_included' => true, 'pin' => '1234',
        ];
        $service = app(OfficeTransferService::class);
        foreach (['quote', 'send'] as $operation) {
            try {
                $service->{$operation}($sender->fresh(), $data);
                $this->fail('An unconfigured currency route must be rejected.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertArrayHasKey('exchange_rate', $exception->errors());
            }
        }
        $this->assertSame('5000.00', $wallet->fresh()->balance);
        $this->assertDatabaseCount('office_transfers', 0);
    }

    public function test_discovery_includes_unavailable_offices_without_enabling_transfers(): void
    {
        [$countryId, $officeId] = $this->destinationFixtures();
        DB::table('offices')->where('id', $officeId)->update(['is_active' => false]);
        $destinations = collect(app(OfficeTransferService::class)->destinations());
        $country = $destinations->firstWhere('country_id', $countryId);
        $this->assertNotNull($country);
        $office = collect($country['offices'])->firstWhere('id', $officeId);
        $this->assertFalse($office['available']);
        $this->assertNull($office['address']);
        DB::table('countries')->where('id', $countryId)->update(['is_active' => false]);
        $country = collect(app(OfficeTransferService::class)->destinations())->firstWhere('country_id', $countryId);
        $this->assertFalse($country['is_active']);
        $this->assertNotContains(true, array_column($country['offices'], 'available'));
    }

    private function destinationFixtures(): array
    {
        $now = now();
        $countryId = DB::table('countries')->insertGetId([
            'name' => 'Syntheticland',
            'iso2' => 'ZZ',
            'iso3' => 'ZZZ',
            'currency' => 'NGN',
            'currency_name' => 'Synthetic Naira',
            'phone_code' => '+999',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $officeId = $this->office($now, 'Synthetic North Office', 'synthetic-north', $countryId, 'North City');
        $otherOfficeId = $this->office($now, 'Synthetic South Office', 'synthetic-south', $countryId, 'South City');

        return [$countryId, $officeId, $otherOfficeId];
    }

    private function office($now, string $name, string $slug, int $countryId, string $city): int
    {
        return (int) DB::table('offices')->insertGetId([
            'name' => $name,
            'slug' => $slug,
            'country' => 'ZZ',
            'city' => $city,
            'address' => 'Synthetic test address',
            'currency' => 'NGN',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function staff(int $officeId, string $prefix): OfficeStaff
    {
        $suffix = (string) ++$this->sequence;

        return OfficeStaff::create([
            'office_id' => $officeId,
            'name' => 'Synthetic Agent',
            'email' => $prefix.'_'.$suffix.'@example.test',
            'password' => 'synthetic-test-password',
            'role' => 'agent',
            'is_active' => true,
        ]);
    }

    private function inactiveRevenueAccount(string $currency): void
    {
        $now = now();
        $walletId = DB::table('admin_wallets')->insertGetId([
            'wallet_name' => 'Synthetic inactive revenue',
            'wallet_number' => 'SYNTHETIC-REVENUE-'.$currency,
            'currency' => $currency,
            'account_type' => 'platform_revenue',
            'balance' => '0.00',
            'status' => 'inactive',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('platform_revenue_accounts')->insert([
            'currency' => $currency,
            'admin_wallet_id' => $walletId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
