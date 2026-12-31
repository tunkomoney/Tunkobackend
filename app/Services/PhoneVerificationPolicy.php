<?php

namespace App\Services;

use App\Models\User;

class PhoneVerificationPolicy
{
    public function required(): bool
    {
        return (bool) config('phone_verification.required', false);
    }

    public function describe(User $user): array
    {
        $verified = $user->phone_sms_verified_at !== null;
        $accepted = $user->phone_accepted_at !== null;

        return [
            'required' => $this->required(),
            'status' => $verified ? 'sms_verified' : ($this->required() ? 'required' : ($accepted ? 'automatically_accepted' : 'pending')),
            'sms_verified' => $verified,
            'automatically_accepted' => $accepted,
        ];
    }

    public function allows(User $user): bool
    {
        return ! $this->required() || $user->phone_sms_verified_at !== null;
    }
}
