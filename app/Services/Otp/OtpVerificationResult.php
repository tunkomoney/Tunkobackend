<?php

namespace App\Services\Otp;

final readonly class OtpVerificationResult
{
    private function __construct(
        public string $status,
        public int $retryAfter = 0,
    ) {}

    public static function verified(): self { return new self('verified'); }
    public static function invalid(): self { return new self('invalid'); }
    public static function expired(): self { return new self('expired'); }
    public static function verificationRequired(): self { return new self('verification_required'); }
    public static function rateLimited(int $seconds): self { return new self('rate_limited', $seconds); }
}
