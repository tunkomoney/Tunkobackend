<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Otp\OtpDeliveryUnavailableException;
use App\Services\Otp\OtpSecurityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class PasswordController extends Controller
{
    public function forgot(Request $request, OtpSecurityService $otp)
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:32']]);
        if (!$otp->deliveryAvailable()) {
            return response()->json(['success' => false, 'message' => 'Password recovery is temporarily unavailable.'], 503);
        }

        $user = User::where('phone', $data['phone'])->first();
        if ($user) {
            try {
                $otp->send($user, OtpSecurityService::PURPOSE_PASSWORD_RESET);
            } catch (OtpDeliveryUnavailableException) {
                // Keep the response identical for existing and unknown accounts.
            }
        }

        return response()->json(['success' => true, 'message' => 'If an account matches, a recovery code will be sent.']);
    }

    public function reset(Request $request, OtpSecurityService $otp)
    {
        if (!$otp->deliveryAvailable()) {
            return response()->json(['success' => false, 'message' => 'Password recovery is temporarily unavailable.'], 503);
        }
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'otp' => ['required', 'digits:6'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);
        $user = User::where('phone', $data['phone'])->first();
        $result = $user ? $otp->resetPassword($user, $data['phone'], $data['otp'], $data['password']) : null;
        if (!$result || $result->status !== 'verified') {
            return response()->json(['success' => false, 'message' => 'Invalid or expired recovery code.'],
                $result?->status === 'rate_limited' ? 429 : 422);
        }
        return response()->json(['success' => true, 'message' => 'Password reset successful.']);
    }

    /**
     * Change password (logged in user)
     */
    public function change(Request $request)
    {
        $request->validate([
            'current_password' => ['required'],
            'password' => ['required', 'min:8', 'confirmed'],
        ]);

        $user = $request->user();

        if (!Hash::check(
            $request->current_password,
            $user->password
        )) {
            return response()->json([
                'success' => false,
                'message' => 'Current password is incorrect.',
            ], 422);
        }

        $user->update([
            'password' => Hash::make($request->password),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Password changed successfully.',
        ]);
    }
}
