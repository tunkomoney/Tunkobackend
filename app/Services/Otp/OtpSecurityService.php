<?php

namespace App\Services\Otp;

use App\Models\Otp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class OtpSecurityService
{
    public const PURPOSE_PHONE_VERIFICATION = 'verification';

    public const PURPOSE_PIN_RESET = 'pin_reset';
    public const PURPOSE_PASSWORD_RESET = 'password_reset';

    public const OTP_TTL_MINUTES = 10;

    public const RESEND_COOLDOWN_SECONDS = 60;

    public const MAX_CODE_ATTEMPTS = 5;

    public function __construct(private readonly OtpDeliveryProvider $delivery) {}

    public function deliveryAvailable(): bool
    {
        return config('services.otp.enabled', false) && $this->delivery->isConfigured();
    }

    public function send(User $user, string $purpose): int
    {
        $this->assertPurpose($purpose);
        if (!config('services.otp.enabled', false) || !$this->delivery->isConfigured()) {
            throw new OtpDeliveryUnavailableException();
        }

        $rateKey = $this->sendRateKey($user, $purpose);
        if (RateLimiter::tooManyAttempts($rateKey, 3)) {
            return max(1, RateLimiter::availableIn($rateKey));
        }
        $code = (string) random_int(100000, 999999);

        [$retryAfter, $otp] = DB::transaction(function () use ($user, $purpose, $code, $rateKey): array {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (RateLimiter::tooManyAttempts($rateKey, 3)) {
                return [max(1, RateLimiter::availableIn($rateKey)), null];
            }

            $last = Otp::query()->where('user_id', $user->id)->where('type', $purpose)
                ->whereNotNull('sent_at')->latest('sent_at')->first();
            if ($last && $last->sent_at->copy()->addSeconds(self::RESEND_COOLDOWN_SECONDS)->isFuture()) {
                RateLimiter::hit($rateKey, 600);
                return [max(1, (int) now()->diffInSeconds($last->sent_at->copy()->addSeconds(self::RESEND_COOLDOWN_SECONDS), false)), null];
            }

            RateLimiter::hit($rateKey, 600);
            Otp::query()
                ->where('user_id', $user->id)
                ->where('type', $purpose)
                ->where('is_used', false)
                ->update(['is_used' => true]);

            $otp = Otp::create([
                'user_id' => $user->id,
                'phone' => $user->phone,
                'email' => $user->email,
                'code' => Hash::make($code),
                'type' => $purpose,
                'expires_at' => now()->addMinutes(self::OTP_TTL_MINUTES),
                'is_used' => false,
                'attempts' => 0,
                'sent_at' => now(),
                'verified_at' => null,
            ]);
            return [0, $otp];
        });

        if ($retryAfter > 0 || !$otp) {
            return $retryAfter;
        }

        try {
            $this->delivery->send($user->phone, $code, $purpose);
        } catch (\Throwable $exception) {
            $otp->forceFill(['is_used' => true])->save();
            Log::warning('OTP delivery failed.', [
                'provider' => get_class($this->delivery),
                'exception' => get_class($exception),
            ]);

            throw new OtpDeliveryUnavailableException();
        }

        return 0;
    }

    public function verify(User $user, string $code, string $purpose): OtpVerificationResult
    {
        $this->assertPurpose($purpose);
        $rateKey = $this->verifyRateKey($user, $purpose);
        if (RateLimiter::tooManyAttempts($rateKey, 10)) {
            return OtpVerificationResult::rateLimited(max(1, RateLimiter::availableIn($rateKey)));
        }

        RateLimiter::hit($rateKey, 600);

        return DB::transaction(function () use ($user, $code, $purpose): OtpVerificationResult {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $otp = Otp::query()
                ->where('user_id', $lockedUser->id)
                ->where('phone', $lockedUser->phone)
                ->where('type', $purpose)
                ->where('is_used', false)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (!$otp) {
                return OtpVerificationResult::invalid();
            }

            if ($otp->expires_at->isPast()) {
                $otp->forceFill(['is_used' => true])->save();

                return OtpVerificationResult::expired();
            }

            if ($otp->attempts >= self::MAX_CODE_ATTEMPTS) {
                $otp->forceFill(['is_used' => true])->save();

                return OtpVerificationResult::rateLimited(600);
            }

            $valid = Hash::check($code, $otp->code);
            $otp->attempts++;

            if (!$valid) {
                if ($otp->attempts >= self::MAX_CODE_ATTEMPTS) {
                    $otp->is_used = true;
                }
                $otp->save();

                return OtpVerificationResult::invalid();
            }

            $otp->verified_at = now();
            if ($purpose === self::PURPOSE_PHONE_VERIFICATION) {
                $otp->is_used = true;
                $lockedUser->forceFill(['phone_sms_verified_at' => now(), 'phone_accepted_at' => null])->save();
            }
            $otp->save();

            return OtpVerificationResult::verified();
        });
    }

    public function resetPin(User $user, string $phone, string $code, string $newPin): OtpVerificationResult
    {
        $this->assertPurpose(self::PURPOSE_PIN_RESET);
        if (!hash_equals((string) $user->phone, $phone)) {
            return OtpVerificationResult::invalid();
        }

        $rateKey = $this->verifyRateKey($user, self::PURPOSE_PIN_RESET).':reset';
        if (RateLimiter::tooManyAttempts($rateKey, 5)) {
            return OtpVerificationResult::rateLimited(max(1, RateLimiter::availableIn($rateKey)));
        }
        RateLimiter::hit($rateKey, 600);

        return DB::transaction(function () use ($user, $phone, $code, $newPin): OtpVerificationResult {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (!hash_equals((string) $lockedUser->phone, $phone)) {
                return OtpVerificationResult::invalid();
            }

            $otp = Otp::query()
                ->where('user_id', $lockedUser->id)
                ->where('phone', $lockedUser->phone)
                ->where('type', self::PURPOSE_PIN_RESET)
                ->where('is_used', false)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (!$otp) {
                return OtpVerificationResult::invalid();
            }
            if ($otp->expires_at->isPast()) {
                $otp->forceFill(['is_used' => true])->save();

                return OtpVerificationResult::expired();
            }
            if ($otp->attempts >= self::MAX_CODE_ATTEMPTS || !Hash::check($code, $otp->code)) {
                if ($otp->attempts < self::MAX_CODE_ATTEMPTS) {
                    $otp->attempts++;
                    if ($otp->attempts >= self::MAX_CODE_ATTEMPTS) {
                        $otp->is_used = true;
                    }
                    $otp->save();
                }

                return OtpVerificationResult::invalid();
            }
            if (!$otp->verified_at || $otp->verified_at->copy()->addMinutes(5)->isPast()) {
                return OtpVerificationResult::verificationRequired();
            }

            $otp->is_used = true;
            $otp->save();
            $lockedUser->forceFill(['transaction_pin' => Hash::make($newPin)])->save();

            return OtpVerificationResult::verified();
        });
    }

    public function resetPassword(User $user, string $phone, string $code, string $password): OtpVerificationResult
    {
        $rateKey = $this->verifyRateKey($user, self::PURPOSE_PASSWORD_RESET);
        if (RateLimiter::tooManyAttempts($rateKey, 10)) {
            return OtpVerificationResult::rateLimited(max(1, RateLimiter::availableIn($rateKey)));
        }
        RateLimiter::hit($rateKey, 600);

        return DB::transaction(function () use ($user, $phone, $code, $password): OtpVerificationResult {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (!hash_equals((string) $locked->phone, $phone)) {
                return OtpVerificationResult::invalid();
            }
            $otp = Otp::query()->where('user_id', $locked->id)->where('phone', $locked->phone)
                ->where('type', self::PURPOSE_PASSWORD_RESET)->where('is_used', false)
                ->latest('id')->lockForUpdate()->first();
            if (!$otp) {
                return OtpVerificationResult::invalid();
            }
            if ($otp->expires_at->isPast()) {
                $otp->forceFill(['is_used' => true])->save();
                return OtpVerificationResult::expired();
            }
            if ($otp->attempts >= self::MAX_CODE_ATTEMPTS || !Hash::check($code, $otp->code)) {
                if ($otp->attempts < self::MAX_CODE_ATTEMPTS) {
                    $otp->attempts++;
                }
                $otp->is_used = $otp->attempts >= self::MAX_CODE_ATTEMPTS;
                $otp->save();
                return OtpVerificationResult::invalid();
            }
            $otp->forceFill(['is_used' => true, 'verified_at' => now()])->save();
            $locked->forceFill(['password' => Hash::make($password), 'remember_token' => null])->save();
            $locked->tokens()->delete();
            return OtpVerificationResult::verified();
        });
    }

    private function sendRateKey(User $user, string $purpose): string
    {
        return "otp:send:{$user->id}:{$purpose}";
    }

    private function verifyRateKey(User $user, string $purpose): string
    {
        return "otp:verify:{$user->id}:{$purpose}";
    }

    private function assertPurpose(string $purpose): void
    {
        if (!in_array($purpose, [self::PURPOSE_PHONE_VERIFICATION, self::PURPOSE_PIN_RESET, self::PURPOSE_PASSWORD_RESET], true)) {
            throw new \InvalidArgumentException('Unsupported OTP purpose.');
        }
    }
}
