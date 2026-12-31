<?php

namespace Tests\Feature;

use App\Models\Otp;
use App\Models\User;
use App\Services\Otp\OtpDeliveryProvider;
use App\Services\Otp\OtpSecurityService;
use App\Services\AuthService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OtpPinSecurityRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_customer_can_reset_own_pin_with_verified_pin_reset_otp(): void
    {
        $user = $this->user('otp_owner');
        $code = '235711';
        $this->otp($user, $code, 'pin_reset');

        $service = app(OtpSecurityService::class);
        $verified = $service->verify($user, $code, 'pin_reset');
        $this->assertSame('verified', $verified->status);
        $reset = $service->resetPin($user, $user->phone, $code, '2468');

        $this->assertSame('verified', $reset->status);
        $this->assertTrue(Hash::check('2468', $user->fresh()->transaction_pin));
        $this->assertTrue(Otp::first()->is_used);
    }

    public function test_reset_rejects_another_accounts_phone_and_otp(): void
    {
        $owner = $this->user('otp_real_owner');
        $attacker = $this->user('otp_attacker');
        $this->otp($owner, '235712', 'pin_reset', true);

        $result = app(OtpSecurityService::class)->resetPin($attacker, $owner->phone, '235712', '2468');

        $this->assertSame('invalid', $result->status);
        $this->assertNull($attacker->fresh()->transaction_pin);
        $this->assertSame('verified', app(OtpSecurityService::class)->verify($owner, '235712', 'pin_reset')->status);
    }

    public function test_otp_expiry_attempt_limit_and_single_use_are_enforced(): void
    {
        $user = $this->user('otp_lifecycle');
        $expired = $this->otp($user, '235713', 'verification', false, now()->subMinute());
        $this->assertSame('expired', app(OtpSecurityService::class)->verify($user, '235713', 'verification')->status);
        $this->assertTrue($expired->fresh()->is_used);

        $limited = $this->otp($user, '235714', 'verification');
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->assertSame('invalid', app(OtpSecurityService::class)->verify($user, '111111', 'verification')->status);
        }
        $this->assertSame('verified', app(OtpSecurityService::class)->verify($user, '235714', 'verification')->status);
        $this->assertTrue($limited->fresh()->is_used);
        $this->assertSame('invalid', app(OtpSecurityService::class)->verify($user, '235714', 'verification')->status);
        $this->assertNotNull($user->fresh()->phone_sms_verified_at);
        $this->assertFalse($user->fresh()->is_verified);

        $blockedUser = $this->user('otp_attempt_limit');
        $blocked = $this->otp($blockedUser, '235715', 'verification');
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->assertSame('invalid', app(OtpSecurityService::class)->verify($blockedUser, '111112', 'verification')->status);
        }
        $this->assertTrue($blocked->fresh()->is_used);
        $this->assertSame('invalid', app(OtpSecurityService::class)->verify($blockedUser, '235715', 'verification')->status);
    }

    public function test_otp_send_fails_closed_without_delivery_provider(): void
    {
        $user = $this->user('otp_no_provider');
        config(['services.otp.enabled' => true]);
        $this->app->bind(OtpDeliveryProvider::class, fn () => new class implements OtpDeliveryProvider {
            public function isConfigured(): bool { return false; }
            public function send(string $phone, string $code, string $purpose): void { throw new \RuntimeException(); }
        });

        try {
            app(OtpSecurityService::class)->send($user, 'verification');
            $this->fail('Unconfigured OTP delivery must not report success.');
        } catch (\App\Services\Otp\OtpDeliveryUnavailableException) {
            $this->assertDatabaseCount('otps', 0);
        }
    }

    public function test_otp_delivery_is_hashed_rate_limited_and_resend_cooled_down(): void
    {
        $user = $this->user('otp_fake_provider');
        config(['services.otp.enabled' => true]);
        \Illuminate\Support\Facades\RateLimiter::clear('otp:send:'.$user->id.':verification');
        $provider = new class implements OtpDeliveryProvider {
            public int $sent = 0;
            public ?string $code = null;
            public function isConfigured(): bool { return true; }
            public function send(string $phone, string $code, string $purpose): void { $this->sent++; $this->code = $code; }
        };
        $this->app->instance(OtpDeliveryProvider::class, $provider);

        $this->assertSame(0, app(OtpSecurityService::class)->send($user, 'verification'));
        $otp = Otp::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertNotSame($provider->code, $otp->code);
        $this->assertTrue(Hash::check((string) $provider->code, $otp->code));
        $this->assertGreaterThan(0, app(OtpSecurityService::class)->send($user, 'verification'));
        $this->assertSame(1, $provider->sent);
        $this->assertSame(1, Otp::query()->where('user_id', $user->id)->count());
    }

    public function test_otp_delivery_failure_never_returns_success(): void
    {
        $user = $this->user('otp_delivery_failure');
        config(['services.otp.enabled' => true]);
        $this->app->instance(OtpDeliveryProvider::class, new class implements OtpDeliveryProvider {
            public function isConfigured(): bool { return true; }
            public function send(string $phone, string $code, string $purpose): void { throw new \RuntimeException('synthetic provider failure'); }
        });

        try {
            app(OtpSecurityService::class)->send($user, 'verification');
            $this->fail('Failed delivery must not be reported as sent.');
        } catch (\App\Services\Otp\OtpDeliveryUnavailableException) {
            $this->assertTrue(Otp::query()->where('user_id', $user->id)->firstOrFail()->is_used);
        }
    }

    public function test_registration_does_not_mark_phone_verified_and_financial_action_is_gated(): void
    {
        config(['phone_verification.required' => true]);
        $registration = app(AuthService::class)->register([
            'first_name' => 'New', 'last_name' => 'Customer', 'username' => 'new_otp_customer',
            'email' => 'new_otp_customer@example.test', 'phone' => '+2348031234567',
            'country' => 'Nigeria', 'password' => 'synthetic-password',
        ]);
        $this->assertFalse($registration['user']->fresh()->is_verified);

        $response = $this->actingAs($registration['user'], 'sanctum')
            ->postJson('/api/v1/wallet-transfer/send', []);
        $response->assertForbidden()->assertJsonPath('code', 'phone_verification_required');
    }

    public function test_profile_cannot_change_phone_without_verification_flow(): void
    {
        $user = $this->user('phone_change');
        $response = $this->actingAs($user, 'sanctum')->putJson('/api/v1/profile', [
            'first_name' => $user->first_name, 'last_name' => $user->last_name,
            'email' => $user->email, 'phone' => '+2348000000000',
        ]);
        $response->assertUnprocessable()->assertJsonPath('code', 'phone_change_verification_required');
        $this->assertSame($user->phone, $user->fresh()->phone);
        $this->assertFalse($user->fresh()->is_verified);
    }

    private function user(string $suffix): User
    {
        return User::create([
            'first_name' => 'Synthetic', 'last_name' => 'Test', 'username' => $suffix,
            'email' => $suffix.'@example.test', 'phone' => '+23480000'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
            'password' => 'synthetic-password', 'transaction_pin' => null,
            'is_verified' => false, 'is_active' => true,
        ]);
    }

    private function otp(User $user, string $code, string $purpose, bool $verified = false, $expiry = null): Otp
    {
        return Otp::create([
            'user_id' => $user->id, 'phone' => $user->phone, 'email' => $user->email,
            'code' => Hash::make($code), 'type' => $purpose, 'expires_at' => $expiry ?? now()->addMinutes(10),
            'is_used' => false, 'attempts' => 0, 'sent_at' => now(), 'verified_at' => $verified ? now() : null,
        ]);
    }
}
