<?php

namespace Tests\Feature;

use App\Models\Otp;
use App\Models\User;
use App\Services\Otp\OtpDeliveryProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordRecoverySecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_recovery_fails_closed_without_a_provider(): void
    {
        config(['services.otp.enabled' => false]);
        $this->postJson('/api/v1/password/forgot', ['phone' => '+2348000000001'])
            ->assertStatus(503)->assertJsonMissingPath('otp');
        $this->postJson('/api/v1/password/reset', [
            'phone' => '+2348000000001', 'otp' => '123456',
            'password' => 'new-password', 'password_confirmation' => 'new-password',
        ])->assertStatus(503);
        $this->assertDatabaseCount('otps', 0);
    }

    public function test_recovery_uses_a_hashed_single_use_code_and_revokes_sessions(): void
    {
        $user = User::create([
            'first_name' => 'Synthetic', 'last_name' => 'Recovery',
            'username' => 'recovery_test', 'email' => 'recovery@example.test',
            'phone' => '+2348000000001', 'password' => Hash::make('old-password'),
            'is_verified' => true, 'is_active' => true,
        ]);
        $user->createToken('synthetic-session');
        config(['services.otp.enabled' => true]);
        $provider = new class implements OtpDeliveryProvider {
            public ?string $code = null;
            public function isConfigured(): bool { return true; }
            public function send(string $phone, string $code, string $purpose): void
            {
                $this->code = $code;
            }
        };
        $this->app->instance(OtpDeliveryProvider::class, $provider);

        $this->postJson('/api/v1/password/forgot', ['phone' => $user->phone])
            ->assertOk()->assertJsonMissingPath('otp');
        $this->postJson('/api/v1/password/forgot', ['phone' => '+2348000000002'])
            ->assertOk()->assertExactJson(['success' => true, 'message' => 'If an account matches, a recovery code will be sent.']);
        $this->assertNotNull($provider->code);
        $record = Otp::where('user_id', $user->id)->where('type', 'password_reset')->firstOrFail();
        $this->assertNotSame($provider->code, $record->code);
        $payload = ['phone' => $user->phone, 'otp' => $provider->code,
            'password' => 'new-password', 'password_confirmation' => 'new-password'];
        $this->postJson('/api/v1/password/reset', $payload)->assertOk();
        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->postJson('/api/v1/password/reset', $payload)->assertStatus(422);
    }
}
