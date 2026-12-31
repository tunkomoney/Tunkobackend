<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Country;
use App\Models\User;
use App\Models\Wallet;
use App\Services\ApprovedExchangeRate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ExchangeRateManagementTest extends TestCase
{
    use RefreshDatabase;

    private function country(string $name, string $iso, string $currency): Country
    {
        return Country::create(['name' => $name, 'iso2' => $iso, 'iso3' => $iso.'X',
            'currency' => $currency, 'currency_name' => $currency, 'phone_code' => '+999',
            'is_active' => true]);
    }

    private function admin(): Admin
    {
        $admin = Admin::create(['name' => 'Synthetic Admin', 'email' => 'admin@example.test',
            'password' => 'synthetic-password', 'status' => true]);
        foreach (['view', 'create', 'update'] as $action) {
            $permission = Permission::findOrCreate($action.' exchange rates', 'admin');
            $admin->givePermissionTo($permission);
        }
        return $admin;
    }

    public function test_management_audits_changes_and_only_active_rates_can_quote(): void
    {
        $from = $this->country('Synthetic A', 'AA', 'XOF');
        $to = $this->country('Synthetic B', 'BB', 'USD');
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $payload = ['from_country_id' => $from->id, 'to_country_id' => $to->id,
            'from_currency' => 'XOF', 'to_currency' => 'USD', 'buy_rate' => '0.001500',
            'sell_rate' => '0.001600', 'fee' => '0', 'minimum_amount' => '0',
            'maximum_amount' => '100000', 'is_active' => false];
        $id = $this->postJson('/api/admin/exchange-rates', $payload)->assertCreated()->json('data.id');
        $this->getJson('/api/v1/public/rates')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson("/api/admin/exchange-rates/$id", array_merge($payload, ['is_active' => true]))->assertOk();
        $this->getJson('/api/v1/public/rates')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sell_rate', '0.001600')->assertJsonMissingPath('data.0.buy_rate');
        $this->getJson("/api/admin/exchange-rates/$id/history")->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame(2, DB::table('audit_logs')->where('module', 'exchange_rates')->count());
        $user = User::create(['first_name' => 'Synthetic', 'last_name' => 'Sender', 'username' => 'rate-sender',
            'email' => 'sender@example.test', 'phone' => '+2348000000111', 'country' => $from->name,
            'password' => 'synthetic-password', 'is_verified' => true, 'is_active' => true]);
        Wallet::create(['user_id' => $user->id, 'wallet_number' => 'SYN-RATE', 'balance' => '1000',
            'currency' => 'XOF', 'is_active' => true]);
        $resolver = app(ApprovedExchangeRate::class);
        $this->assertSame('0.001600', $resolver->forDestination($user->fresh(), $to, '1000'));
        $this->assertSame('1.60', $resolver->convert('1000', '0.001600', 'USD'));
        $this->assertSame('1', $resolver->forDestination($user->fresh(), $from, '1000'));
        $this->deleteJson("/api/admin/exchange-rates/$id")->assertOk();
        $this->expectException(ValidationException::class);
        $resolver->forDestination($user->fresh(), $to, '1000');
    }

    public function test_rate_management_rejects_unauthenticated_requests(): void
    {
        $this->getJson('/api/admin/exchange-rates')->assertUnauthorized();
        $this->postJson('/api/admin/exchange-rates', [])->assertUnauthorized();
    }

    public function test_airtime_quote_uses_the_wallet_currency(): void
    {
        $user = User::create(['first_name' => 'Synthetic', 'last_name' => 'Sender', 'username' => 'airtime-currency',
            'email' => 'airtime@example.test', 'phone' => '+2348000000222', 'country' => 'Synthetic',
            'password' => 'synthetic-password', 'is_verified' => true, 'is_active' => true]);
        Wallet::create(['user_id' => $user->id, 'wallet_number' => 'SYN-AIR', 'balance' => '1000',
            'currency' => 'XOF', 'is_active' => true]);
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/airtime/quote', ['amount' => 100])->assertOk()
            ->assertJsonPath('data.currency', 'XOF');
    }
}
