<?php

namespace Tests\Feature;

use App\Models\Kyc;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class KycDocumentAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_read_only_their_own_private_kyc_document(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('kyc/documents/synthetic-a.png', 'synthetic-a');
        Storage::disk('local')->put('kyc/documents/synthetic-b.png', 'synthetic-b');
        [$owner, $kyc] = $this->kyc('owner', 'kyc/documents/synthetic-a.png');
        [$other] = $this->kyc('other', 'kyc/documents/synthetic-b.png');

        $this->assertSame('synthetic-a', $this->actingAs($owner, 'sanctum')->get('/api/v1/kyc/document/front')->assertOk()->streamedContent());
        $this->assertSame('synthetic-b', $this->actingAs($other, 'sanctum')->get('/api/v1/kyc/document/front')->assertOk()->streamedContent());
        $this->assertDatabaseHas('kycs', ['id' => $kyc->id, 'id_front' => 'kyc/documents/synthetic-a.png']);
    }

    private function kyc(string $suffix, string $path): array
    {
        $user = User::create([
            'first_name' => 'Synthetic', 'last_name' => 'KYC', 'username' => 'kyc_'.$suffix,
            'email' => 'kyc_'.$suffix.'@example.test', 'phone' => '+234800'.str_pad((string) random_int(1, 99999999), 8, '0', STR_PAD_LEFT),
            'password' => 'synthetic-password', 'is_verified' => true, 'is_active' => true,
        ]);
        $kyc = Kyc::create([
            'user_id' => $user->id, 'first_name' => 'Synthetic', 'last_name' => 'KYC',
            'id_front' => $path, 'status' => 'pending', 'is_verified' => false,
        ]);
        return [$user, $kyc];
    }
}
