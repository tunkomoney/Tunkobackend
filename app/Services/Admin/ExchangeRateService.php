<?php

namespace App\Services\Admin;

use App\Models\AuditLog;
use App\Models\Country;
use App\Models\ExchangeRate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExchangeRateService
{
    public function index(array $filters)
    {
        $query = ExchangeRate::query();
        foreach (['from_currency', 'to_currency', 'from_country_id', 'to_country_id', 'is_active'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        return $query->orderByDesc('id')->paginate($filters['per_page'] ?? 20);
    }

    public function save(array $data, int $adminId, ?ExchangeRate $rate = null): ExchangeRate
    {
        return DB::transaction(function () use ($data, $adminId, $rate) {
            // Lock countries in a consistent order to serialize edits of a pair.
            $countries = Country::whereIn('id', [$data['from_country_id'], $data['to_country_id']])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $from = $countries->get($data['from_country_id']);
            $to = $countries->get($data['to_country_id']);
            if (!$from || !$to || !$from->is_active || !$to->is_active ||
                strtoupper($from->currency) !== $data['from_currency'] ||
                strtoupper($to->currency) !== $data['to_currency']) {
                throw ValidationException::withMessages(['country_pair' => 'Choose active countries matching the currency pair.']);
            }
            $current = $rate ? ExchangeRate::whereKey($rate->id)->lockForUpdate()->firstOrFail() : new ExchangeRate();
            if ($data['is_active'] && ExchangeRate::where('from_country_id', $from->id)
                ->where('to_country_id', $to->id)->where('is_active', true)
                ->when($current->exists, fn ($q) => $q->whereKeyNot($current->id))->exists()) {
                throw ValidationException::withMessages(['is_active' => 'An active rate already exists for this country pair.']);
            }
            $before = $current->exists ? $current->getAttributes() : null;
            $current->forceFill($data)->save();
            $this->audit($adminId, $before ? 'updated' : 'created', $current, $before);
            return $current->fresh();
        });
    }

    public function deactivate(ExchangeRate $rate, int $adminId): ExchangeRate
    {
        return DB::transaction(function () use ($rate, $adminId) {
            $current = ExchangeRate::whereKey($rate->id)->lockForUpdate()->firstOrFail();
            $before = $current->getAttributes();
            $current->forceFill(['is_active' => false])->save();
            $this->audit($adminId, 'deactivated', $current, $before);
            return $current->fresh();
        });
    }

    private function audit(int $adminId, string $action, ExchangeRate $rate, ?array $before): void
    {
        AuditLog::create([
            'admin_id' => $adminId, 'module' => 'exchange_rates', 'action' => $action,
            'description' => 'Exchange rate '.$rate->id.' '.$action,
            'old_values' => $before,
            'new_values' => array_merge($rate->getAttributes(), ['rate_id' => $rate->id, 'effective_at' => now()->toIso8601String()]),
        ]);
    }

    public function history(ExchangeRate $rate)
    {
        return AuditLog::where('module', 'exchange_rates')->where('new_values->rate_id', (string) $rate->id)
            ->orderByDesc('id')->paginate(20);
    }
}
