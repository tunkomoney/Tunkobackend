<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransfer;
use App\Services\Admin\TransferManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminTransferManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_management_requires_admin_authentication(): void
    {
        $this->getJson('/api/admin/transfer-management')->assertUnauthorized();
        $this->getJson('/api/admin/transfer-management/export')->assertUnauthorized();
    }

    public function test_customer_rates_endpoint_returns_active_recorded_rates(): void
    {
        $user = User::create(['first_name' => 'Synthetic', 'last_name' => 'Rates',
            'username' => 'rates-test', 'email' => 'rates@example.test', 'phone' => '+2348000000099',
            'country' => 'Syntheticland', 'password' => 'synthetic-password',
            'is_verified' => true, 'is_active' => true]);
        \Laravel\Sanctum\Sanctum::actingAs($user);
        $this->getJson('/api/v1/rates')->assertOk()->assertJsonPath('data', []);
    }

    public function test_operations_are_counted_once_and_currencies_are_separate(): void
    {
        $users = [];
        foreach ([1, 2] as $n) {
            $users[] = User::create([
                'first_name' => 'Synthetic', 'last_name' => "User $n", 'username' => "test$n",
                'email' => "test$n@example.test", 'phone' => "+234800000000$n",
                'country' => 'Syntheticland', 'password' => 'synthetic-password',
                'is_verified' => true, 'is_active' => true,
            ]);
        }
        $wallets = [];
        foreach ($users as $n => $user) {
            $wallets[] = Wallet::create(['user_id' => $user->id, 'wallet_number' => 'TEST-'.$n,
                'balance' => '0.00', 'currency' => 'XOF', 'is_active' => true]);
        }
        WalletTransfer::create(['reference' => 'SYN-W', 'sender_id' => $users[0]->id,
            'recipient_id' => $users[1]->id, 'sender_wallet_id' => $wallets[0]->id,
            'recipient_wallet_id' => $wallets[1]->id, 'amount' => '100.00',
            'fee' => '1.00', 'total' => '101.00', 'currency' => 'XOF', 'status' => 'completed']);
        foreach (['debit', 'credit'] as $direction) {
            DB::table('transactions')->insert(['user_id' => $users[$direction === 'debit' ? 0 : 1]->id,
                'reference' => 'SYN-W', 'type' => 'transfer', 'amount' => 100, 'fee' => 0,
                'total' => 100, 'status' => 'completed',
                'meta' => json_encode(['direction' => $direction, 'currency' => 'XOF']),
                'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('office_transfers')->insert(['reference' => 'SYN-O', 'sender_id' => $users[0]->id,
            'recipient_phone' => '+999000', 'recipient_first_name' => 'Synthetic', 'recipient_last_name' => 'Recipient',
            'amount' => 200, 'fee' => 4, 'total' => 204, 'currency' => 'XAF',
            'fees_included' => true, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $service = app(TransferManagementService::class);
        $all = $service->index([]);
        $this->assertSame(2, $all['pagination']['total']);
        $this->assertCount(2, $all['volumes_by_currency']);
        $this->assertSame(1, $service->index(['kind' => 'wallet', 'search' => 'SYN-W'])['pagination']['total']);
        $office = $service->index(['kind' => 'office'])['data'][0];
        $this->assertSame('pending', $office->collection_status);
        $this->assertNull($office->recipient_amount);
        $this->assertSame(0, $service->index(['sender_currency' => 'USD'])['pagination']['total']);
    }
}
