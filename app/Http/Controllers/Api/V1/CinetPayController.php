<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CinetPay\Services\CinetPayPaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class CinetPayController extends Controller
{
    public function __construct(
        protected CinetPayPaymentService $paymentService
    ) {}

    /**
     * Initialize Payment
     */
    public function initialize(Request $request)
    {
        $request->validate([
            'amount' => [
                'required',
                'numeric',
                'min:100',
            ],
        ]);

        try {

            $payment = $this->paymentService->initialize(
                $request->user(),
                $request->amount
            );

            return response()->json([
                'success' => true,
                'message' => 'Payment initialized successfully.',
                'data' => $payment,
            ]);

        } catch (Throwable $e) {

            Log::warning('CinetPay initialization failed.', ['exception' => get_class($e)]);

            return response()->json([
                'success' => false,
                'message' => 'Payment could not be initialized. Please try again later.',
            ], 422);

        }
    }

    /**
     * Verify Payment
     */
    public function verify(Request $request)
    {
        $request->validate([
            'reference' => 'required|string',
        ]);

        try {

            $transaction = $this->paymentService->verifyForUser($request->user(), $request->reference);

            return response()->json([
                'success' => true,
                'data' => [
                    'reference' => $transaction->reference,
                    'amount' => $transaction->amount,
                    'currency' => $transaction->currency,
                    'status' => $transaction->status,
                ],
            ]);

        } catch (Throwable $e) {

            Log::warning('CinetPay verification rejected.', ['exception' => get_class($e)]);

            return response()->json([
                'success' => false,
                'message' => 'Payment could not be verified. Please check the reference and try again.',
            ], 422);

        }
    }

    /**
     * Webhook
     */
    public function webhook(Request $request)
    {
        try {

            $request->validate(['transaction_id' => ['required', 'string', 'max:100']]);
            $this->paymentService->processWebhook((string) $request->input('transaction_id'));

            return response()->json([
                'success' => true,
            ]);

        } catch (Throwable $e) {

            Log::warning('CinetPay callback rejected.', ['exception' => get_class($e)]);

            return response()->json([
                'success' => false,
            ], 500);

        }
    }
}
