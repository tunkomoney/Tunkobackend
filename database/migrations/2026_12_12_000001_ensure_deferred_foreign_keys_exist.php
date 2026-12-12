<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->ensureForeignKey(
            'kycs',
            'reviewed_by',
            'admins',
            'id',
            'set null',
            'kycs_reviewed_by_foreign',
        );

        $this->ensureForeignKey(
            'exchange_rates',
            'from_country_id',
            'countries',
            'id',
            'cascade',
            'exchange_rates_from_country_id_foreign',
        );

        $this->ensureForeignKey(
            'exchange_rates',
            'to_country_id',
            'countries',
            'id',
            'cascade',
            'exchange_rates_to_country_id_foreign',
        );
    }

    private function ensureForeignKey(
        string $table,
        string $column,
        string $referencedTable,
        string $referencedColumn,
        string $deleteAction,
        string $name,
    ): void {
        if (!Schema::hasTable($table) || !Schema::hasTable($referencedTable)) {
            throw new RuntimeException("Cannot add {$name}: a referenced table is missing.");
        }

        if (!Schema::hasColumn($table, $column)) {
            throw new RuntimeException("Cannot add {$name}: {$table}.{$column} is missing.");
        }

        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            $columns = array_map('strtolower', $foreignKey['columns'] ?? []);

            if ($columns !== [strtolower($column)]) {
                continue;
            }

            $sameReference = strtolower($foreignKey['foreign_table'] ?? '') === strtolower($referencedTable)
                && array_map('strtolower', $foreignKey['foreign_columns'] ?? []) === [strtolower($referencedColumn)];

            if (!$sameReference) {
                throw new RuntimeException("Cannot add {$name}: {$table}.{$column} has a conflicting foreign key.");
            }

            return;
        }

        $hasOrphans = DB::table($table)
            ->whereNotNull($column)
            ->whereNotExists(function ($query) use ($table, $column, $referencedTable, $referencedColumn): void {
                $query->selectRaw('1')
                    ->from($referencedTable)
                    ->whereColumn($referencedTable.'.'.$referencedColumn, $table.'.'.$column);
            })
            ->exists();

        if ($hasOrphans) {
            throw new RuntimeException("Cannot add {$name}: orphaned {$table}.{$column} values exist.");
        }

        Schema::table($table, function (Blueprint $blueprint) use (
            $column,
            $referencedTable,
            $referencedColumn,
            $deleteAction,
            $name,
        ): void {
            $foreign = $blueprint->foreign($column, $name)
                ->references($referencedColumn)
                ->on($referencedTable);

            if ($deleteAction === 'set null') {
                $foreign->nullOnDelete();
            } else {
                $foreign->cascadeOnDelete();
            }
        });
    }

    public function down(): void
    {
        // Deliberately preserve these constraints on rollback for existing installations.
    }
};
