<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireVerifiedPhone
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! app(\App\Services\PhoneVerificationPolicy::class)->allows($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Verify your phone number before making financial transactions.',
                'code' => 'phone_verification_required',
                'phone' => $user?->phone,
                'phone_verification' => $user?->phone_verification,
            ], 403);
        }

        return $next($request);
    }
}
