<?php

namespace App\Services\Otp;

use RuntimeException;

class UnconfiguredOtpDeliveryProvider implements OtpDeliveryProvider
{
    public function isConfigured(): bool
    {
        return false;
    }

    public function send(string $phone, string $code, string $purpose): void
    {
        throw new RuntimeException('OTP delivery provider is not configured.');
    }
}
