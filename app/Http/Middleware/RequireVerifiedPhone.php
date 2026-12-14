<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireVerifiedPhone
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->user()?->is_verified) {
            return response()->json([
                'success' => false,
                'message' => 'Verify your phone number before making financial transactions.',
                'code' => 'phone_verification_required',
            ], 403);
        }

        return $next($request);
    }
}
