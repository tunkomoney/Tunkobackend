<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(
        private AuthService $authService
    ) {}

    /**
     * Register
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $result = $this->authService->register(
            $request->validated()
        );

        $otpSent = false;
        if (app(\App\Services\PhoneVerificationPolicy::class)->required() && config('phone_verification.registration_sms_otp_enabled')) {
            try {
                $otpSent = app(\App\Services\Otp\OtpSecurityService::class)->send(
                    $result['user'], \App\Services\Otp\OtpSecurityService::PURPOSE_PHONE_VERIFICATION
                ) === 0;
            } catch (\App\Services\Otp\OtpDeliveryUnavailableException) {
                // The account remains pending until a real OTP is verified.
            }
        }

        return response()->json([
            'success' => true,
            'otp_sent' => $otpSent,
            'message' => 'Registration successful.',
            'token'   => $result['token'],
            'user'    => $result['user']->load('wallet'),
            'phone_verification' => app(\App\Services\PhoneVerificationPolicy::class)->describe($result['user']),
        ], 201);
    }

    /**
     * Login
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $result = $this->authService->login(
            $request->validated()
        );

        if (!$result) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid email, phone, username or password.',
            ], 401);
        }

        return response()->json([
            'success' => true,
            'message' => 'Login successful.',
            'token'   => $result['token'],
            'user'    => $result['user']->load('wallet'),
            'phone_verification' => app(\App\Services\PhoneVerificationPolicy::class)->describe($result['user']),
        ]);
    }

    /**
     * Current Authenticated User
     */
    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'user' => $request->user()->load('wallet'),
            'phone_verification' => app(\App\Services\PhoneVerificationPolicy::class)->describe($request->user()),
        ]);
    }

    /**
     * Logout
     */
    public function logout(Request $request): JsonResponse
    {
        if ($request->user()) {
            $this->authService->logout(
                $request->user()
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully.',
        ]);
    }
}