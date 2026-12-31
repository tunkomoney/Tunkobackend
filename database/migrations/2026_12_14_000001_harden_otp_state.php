<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('otps', function (Blueprint $table): void {
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->index(['user_id', 'type', 'is_used', 'expires_at'], 'otps_user_purpose_state_index');
        });

        // Old OTPs were stored as plaintext and the old delivery path was a stub.
        // Preserve audit rows while invalidating and removing every legacy code.
        DB::table('otps')->update([
            'code' => 'invalidated',
            'is_used' => true,
            'attempts' => 0,
        ]);
    }

    public function down(): void
    {
        // OTP state cannot be safely restored to plaintext; retain invalidated rows.
        Schema::table('otps', function (Blueprint $table): void {
            $table->dropIndex('otps_user_purpose_state_index');
            $table->dropColumn(['attempts', 'sent_at', 'verified_at']);
        });
    }
};
