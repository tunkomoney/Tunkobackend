<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Voucher;
use App\Models\Wallet;
use App\Services\Voucher\VoucherPurchaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Database\QueryException;
use Tests\TestCase;
use Throwable;

class VoucherPurchaseRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_stock_voucher_purchase_debits_once_and_marks_the_code_sold(): void
    {
        [$user, $wallet] = $this->customer('voucher_buyer', '500.00');
        $voucher = $this->voucher('VCH-SYNTHETIC-001', '100.00');
        $request = [
            'country_code' => 'NE',
            'type' => 'airtime',
            'amount' => '100.00',
            'pin' => '1234',
            'idempotency_key' => 'synthetic-retry-key-001',
        ];
        $service = app(VoucherPurchaseService::class);

        $purchase = $service->purchase($user, $request);
        $this->assertSame('VCH-SYNTHETIC-001', $purchase['voucher_reference']);
        $this->assertSame('TEST-CODE-001', $purchase['pin']);
        $this->assertSame('sold', $voucher->fresh()->status);
        $this->assertSame($user->id, $voucher->fresh()->user_id);
        $this->assertSame('400.00', $wallet->fresh()->balance);
        $this->assertDatabaseHas('transactions', [
            'reference' => $purchase['reference'],
            'user_id' => $user->id,
            'type' => 'voucher',
            'amount' => '100.00',
            'total' => '100.00',
            'status' => 'completed',
        ]);

        $retried = $service->purchase($user->fresh(), $request);
        $this->assertSame($purchase['reference'], $retried['reference']);
        $this->assertSame($purchase['pin'], $retried['pin']);

        try {
            $service->purchase($user->fresh(), [...$request, 'idempotency_key' => 'new-synthetic-key']);
            $this->fail('Sold voucher inventory must not be sold a second time.');
        } catch (Throwable $exception) {
            $this->assertStringContainsString('unavailable', $exception->getMessage());
        }

        $this->assertSame('400.00', $wallet->fresh()->balance);
        $this->assertSame(1, DB::table('transactions')->where('type', 'voucher')->count());
    }

    public function test_failed_inventory_purchase_leaves_wallet_and_voucher_unchanged(): void
    {
        [$user, $wallet] = $this->customer('voucher_low_balance', '50.00');
        $voucher = $this->voucher('VCH-SYNTHETIC-002', '100.00');

        try {
            app(VoucherPurchaseService::class)->purchase($user, [
                'country_code' => 'NE',
                'type' => 'airtime',
                'amount' => '100.00',
                'pin' => '1234',
                'idempotency_key' => 'synthetic-retry-key-002',
            ]);
            $this->fail('A voucher purchase must reject insufficient wallet funds.');
        } catch (Throwable $exception) {
            $this->assertStringContainsString('Insufficient', $exception->getMessage());
        }

        $this->assertSame('50.00', $wallet->fresh()->balance);
        $this->assertSame('available', $voucher->fresh()->status);
        $this->assertSame(0, DB::table('transactions')->where('type', 'voucher')->count());
    }

    public function test_unique_idempotency_index_rejects_a_second_concurrent_key_claim(): void
    {
        [$user] = $this->customer('voucher_unique_key', '500.00');
        $first = $this->voucher('VCH-SYNTHETIC-UNIQUE-001', '100.00');
        $first->update([
            'status' => 'sold',
            'user_id' => $user->id,
            'purchase_reference' => 'VCH-UNIQUE-PURCHASE-001',
            'idempotency_key' => 'synthetic-concurrent-key',
            'request_hash' => hash('sha256', 'synthetic-request'),
            'sold_at' => now(),
        ]);
        $second = $this->voucher('VCH-SYNTHETIC-UNIQUE-002', '100.00');

        try {
            DB::transaction(function () use ($second, $user): void {
                $second->update([
                    'status' => 'sold',
                    'user_id' => $user->id,
                    'purchase_reference' => 'VCH-UNIQUE-PURCHASE-002',
                    'idempotency_key' => 'synthetic-concurrent-key',
                    'request_hash' => hash('sha256', 'synthetic-request'),
                    'sold_at' => now(),
                ]);
            });
            $this->fail('The unique key must reject a second stock claim for the same customer request.');
        } catch (QueryException) {
            $this->assertSame('available', $second->fresh()->status);
            $this->assertSame('500.00', $user->wallet->fresh()->balance);
            $this->assertSame(0, DB::table('transactions')->where('type', 'voucher')->count());
        }
    }

    private function customer(string $prefix, string $balance): array
    {
        $user = User::create([
            'first_name' => 'Synthetic',
            'last_name' => 'Voucher Buyer',
            'username' => $prefix,
            'email' => $prefix.'@example.test',
            'phone' => '+2348000099991',
            'password' => 'synthetic-test-password',
            'transaction_pin' => Hash::make('1234'),
            'is_verified' => true,
            'is_active' => true,
        ]);
        $wallet = Wallet::create([
            'user_id' => $user->id,
            'wallet_number' => 'SYNTHETIC-'.$prefix,
            'balance' => $balance,
            'currency' => 'XOF',
            'is_active' => true,
        ]);

        return [$user->fresh(), $wallet];
    }

    private function voucher(string $reference, string $amount): Voucher
    {
        return Voucher::create([
            'reference' => $reference,
            'type' => 'airtime',
            'country_code' => 'NE',
            'network_id' => null,
            'network_name' => 'Synthetic Test Network',
            'product_name' => 'Synthetic Test Voucher',
            'amount' => $amount,
            'currency' => 'XOF',
            'pin' => 'TEST-CODE-001',
            'status' => 'available',
            'provider' => 'synthetic_fixture',
            'provider_reference' => 'synthetic-provider-reference',
        ]);
    }
}
