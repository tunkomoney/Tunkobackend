<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Otp\OtpDeliveryUnavailableException;
use App\Services\Otp\OtpSecurityService;
use Illuminate\Http\Request;

class OtpController extends Controller
{
    public function __construct(private readonly OtpSecurityService $otp) {}

    public function send(Request $request)
    {
        try {
            $retry = $this->otp->send($request->user(), OtpSecurityService::PURPOSE_PHONE_VERIFICATION);
        } catch (OtpDeliveryUnavailableException) {
            return response()->json(['success' => false, 'message' => 'Phone verification is temporarily unavailable.'], 503);
        }

        if ($retry > 0) {
            return response()->json(['success' => false, 'message' => 'Please wait before requesting another code.', 'retry_after' => $retry], 429);
        }

        return response()->json(['success' => true, 'message' => 'OTP sent successfully.']);
    }

    public function verify(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'digits:6']]);
        $result = $this->otp->verify($request->user(), $data['code'], OtpSecurityService::PURPOSE_PHONE_VERIFICATION);

        if ($result->status === 'verified') {
            return response()->json(['success' => true, 'message' => 'OTP verified successfully.']);
        }

        $status = $result->status === 'rate_limited' ? 429 : 422;
        return response()->json(['success' => false, 'message' => match ($result->status) {
            'expired' => 'OTP has expired.',
            'rate_limited' => 'Too many attempts. Please try again later.',
            default => 'Invalid OTP.',
        }], $status);
    }

    public function sendPinReset(Request $request)
    {
        try {
            $retry = $this->otp->send($request->user(), OtpSecurityService::PURPOSE_PIN_RESET);
        } catch (OtpDeliveryUnavailableException) {
            return response()->json(['success' => false, 'message' => 'PIN reset is temporarily unavailable.'], 503);
        }

        if ($retry > 0) {
            return response()->json(['success' => false, 'message' => 'Please wait before requesting another code.', 'retry_after' => $retry], 429);
        }

        return response()->json(['success' => true, 'message' => 'OTP sent successfully.']);
    }

    public function verifyPinReset(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'digits:6']]);
        $result = $this->otp->verify($request->user(), $data['code'], OtpSecurityService::PURPOSE_PIN_RESET);
        if ($result->status !== 'verified') {
            return response()->json(['success' => false, 'message' => $result->status === 'expired' ? 'OTP has expired.' : 'Invalid OTP.'], $result->status === 'rate_limited' ? 429 : 422);
        }
        return response()->json(['success' => true, 'message' => 'OTP verified successfully.']);
    }
}
