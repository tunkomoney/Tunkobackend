<?php

namespace App\Services\CinetPay\Services;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\CinetPay\Client\CinetPayClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class CinetPayPaymentService
{
    public function __construct(private readonly CinetPayClient $client) {}

    public function initialize(User $user, float $amount): array
    {
        $wallet = $user->wallet()->firstOrFail();
        $currency = strtoupper((string) config('cinetpay.currency'));
        if ($currency === '' || strtoupper((string) $wallet->currency) !== $currency) {
            throw new RuntimeException('Wallet currency is not supported by CinetPay.');
        }
        $reference = 'TNK-'.strtoupper(Str::random(16));
        WalletTransaction::create([
            'wallet_id' => $wallet->id,
            'user_id' => $user->id,
            'reference' => $reference,
            'type' => 'deposit',
            'amount' => $amount,
            'fee' => 0,
            'total' => $amount,
            'currency' => strtoupper((string) config('cinetpay.currency')),
            'status' => 'pending',
            'payment_gateway' => 'cinetpay',
            'description' => 'Wallet Deposit',
        ]);

        try {
            $provider = $this->client->initialize([
            'transaction_id' => $reference,
            'amount' => $amount,
            'customer_name' => $user->first_name,
            'customer_surname' => $user->last_name,
            'customer_email' => $user->email,
            'customer_phone_number' => $user->phone,
            'customer_address' => '',
            'customer_city' => '',
            'customer_country' => '',
            'customer_state' => '',
            'customer_zip_code' => '',
            'description' => 'Tunko Wallet Funding',
            ]);
            if (($provider['code'] ?? null) !== '201'
                || !filter_var($provider['data']['payment_url'] ?? null, FILTER_VALIDATE_URL)) {
                throw new RuntimeException('Provider did not return a valid checkout URL.');
            }
            // The provider does not guarantee an echoed transaction ID. Return
            // the server-created reference for authenticated verification.
            return array_merge($provider, ['reference' => $reference]);
        } catch (\Throwable $exception) {
            WalletTransaction::query()->where('reference', $reference)
                ->where('status', 'pending')->update(['status' => 'failed']);
            throw $exception;
        }
    }

    public function verifyForUser(User $user, string $reference): WalletTransaction
    {
        $transaction = WalletTransaction::query()
            ->where('reference', $reference)
            ->where('user_id', $user->id)
            ->where('payment_gateway', 'cinetpay')
            ->where('type', 'deposit')
            ->firstOrFail();

        return $this->verifyAndCredit($transaction);
    }

    public function processWebhook(string $reference): WalletTransaction
    {
        $transaction = WalletTransaction::query()
            ->where('reference', $reference)
            ->where('payment_gateway', 'cinetpay')
            ->where('type', 'deposit')
            ->firstOrFail();

        return $this->verifyAndCredit($transaction);
    }

    private function verifyAndCredit(WalletTransaction $transaction): WalletTransaction
    {
        if ($transaction->status === 'success') {
            return $transaction;
        }
        if ($transaction->status !== 'pending') {
            throw new RuntimeException('Payment is not eligible for verification.');
        }

        // CinetPay's supported legacy callback flow requires a server-side
        // /payment/check call. A browser/callback payload never authorizes credit.
        $provider = $this->client->verify($transaction->reference);
        $data = $provider['data'] ?? [];
        $providerReference = (string) ($data['transaction_id'] ?? '');
        $providerAmount = $data['amount'] ?? null;
        $providerCurrency = strtoupper((string) ($data['currency'] ?? ''));
        $providerStatus = strtoupper((string) ($data['status'] ?? $data['payment_status'] ?? ''));

        if (($provider['code'] ?? null) !== '00'
            || !hash_equals($transaction->reference, $providerReference)
            || !is_numeric($providerAmount)
            || number_format((float) $providerAmount, 2, '.', '') !== number_format((float) $transaction->amount, 2, '.', '')
            || $providerCurrency !== strtoupper((string) $transaction->currency)
            || !in_array($providerStatus, ['ACCEPTED', 'SUCCESS', 'SUCCEEDED'], true)) {
            throw new RuntimeException('Provider payment details do not match the pending transaction.');
        }

        return DB::transaction(function () use ($transaction): WalletTransaction {
            $locked = WalletTransaction::query()->whereKey($transaction->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'success') {
                return $locked;
            }
            if ($locked->status !== 'pending') {
                throw new RuntimeException('Payment is not eligible for credit.');
            }

            $wallet = Wallet::query()->whereKey($locked->wallet_id)
                ->where('user_id', $locked->user_id)
                ->lockForUpdate()->firstOrFail();
            $wallet->increment('balance', $locked->amount);
            $locked->update(['status' => 'success', 'completed_at' => now()]);

            return $locked->fresh();
        });
    }
}
