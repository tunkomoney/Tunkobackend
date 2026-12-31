<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $wallet = $user->wallet;
        $currency = $wallet?->currency;

        $transactions = Transaction::where(
            'user_id',
            $user->id
        );

        $recentTransactions = $transactions
            ->clone()
            ->latest()
            ->take(5)
            ->get();

        $totalSent = Transaction::where(
            'user_id',
            $user->id
        )
        ->whereIn('type', [
            'wallet_transfer',
            'airtime',
            'data',
            'debit',
        ])
        ->where('status', 'success')
        ->when($currency, fn ($query) => $query->where('meta->currency', $currency), fn ($query) => $query->whereRaw('1 = 0'))
        ->sum('amount');

        $totalReceived = Transaction::where(
            'user_id',
            $user->id
        )
        ->whereIn('type', [
            'wallet_received',
            'credit',
        ])
        ->where('status', 'success')
        ->when($currency, fn ($query) => $query->where('meta->currency', $currency), fn ($query) => $query->whereRaw('1 = 0'))
        ->sum('amount');

        $transactionCount = Transaction::where(
            'user_id',
            $user->id
        )->count();

        $beneficiaryCount = $user->beneficiaries()->count();

        return response()->json([
            "success" => true,

            "user" => [
                "id" => $user->id,
                "first_name" => $user->first_name,
                "last_name" => $user->last_name,
                "full_name" => $user->full_name,
                "email" => $user->email,
                "phone" => $user->phone,
                "is_verified" => (bool) $user->is_verified,
            ],

            "wallet" => [
                "wallet_number" => $wallet?->wallet_number,
                "balance" => $wallet?->balance ?? 0,
                "currency" => $currency,
                "is_active" => (bool) ($wallet?->is_active),
            ],

            "stats" => [
                "total_sent" => $totalSent,
                "total_received" => $totalReceived,
                "transactions" => $transactionCount,
                "beneficiaries" => $beneficiaryCount,
            ],

            "recent_transactions" => $recentTransactions,

            "exchange_rates" => \App\Models\ExchangeRate::where('is_active', true)
                ->get(['from_currency', 'to_currency', 'sell_rate'])
                ->map(fn ($rate) => ['from' => $rate->from_currency, 'to' => $rate->to_currency, 'rate' => $rate->sell_rate]),

            "notifications" => 0,

            "kyc_status" => optional($user->kyc)->status
                ?? "not_submitted",
        ]);
    }
}
