<?php

namespace Tests\Feature;

use App\Models\Otp;
use App\Models\User;
use App\Services\Otp\OtpDeliveryProvider;
use App\Services\Otp\OtpSecurityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PhoneVerificationPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function registration(): array
    {
        return ['first_name' => 'Synthetic', 'last_name' => 'Customer',
            'username' => 'policy_customer', 'email' => 'policy@example.test',
            'phone' => '+2348031234567', 'country' => 'Nigeria',
            'password' => 'synthetic-password', 'password_confirmation' => 'synthetic-password'];
    }

    public function test_registration_and_login_do_not_require_sms_delivery(): void
    {
        config(['phone_verification.required' => false, 'phone_verification.registration_sms_otp_enabled' => false, 'services.otp.enabled' => false]);
        $provider = $this->mock(OtpDeliveryProvider::class);
        $provider->shouldNotReceive('send');
        $response = $this->postJson('/api/v1/register', $this->registration());
        $response->assertCreated()->assertJsonPath('phone_verification.status', 'automatically_accepted')
            ->assertJsonPath('phone_verification.sms_verified', false)->assertJsonPath('otp_sent', false);
        $user = User::where('email', 'policy@example.test')->firstOrFail();
        $this->assertTrue($user->is_active);
        $this->assertFalse($user->is_verified);
        $this->assertNotNull($user->phone_accepted_at);
        $this->assertNull($user->phone_sms_verified_at);
        $this->assertNotNull($user->wallet);
        $this->assertSame(0, Otp::count());
        $this->postJson('/api/v1/login', ['login' => $user->phone, 'password' => 'synthetic-password'])
            ->assertOk()->assertJsonPath('phone_verification.required', false);
        $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/dashboard')->assertOk();
    }

    public function test_invalid_and_duplicate_phone_numbers_are_rejected(): void
    {
        $this->postJson('/api/v1/register', $this->registration())->assertCreated();
        $duplicate = array_merge($this->registration(), ['username' => 'other', 'email' => 'other@example.test']);
        $this->postJson('/api/v1/register', $duplicate)->assertUnprocessable()->assertJsonValidationErrors('phone');
        $duplicate['phone'] = '123';
        $this->postJson('/api/v1/register', $duplicate)->assertUnprocessable()->assertJsonValidationErrors('phone');
    }

    public function test_existing_customer_is_not_blocked_when_policy_is_disabled(): void
    {
        config(['phone_verification.required' => false]);
        $this->postJson('/api/v1/register', $this->registration())->assertCreated();
        $user = User::where('email', 'policy@example.test')->firstOrFail();
        $user->forceFill(['phone_accepted_at' => null])->save();
        $this->postJson('/api/v1/login', ['login' => $user->phone, 'password' => 'synthetic-password'])
            ->assertOk()->assertJsonPath('phone_verification.status', 'pending');
        $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/dashboard')->assertOk();
    }

    public function test_reenabled_policy_requires_real_otp_and_preserves_kyc(): void
    {
        config(['phone_verification.required' => true, 'phone_verification.registration_sms_otp_enabled' => false]);
        $this->postJson('/api/v1/register', $this->registration())->assertCreated()
            ->assertJsonPath('phone_verification.status', 'required');
        $user = User::where('email', 'policy@example.test')->firstOrFail();
        $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/dashboard')->assertForbidden();
        $user->forceFill(['is_verified' => true])->save();
        $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/dashboard')->assertForbidden();
        Otp::create(['user_id' => $user->id, 'phone' => $user->phone, 'email' => $user->email,
            'code' => Hash::make('235713'), 'type' => 'verification', 'expires_at' => now()->addMinutes(10),
            'is_used' => false, 'attempts' => 0, 'sent_at' => now()]);
        $this->assertSame('invalid', app(OtpSecurityService::class)->verify($user, '111111', 'verification')->status);
        $this->assertNull($user->fresh()->phone_sms_verified_at);
        $this->assertSame('verified', app(OtpSecurityService::class)->verify($user, '235713', 'verification')->status);
        $this->actingAs($user->fresh(), 'sanctum')->getJson('/api/v1/dashboard')->assertOk();
        $this->assertNotNull($user->fresh()->phone_sms_verified_at);
        $this->assertTrue($user->fresh()->is_verified);
    }

    public function test_phone_change_clears_current_phone_provenance(): void
    {
        $this->postJson('/api/v1/register', $this->registration())->assertCreated();
        $user = User::where('email', 'policy@example.test')->firstOrFail();
        $user->forceFill(['phone_sms_verified_at' => now()])->save();
        $user->update(['phone' => '+2348091234567']);
        $this->assertNull($user->fresh()->phone_sms_verified_at);
        $this->assertNull($user->fresh()->phone_accepted_at);
    }
}
