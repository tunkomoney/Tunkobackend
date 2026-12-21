<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\OfficeTransfer;
use App\Models\WalletTransfer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TransferAttemptController extends Controller
{
    public function show(Request $request, string $kind, string $key): JsonResponse
    {
        $model = match ($kind) {
            'wallet' => WalletTransfer::class,
            'office' => OfficeTransfer::class,
            default => abort(404),
        };

        $transfer = $model::query()
            ->where('sender_id', $request->user()->id)
            ->where('idempotency_key', $key)
            ->first();

        if (!$transfer) {
            return response()->json(['success' => false, 'code' => 'attempt_not_found'], 404);
        }

        $data = [
            'reference' => $transfer->reference,
            'status' => $transfer->status,
            'amount' => $transfer->amount,
            'fee' => $transfer->fee,
            'total' => $transfer->total,
            'currency' => $transfer->currency,
            'idempotent_replay' => true,
        ];

        if ($kind === 'office') {
            $data['transfer_id'] = $transfer->id;
            $data['fees_included'] = $transfer->fees_included;
        }

        return response()->json(['success' => true, 'data' => $data]);
    }
}
