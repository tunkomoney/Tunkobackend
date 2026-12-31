<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('exchange_rates')) {
            $required = ['id', 'from_country_id', 'to_country_id', 'from_currency', 'to_currency',
                'buy_rate', 'sell_rate', 'fee', 'minimum_amount', 'maximum_amount',
                'is_active', 'created_at', 'updated_at'];
            if (!Schema::hasColumns('exchange_rates', $required)) {
                throw new RuntimeException('Existing exchange_rates schema is incomplete. Review it before recording this migration.');
            }
            if (\Illuminate\Support\Facades\DB::connection()->getDriverName() === 'pgsql') {
                $columns = collect(Schema::getColumns('exchange_rates'))->keyBy('name');
                $expected = [
                    'id' => 'bigint', 'from_country_id' => 'bigint', 'to_country_id' => 'bigint',
                    'from_currency' => 'character varying(3)', 'to_currency' => 'character varying(3)',
                    'buy_rate' => 'numeric(18,6)', 'sell_rate' => 'numeric(18,6)',
                    'fee' => 'numeric(18,2)', 'minimum_amount' => 'numeric(18,2)',
                    'maximum_amount' => 'numeric(18,2)', 'is_active' => 'boolean',
                ];
                foreach ($expected as $name => $type) {
                    if (($columns[$name]['type'] ?? null) !== $type || ($columns[$name]['nullable'] ?? true)) {
                        throw new RuntimeException("Existing exchange_rates column {$name} needs review.");
                    }
                }
            }
            return;
        }

        Schema::create('exchange_rates', function (Blueprint $table) {

    $table->id();

    $table->foreignId('from_country_id');

    $table->foreignId('to_country_id');

    $table->string('from_currency',3);

    $table->string('to_currency',3);

    $table->decimal('buy_rate',18,6);

    $table->decimal('sell_rate',18,6);

    $table->decimal('fee',18,2)->default(0);

    $table->decimal('minimum_amount',18,2)->default(0);

    $table->decimal('maximum_amount',18,2)->default(100000000);

    $table->boolean('is_active')->default(true);

    $table->timestamps();

});
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Preserve existing exchange-rate records when rolling back migration history.
    }
};
