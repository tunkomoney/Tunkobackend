<?php

namespace App\Services;

use App\Models\Country;
use App\Models\ExchangeRate;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class ApprovedExchangeRate
{
    /** Rates express destination units per source unit. Same-currency transfers need no rate. */
    public function forDestination(User $sender, Country $destination, string $amount): string
    {
        $currency = strtoupper((string) $sender->wallet?->currency);
        $target = strtoupper((string) $destination->currency);
        if (!$destination->is_active || !preg_match('/^[A-Z]{3}$/', $currency) ||
            !preg_match('/^[A-Z]{3}$/', $target)) {
            $this->unavailable();
        }
        if ($currency === $target) {
            return '1';
        }
        $origin = Country::where('is_active', true)->where('currency', $currency)
            ->where(function ($q) use ($sender) {
                $name = strtolower(trim((string) $sender->country));
                $q->whereRaw('lower(name) = ?', [$name])->orWhereRaw('lower(iso2) = ?', [$name])
                    ->orWhereRaw('lower(iso3) = ?', [$name]);
            })->get();
        if ($origin->count() !== 1) {
            $this->unavailable();
        }
        $rate = ExchangeRate::where('is_active', true)->where('from_country_id', $origin->first()->id)
            ->where('to_country_id', $destination->id)->where('from_currency', $currency)
            ->where('to_currency', $target)->get();
        if ($rate->count() !== 1 || bccomp((string) $rate->first()->sell_rate, '0', 6) <= 0) {
            $this->unavailable();
        }
        if (bccomp($amount, (string) $rate->first()->minimum_amount, 2) < 0 ||
            bccomp($amount, (string) $rate->first()->maximum_amount, 2) > 0) {
            throw ValidationException::withMessages(['amount' => 'Amount is outside the approved rate limits.']);
        }
        return (string) $rate->first()->sell_rate;
    }

    public function convert(string $amount, string $rate, string $currency): string
    {
        $scale = TransferMoney::scale($currency);
        $product = bcmul($amount, $rate, $scale + 8);
        $half = $scale === 0 ? '0.5' : '0.'.str_repeat('0', $scale).'5';
        return bcadd($product, $half, $scale);
    }

    private function unavailable(): never
    {
        throw ValidationException::withMessages(['exchange_rate' => 'No approved exchange rate is available for this currency pair.']);
    }
}
