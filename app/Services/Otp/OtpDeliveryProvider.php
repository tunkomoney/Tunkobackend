<?php

namespace App\Services\Otp;

interface OtpDeliveryProvider
{
    public function isConfigured(): bool;

    public function send(string $phone, string $code, string $purpose): void;
}
