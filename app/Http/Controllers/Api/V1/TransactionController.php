<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Airtime;
use App\Models\DataPurchase;
use App\Models\Deposit;
use App\Models\OfficeTransfer;
use App\Models\Transaction;
use App\Models\Transfer;
use App\Models\Voucher;
use App\Models\Wallet;
use App\Models\WalletTransfer;
use App\Models\Withdrawal;
use Illuminate\Pagination\Cursor;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class TransactionController extends Controller
{
    /**
     * Get authenticated user's recent transactions.
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'paginate' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'cursor' => ['sometimes', 'string', 'max:512'],
            'type' => ['sometimes', 'string', 'in:deposit,withdrawal,transfer,airtime,data,bill_payment,voucher,refund'],
        ]);

        $query = $request->user()->transactions();
        if (isset($validated['type'])) {
            $query->where('type', $validated['type']);
        }

        $paginationRequested = $request->boolean('paginate')
            || array_key_exists('per_page', $validated)
            || array_key_exists('cursor', $validated)
            || array_key_exists('type', $validated);

        if (!$paginationRequested) {
            $transactions = $query
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->take(10)
                ->get();

            return response()->json([
                'success' => true,
                'transactions' => $transactions,
            ]);
        }

        $cursor = null;
        if (isset($validated['cursor'])) {
            try {
                $cursor = Cursor::fromEncoded($validated['cursor']);
            } catch (\Throwable) {
                $cursor = null;
            }
            if (!$cursor) {
                throw ValidationException::withMessages([
                    'cursor' => 'The pagination cursor is invalid.',
                ]);
            }
        }

        $perPage = (int) ($validated['per_page'] ?? 10);
        $page = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate($perPage, ['*'], 'cursor', $cursor);

        return response()->json([
            'success' => true,
            'transactions' => $page->items(),
            'meta' => [
                'pagination' => [
                    'per_page' => $page->perPage(),
                    'has_more' => $page->hasMorePages(),
                    'next_cursor' => $page->nextCursor()?->encode(),
                ],
            ],
        ]);
    }

    /**
     * Get authenticated user's transaction receipt.
     */
    public function receipt(Request $request, string $reference)
    {
        $user = $request->user();
        $transaction = $user
            ->transactions()
            ->with('user.wallet')
            ->where('reference', $reference)
            ->first();

        if (!$transaction) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction receipt not found.',
            ], 404);
        }

        return $this->receiptForTransaction($transaction);
    }

    // Call only after the caller has authorized access to this transaction.
    public function receiptForTransaction(Transaction $transaction)
    {
        $transaction->loadMissing('user.wallet');
        $user = $transaction->user;
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Transaction receipt not found.'], 404);
        }
        $reference = $transaction->reference;
        $userId = (int) $user->getKey();
        $meta = is_array($transaction->meta) ? $transaction->meta : [];
        $kind = null;
        $record = null;
        $sender = null;
        $recipient = null;
        $destinationOffice = null;
        $collectionStatus = null;
        $collectionCompletedAt = null;
        $amountReceived = null;
        $receivingCurrency = null;
        $exchangeRate = null;
        $completedAt = null;
        $product = null;
        $walletNumber = $transaction->user?->wallet?->wallet_number;

        $amount = $transaction->getAttribute('amount');
        $fee = $transaction->getAttribute('fee');
        $total = $transaction->getAttribute('total');
        $currency = $transaction->getAttribute('currency') ?: Arr::get($meta, 'currency');
        $status = $transaction->getAttribute('status');
        $direction = Arr::get($meta, 'direction');
        $paymentMethod = $transaction->getAttribute('payment_method')
            ?: Arr::get($meta, 'payment_method');

        if (in_array($transaction->type, ['transfer', 'wallet_transfer'], true)) {
            $walletTransfer = WalletTransfer::query()
                ->with(['sender', 'recipient', 'senderWallet', 'recipientWallet'])
                ->where('reference', $reference)
                ->where(function ($query) use ($userId) {
                    $query->where('sender_id', $userId)
                        ->orWhere('recipient_id', $userId);
                })
                ->first();

            $officeTransfer = OfficeTransfer::query()
                ->with(['sender', 'destinationOffice', 'destinationCountry'])
                ->where('reference', $reference)
                ->where('sender_id', $userId)
                ->first();

            $legacyTransfer = Transfer::query()
                ->with(['sender', 'recipient'])
                ->where('reference', $reference)
                ->where('user_id', $userId)
                ->first();

            $matches = array_filter([
                'wallet_transfer' => $walletTransfer,
                'office_transfer' => $officeTransfer,
                'transfer' => $legacyTransfer,
            ]);

            if (count($matches) > 1) {
                return response()->json([
                    'success' => false,
                    'code' => 'receipt_source_ambiguous',
                    'message' => 'This transaction has conflicting linked records.',
                ], 409);
            }

            if ($walletTransfer) {
                $kind = 'wallet_transfer';
                $record = $walletTransfer;
                $isSender = $userId === (int) $walletTransfer->sender_id;
                $amount = $walletTransfer->getAttribute('amount');
                $currency = $walletTransfer->getAttribute('currency');
                $status = $walletTransfer->getAttribute('status');
                $direction = $isSender ? 'debit' : 'credit';
                $fee = $isSender
                    ? $walletTransfer->getAttribute('fee')
                    : $transaction->getAttribute('fee');
                $total = $isSender
                    ? $walletTransfer->getAttribute('total')
                    : $transaction->getAttribute('total');
                $sender = $this->safeParty(
                    $walletTransfer->sender,
                    $walletTransfer->senderWallet
                );
                $recipient = $this->safeParty(
                    $walletTransfer->recipient,
                    $walletTransfer->recipientWallet
                );
                $walletNumber = $isSender
                    ? $walletTransfer->senderWallet?->wallet_number
                    : $walletTransfer->recipientWallet?->wallet_number;

                if ($this->isCompleted($status)) {
                    $amountReceived = $walletTransfer->getAttribute('amount');
                    $receivingCurrency = $walletTransfer->getAttribute('currency');
                    $completedAt = $walletTransfer->getAttribute('completed_at');
                }
            } elseif ($officeTransfer) {
                $kind = 'office_transfer';
                $record = $officeTransfer;
                $amount = $officeTransfer->getAttribute('amount');
                $fee = $officeTransfer->getAttribute('fee');
                $total = $officeTransfer->getAttribute('total');
                $currency = $officeTransfer->getAttribute('currency');
                $status = $officeTransfer->getAttribute('status');
                $direction = 'debit';
                $sender = $this->safeParty($officeTransfer->sender);
                $recipient = [
                    'name' => trim(
                        (string) $officeTransfer->recipient_first_name . ' '
                        . (string) $officeTransfer->recipient_last_name
                    ),
                    'phone' => $this->mask($officeTransfer->recipient_phone),
                ];
                $destinationOffice = $officeTransfer->destinationOffice ? [
                    'id' => $officeTransfer->destinationOffice->id,
                    'name' => $officeTransfer->destinationOffice->name,
                    'address' => $officeTransfer->destinationOffice->address,
                    'city' => $officeTransfer->destination_city
                        ?: $officeTransfer->destinationOffice->city,
                    'country' => $officeTransfer->destinationCountry?->name
                        ?: $officeTransfer->destinationOffice->country,
                ] : [
                    'city' => $officeTransfer->destination_city,
                    'country' => $officeTransfer->destinationCountry?->name,
                ];
                $collectionStatus = $status;
                if ($this->isCompleted($status)) {
                    $amountReceived = $officeTransfer->getAttribute('amount');
                    $receivingCurrency = $officeTransfer->getAttribute('currency');
                    $completedAt = $officeTransfer->getAttribute('completed_at');
                    $collectionCompletedAt = $completedAt;
                }
            } elseif ($legacyTransfer) {
                $kind = 'transfer';
                $record = $legacyTransfer;
                $amount = $legacyTransfer->getAttribute('send_amount');
                $fee = $legacyTransfer->getAttribute('fee');
                $total = $legacyTransfer->getAttribute('total');
                $status = $legacyTransfer->getAttribute('status');
                $direction = 'debit';
                $sender = $this->safeParty($legacyTransfer->sender);
                $recipient = $this->safeParty($legacyTransfer->recipient);
                $receivingCurrency = $legacyTransfer->getAttribute('destination_currency');
                $exchangeRate = $legacyTransfer->getAttribute('exchange_rate');
                if ($this->isCompleted($status)) {
                    $amountReceived = $legacyTransfer->getAttribute('receive_amount');
                }
            }
        } else {
            switch ($transaction->type) {
                case 'deposit':
                    $kind = 'deposit';
                    $direction = 'credit';
                    $record = Deposit::query()
                        ->with('wallet')
                        ->where('user_id', $userId)
                        ->where('reference', $reference)
                        ->first();
                    if ($record) {
                        $paymentMethod = $record->getAttribute('payment_method')
                            ?: $record->getAttribute('gateway');
                        $walletNumber = $record->wallet?->wallet_number ?: $walletNumber;
                        $direction = 'credit';
                    }
                    break;

                case 'withdrawal':
                    $kind = 'withdrawal';
                    $direction = 'debit';
                    $record = Withdrawal::query()
                        ->with('wallet')
                        ->where('user_id', $userId)
                        ->where('reference', $reference)
                        ->first();
                    if ($record) {
                        $paymentMethod = $record->getAttribute('provider');
                        $walletNumber = $record->wallet?->wallet_number ?: $walletNumber;
                        $direction = 'debit';
                    }
                    break;

                case 'airtime':
                    $kind = 'airtime';
                    $direction = 'debit';
                    $record = Airtime::query()
                        ->where('user_id', $userId)
                        ->where('reference', $reference)
                        ->first();
                    if ($record) {
                        $paymentMethod = $record->getAttribute('provider');
                        $direction = 'debit';
                        $country = $record->getAttribute('country');
                        if (!$country && method_exists($record, 'country')) {
                            $country = $record->country()->first()?->name;
                        }
                        $recipient = [
                            'name' => $record->getAttribute('network'),
                            'phone' => $this->mask($record->getAttribute('phone')),
                        ];
                        $product = [
                            'name' => $record->getAttribute('network'),
                            'network' => $record->getAttribute('network'),
                            'country' => $country,
                        ];
                    }
                    break;

                case 'data':
                    $kind = 'data';
                    $direction = 'debit';
                    $record = DataPurchase::query()
                        ->with('country')
                        ->where('user_id', $userId)
                        ->where('reference', $reference)
                        ->first();
                    if ($record) {
                        $paymentMethod = $record->getAttribute('provider');
                        $direction = 'debit';
                        $recipient = [
                            'name' => trim(
                                (string) $record->getAttribute('network') . ' '
                                . (string) $record->getAttribute('bundle')
                            ),
                            'phone' => $this->mask($record->getAttribute('phone')),
                        ];
                        $product = [
                            'name' => $record->getAttribute('bundle'),
                            'network' => $record->getAttribute('network'),
                            'country' => $record->country?->name,
                        ];
                    }
                    break;

                case 'voucher':
                    $kind = 'voucher';
                    $direction = 'debit';
                    $record = Voucher::query()
                        ->where('user_id', $userId)
                        ->where(function ($query) use ($reference) {
                            $query->where('reference', $reference)
                                ->orWhere('purchase_reference', $reference);
                        })
                        ->first();
                    if ($record) {
                        $paymentMethod = $record->getAttribute('provider');
                        $direction = 'debit';
                        $productName = $record->getAttribute('product_name')
                            ?: $record->getAttribute('network_name');
                        $recipient = ['name' => $productName];
                        $product = [
                            'name' => $productName,
                            'network' => $record->getAttribute('network_name'),
                            'country' => $record->getAttribute('country_code'),
                        ];
                    }
                    break;

                case 'bill_payment':
                    $kind = 'bill_payment';
                    $direction = 'debit';
                    break;
            }

            if ($record) {
                $amount = $record->getAttribute('amount') ?? $amount;
                $fee = $record->getAttribute('fee') ?? $fee;
                $total = $record->getAttribute('total') ?? $total;
                $currency = $record->getAttribute('currency')
                    ?: Arr::get($meta, 'currency')
                    ?: $transaction->getAttribute('currency');
                $status = $record->getAttribute('status') ?: $status;
                $completedAt = $record->getAttribute('completed_at');
            }
        }

        if ($record && $kind === 'transfer') {
            $currency = $record->getAttribute('currency')
                ?: Arr::get($meta, 'currency')
                ?: $transaction->getAttribute('currency');
        }

        $currency = $currency ?: Arr::get($meta, 'currency');
        $direction = in_array($direction, ['debit', 'credit'], true)
            ? $direction
            : null;

        $missing = [];
        if (in_array($transaction->type, ['transfer', 'wallet_transfer'], true)
            && !$record) {
            $missing[] = 'source_record';
        }
        foreach ([
            'transaction_id' => $transaction->getKey(),
            'reference' => $transaction->getAttribute('reference'),
            'type' => $transaction->getAttribute('type'),
            'direction' => $direction,
            'amount' => $amount,
            'fee' => $fee,
            'total' => $total,
            'currency' => $currency,
            'status' => $status,
            'date' => $transaction->getAttribute('created_at'),
        ] as $field => $value) {
            if ($value === null || $value === '') {
                $missing[] = $field;
            }
        }

        if (in_array($kind, ['wallet_transfer', 'office_transfer'], true)
            && $this->isCompleted($status)) {
            if ($amountReceived === null) {
                $missing[] = 'amount_received';
            }
            if (!$receivingCurrency) {
                $missing[] = 'receiving_currency';
            }
        }

        if ($kind === 'transfer' && $this->isCompleted($status)) {
            foreach ([
                'amount_received' => $amountReceived,
                'receiving_currency' => $receivingCurrency,
                'exchange_rate' => $exchangeRate,
            ] as $field => $value) {
                if ($value === null || $value === '') {
                    $missing[] = $field;
                }
            }
        }

        if ($missing) {
            return response()->json([
                'success' => false,
                'code' => 'receipt_data_incomplete',
                'message' => 'Saved transaction data is incomplete for a receipt.',
                'missing_fields' => array_values(array_unique($missing)),
            ], 422);
        }

        $userWalletNumber = $this->mask($walletNumber);
        $userEmail = $this->maskEmail($transaction->user?->email);

        return response()->json([
            'success' => true,
            'message' => 'Transaction receipt loaded successfully.',
            'data' => [
                'transaction_id' => $transaction->getKey(),
                'reference' => $transaction->reference,
                'amount' => $amount,
                'fee' => $fee,
                'total' => $total,
                'status' => $status,
                'type' => $transaction->type,
                'receipt_type' => $kind ?: $transaction->type,
                'direction' => $direction,
                'payment_method' => $paymentMethod,
                'date' => $transaction->created_at,
                'created_at' => $transaction->created_at,
                'completed_at' => $completedAt,
                'description' => $transaction->description,
                'currency' => $currency,
                'amount_received' => $amountReceived,
                'receiving_currency' => $receivingCurrency,
                'exchange_rate' => $exchangeRate,
                'sender' => $sender,
                'recipient' => $recipient,
                'destination_office' => $destinationOffice,
                'collection_status' => $collectionStatus,
                'collection_completed_at' => $collectionCompletedAt,
                'product' => $product,
                'wallet_number' => $userWalletNumber,
                'user' => [
                    'name' => $transaction->user?->full_name,
                    'email' => $userEmail,
                ],
            ],
        ]);
    }

    private function safeParty($person, ?Wallet $wallet = null): ?array
    {
        if (!$person) {
            return null;
        }

        $name = $person->getAttribute('full_name');
        if (!$name) {
            $name = trim(
                (string) $person->getAttribute('first_name') . ' '
                . (string) $person->getAttribute('last_name')
            );
        }

        return [
            'name' => $name ?: null,
            'phone' => $this->mask($person->getAttribute('phone')),
            'email' => $this->maskEmail($person->getAttribute('email')),
            'wallet_number' => $this->mask($wallet?->wallet_number),
        ];
    }

    private function mask(?string $value): ?string
    {
        if (!$value) {
            return null;
        }

        $length = mb_strlen($value);
        if ($length <= 4) {
            return str_repeat('•', $length);
        }

        return str_repeat('•', $length - 4) . mb_substr($value, -4);
    }

    private function maskEmail(?string $email): ?string
    {
        if (!$email) {
            return null;
        }

        if (!str_contains($email, '@')) {
            return $this->mask($email);
        }

        [$local, $domain] = explode('@', $email, 2);
        if ($local === '' || $domain === '') {
            return $this->mask($email);
        }

        return mb_substr($local, 0, 1)
            . str_repeat('•', max(2, mb_strlen($local) - 1))
            . '@' . $domain;
    }

    private function isCompleted(?string $status): bool
    {
        return in_array(strtolower((string) $status), [
            'completed',
            'success',
            'successful',
        ], true);
    }
}
