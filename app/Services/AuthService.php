<?php

namespace App\Services;

use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

class AuthService
{
    /**
     * Register User
     */
    public function register(array $data): array
    {
        return DB::transaction(function () use ($data) {

            $user = User::create([
                'first_name'     => $data['first_name'],
                'last_name'      => $data['last_name'],
                'username'       => $data['username'],
                'email'          => $data['email'],
                'phone'          => $data['phone'],
                'country'        => $data['country'],
                'password'       => Hash::make($data['password']),
                'referral_code'  => $this->generateReferralCode(),
                'is_verified'    => false,
                'is_active'      => true,
            ]);

            if (! app(PhoneVerificationPolicy::class)->required()) {
                $user->forceFill(['phone_accepted_at' => now()])->save();
            }

            $walletNumber = $this->generateWalletNumber($user->phone);

            // Prevent two customers from receiving the same wallet number.
            if (Wallet::where('wallet_number', $walletNumber)->exists()) {
                throw ValidationException::withMessages([
                    'phone' => 'This national wallet number is already assigned. Please contact support.',
                ]);
            }

            Wallet::create([
                'user_id'        => $user->id,
                'wallet_number'  => $walletNumber,
                'balance'        => 0.00,
                'currency'       => $this->defaultCurrency($user->country),
                'is_active'      => true,
            ]);

            $device = $data['device_name'] ?? 'Tunko Web';

            $token = $user
                ->createToken($device)
                ->plainTextToken;

            return [
                'user'  => $user->fresh('wallet'),
                'token' => $token,
            ];
        });
    }

    /**
     * Generate wallet number using national phone format.
     * The international calling code is excluded.
     */
    private function generateWalletNumber(string $phone): string
    {
        $phoneUtil = PhoneNumberUtil::getInstance();

        $parsedPhone = $phoneUtil->parse($phone, null);

        $nationalNumber = $phoneUtil->format(
            $parsedPhone,
            PhoneNumberFormat::NATIONAL
        );

        // Keep digits only, including any national trunk prefix.
        return preg_replace('/\D+/', '', $nationalNumber);
    }

    /**
     * Login User
     */
    public function login(array $data): ?array
    {
        $login = trim($data['login']);

        // First check email and username.
        $user = User::where('email', $login)
            ->orWhere('username', $login)
            ->first();

        // If not found, try local or international phone formats.
        if (! $user) {
            $phoneCandidates = app(PhoneNumberService::class)
                ->normalizeLoginCandidates($login);

            if (! empty($phoneCandidates)) {
                $matchingUsers = User::whereIn(
                    'phone',
                    $phoneCandidates
                )->get();

                if ($matchingUsers->count() === 1) {
                    $user = $matchingUsers->first();
                }
            }
        }

        if (! $user) {
            return null;
        }

        if (! Hash::check($data['password'], $user->password)) {
            return null;
        }

        if (! $user->is_active) {
            return null;
        }

        $device = $data['device_name'] ?? 'TunkoWeb';

        $user->tokens()
            ->where('name', $device)
            ->delete();

        $token = $user
            ->createToken($device)
            ->plainTextToken;

        return [
            'user'  => $user->load('wallet'),
            'token' => $token,
        ];
    }

    /**
     * Logout User
     */
    public function logout(User $user): void
    {
        $user->currentAccessToken()?->delete();
    }

    /**
     * Generate Referral Code
     */
    private function generateReferralCode(): string
    {
        do {
            $code = 'TNK' . strtoupper(
                substr(bin2hex(random_bytes(4)), 0, 8)
            );
        } while (
            User::where('referral_code', $code)->exists()
        );

        return $code;
    }

    /**
     * Default Wallet Currency
     */
    private function defaultCurrency(string $country): string
    {
        return match (strtolower($country)) {
            'nigeria' => 'NGN',
            'niger',
            'mali' => 'XOF',
            'chad',
            'cameroon',
            'gabon',
            'equatorial guinea',
            'central african republic' => 'XAF',
            default => 'XAF',
        };
    }
}
