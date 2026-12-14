<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Otp\OtpSecurityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class PinController extends Controller
{
    public function __construct(private readonly OtpSecurityService $otp) {}

    private const MAX_PIN_ATTEMPTS = 5;
    /**
     * Create Transaction PIN
     */
    public function create(Request $request)
    {
        $request->validate([
            'pin' => ['required', 'digits:4', 'confirmed'],
        ]);

        $user = $request->user()->fresh();

        if (!empty($user->transaction_pin)) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction PIN already exists.',
            ], 422);
        }

        $user->update([
            'transaction_pin' => Hash::make($request->pin),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Transaction PIN created successfully.',
        ]);
    }

    /**
     * Verify Transaction PIN
     */
    public function verify(Request $request)
    {
        $request->validate([
            'pin' => ['required', 'digits:4'],
        ]);

        $user = $request->user()->fresh();
        $rateKey = 'pin:verify:'.$user->id;
        if (RateLimiter::tooManyAttempts($rateKey, self::MAX_PIN_ATTEMPTS)) {
            return response()->json(['success' => false, 'message' => 'Too many PIN attempts. Please try again later.'], 429);
        }

        if (empty($user->transaction_pin)) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction PIN has not been created.',
            ], 404);
        }

        if (!Hash::check($request->pin, $user->transaction_pin)) {
            RateLimiter::hit($rateKey, 900);
            return response()->json([
                'success' => false,
                'message' => 'Invalid transaction PIN.',
            ], 422);
        }

        RateLimiter::clear($rateKey);

        return response()->json([
            'success' => true,
            'message' => 'Transaction PIN verified successfully.',
        ]);
    }

    /**
     * Change Transaction PIN
     */
    public function change(Request $request)
    {
        $request->validate([
            'current_pin' => ['required', 'digits:4'],
            'new_pin' => ['required', 'digits:4', 'confirmed'],
        ]);

        $user = $request->user()->fresh();
        $rateKey = 'pin:change:'.$user->id;
        if (RateLimiter::tooManyAttempts($rateKey, self::MAX_PIN_ATTEMPTS)) {
            return response()->json(['success' => false, 'message' => 'Too many PIN attempts. Please try again later.'], 429);
        }

        if (empty($user->transaction_pin)) {
            return response()->json([
                'success' => false,
                'message' => 'Transaction PIN not found.',
            ], 404);
        }

        if (!Hash::check($request->current_pin, $user->transaction_pin)) {
            RateLimiter::hit($rateKey, 900);
            return response()->json([
                'success' => false,
                'message' => 'Current PIN is incorrect.',
            ], 422);
        }

        RateLimiter::clear($rateKey);

        if (Hash::check($request->new_pin, $user->transaction_pin)) {
            return response()->json([
                'success' => false,
                'message' => 'New PIN must be different from the current PIN.',
            ], 422);
        }

        $user->update([
            'transaction_pin' => Hash::make($request->new_pin),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Transaction PIN changed successfully.',
        ]);
    }

    /**
     * Reset Transaction PIN
     */
    public function reset(Request $request)
    {
        $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'otp' => ['required', 'digits:6'],
            'new_pin' => ['required', 'digits:4', 'confirmed'],
        ]);

        $result = $this->otp->resetPin(
            $request->user(),
            (string) $request->phone,
            (string) $request->otp,
            (string) $request->new_pin,
        );

        if ($result->status !== 'verified') {
            return response()->json([
                'success' => false,
                'message' => match ($result->status) {
                    'expired' => 'OTP has expired.',
                    'rate_limited' => 'Too many attempts. Please try again later.',
                    'verification_required' => 'OTP verification required.',
                    default => 'Invalid OTP or phone number.',
                },
            ], $result->status === 'rate_limited' ? 429 : 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Transaction PIN reset successfully.',
        ]);
    }
}
