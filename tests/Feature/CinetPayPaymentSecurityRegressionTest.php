<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\CinetPay\Client\CinetPayClient;
use App\Services\CinetPay\Services\CinetPayPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CinetPayPaymentSecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_initialization_returns_the_server_reference_for_verification(): void
    {
        config(['cinetpay.currency' => 'XOF']);
        [$owner, $wallet] = $this->paymentFixture('initialize');
        $provider = \Mockery::mock(CinetPayClient::class);
        $provider->shouldReceive('initialize')->once()->andReturn([
            'code' => '201', 'data' => ['payment_url' => 'https://checkout.cinetpay.com/payment/synthetic'],
        ]);
        $this->app->instance(CinetPayClient::class, $provider);

        $result = app(CinetPayPaymentService::class)->initialize($owner, 125);
        $this->assertDatabaseHas('wallet_transactions', [
            'reference' => $result['reference'], 'wallet_id' => $wallet->id,
            'user_id' => $owner->id, 'currency' => 'XOF', 'status' => 'pending',
        ]);
    }

    public function test_initialization_rejects_a_different_wallet_currency(): void
    {
        config(['cinetpay.currency' => 'XOF']);
        [$owner, $wallet] = $this->paymentFixture('currency');
        $wallet->update(['currency' => 'NGN']);
        $provider = \Mockery::mock(CinetPayClient::class);
        $provider->shouldNotReceive('initialize');
        $this->app->instance(CinetPayClient::class, $provider);
        $this->expectException(\RuntimeException::class);
        app(CinetPayPaymentService::class)->initialize($owner, 125);
    }

    public function test_provider_verified_payment_is_owned_and_credited_once(): void
    {
        [$owner, $wallet, $payment] = $this->paymentFixture('owner');
        $provider = \Mockery::mock(CinetPayClient::class);
        $provider->shouldReceive('verify')->once()->with($payment->reference)->andReturn($this->accepted($payment));
        $this->app->instance(CinetPayClient::class, $provider);

        $service = app(CinetPayPaymentService::class);
        $first = $service->verifyForUser($owner, $payment->reference);
        $second = $service->verifyForUser($owner, $payment->reference);

        $this->assertSame('success', $first->status);
        $this->assertSame('success', $second->status);
        $this->assertSame('125.00', $wallet->fresh()->balance);
    }

    public function test_cross_account_payment_reference_is_rejected_before_provider_call(): void
    {
        [$owner, , $payment] = $this->paymentFixture('owner2');
        [$attacker] = $this->paymentFixture('attacker');
        $provider = \Mockery::mock(CinetPayClient::class);
        $provider->shouldNotReceive('verify');
        $this->app->instance(CinetPayClient::class, $provider);

        try {
            app(CinetPayPaymentService::class)->verifyForUser($attacker, $payment->reference);
            $this->fail('A different account must not verify this payment reference.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->assertSame('pending', $payment->fresh()->status);
        }
    }

    public function test_mismatched_provider_amount_does_not_credit_wallet(): void
    {
        [$owner, $wallet, $payment] = $this->paymentFixture('mismatch');
        $response = $this->accepted($payment);
        $response['data']['amount'] = '124.99';
        $provider = \Mockery::mock(CinetPayClient::class);
        $provider->shouldReceive('verify')->once()->andReturn($response);
        $this->app->instance(CinetPayClient::class, $provider);

        try {
            app(CinetPayPaymentService::class)->verifyForUser($owner, $payment->reference);
            $this->fail('Provider amount mismatch must block wallet credit.');
        } catch (\RuntimeException) {
            $this->assertSame('0.00', $wallet->fresh()->balance);
            $this->assertSame('pending', $payment->fresh()->status);
        }
    }

    public function test_public_webhook_credits_only_after_server_side_provider_verification(): void
    {
        [, $wallet, $payment] = $this->paymentFixture('webhook');
        $provider = \Mockery::mock(CinetPayClient::class);
        $provider->shouldReceive('verify')->once()->with($payment->reference)->andReturn($this->accepted($payment));
        $this->app->instance(CinetPayClient::class, $provider);

        $this->postJson('/api/v1/webhooks/cinetpay', ['transaction_id' => $payment->reference])
            ->assertOk()->assertJsonPath('success', true);

        $this->assertSame('125.00', $wallet->fresh()->balance);
        $this->assertSame('success', $payment->fresh()->status);
    }

    private function paymentFixture(string $suffix): array
    {
        $user = User::create([
            'first_name' => 'Synthetic', 'last_name' => 'Payment', 'username' => 'cinetpay_'.$suffix,
            'email' => 'cinetpay_'.$suffix.'@example.test', 'phone' => '+234800'.str_pad((string) random_int(1, 99999999), 8, '0', STR_PAD_LEFT),
            'password' => 'synthetic-password', 'is_verified' => true, 'is_active' => true,
        ]);
        $wallet = Wallet::create([
            'user_id' => $user->id, 'wallet_number' => 'CINETPAY-'.$suffix,
            'balance' => '0.00', 'currency' => 'XOF', 'is_active' => true,
        ]);
        $payment = WalletTransaction::create([
            'wallet_id' => $wallet->id, 'user_id' => $user->id, 'reference' => 'SYN-CINET-'.$suffix,
            'type' => 'deposit', 'amount' => '125.00', 'fee' => '0.00', 'total' => '125.00',
            'currency' => strtoupper((string) config('cinetpay.currency', 'XOF')), 'payment_gateway' => 'cinetpay',
            'status' => 'pending', 'description' => 'Synthetic payment fixture',
        ]);
        return [$user, $wallet, $payment];
    }

    private function accepted(WalletTransaction $payment): array
    {
        return [
            'code' => '00',
            'data' => [
                'transaction_id' => $payment->reference,
                'amount' => '125.00',
                'currency' => $payment->currency,
                'status' => 'ACCEPTED',
            ],
        ];
    }
}
