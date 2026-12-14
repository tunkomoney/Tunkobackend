<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('vouchers', 'idempotency_key')) {
            Schema::table('vouchers', function (Blueprint $table) {
                $table->string('idempotency_key', 128)->nullable();
                $table->string('request_hash', 64)->nullable();
                $table->unique(['user_id', 'idempotency_key'], 'vouchers_user_id_idempotency_key_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('vouchers', 'idempotency_key')) {
            Schema::table('vouchers', function (Blueprint $table) {
                $table->dropUnique('vouchers_user_id_idempotency_key_unique');
                $table->dropColumn(['idempotency_key', 'request_hash']);
            });
        }
    }
};
