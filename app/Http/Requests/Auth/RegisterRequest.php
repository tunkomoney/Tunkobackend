<?php

namespace App\Http\Requests\Auth;

use App\Services\PhoneNumberService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class RegisterRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $country = strtolower(trim((string) $this->input('country')));

        $countries = [
            'nigeria' => 'Nigeria',
            'niger' => 'Niger',
            'niger republic' => 'Niger',
            'chad' => 'Chad',
        ];

        if (! isset($countries[$country])) {
            return;
        }

        $normalizedCountry = $countries[$country];

        $this->merge([
            'country' => $normalizedCountry,
        ]);

        $phone = $this->input('phone');

        if (! is_string($phone) || trim($phone) === '') {
            return;
        }

        try {
            $normalizedPhone = app(PhoneNumberService::class)
                ->normalizeForCountry($phone, $normalizedCountry);

            $this->merge([
                'phone' => $normalizedPhone,
            ]);
        } catch (InvalidArgumentException $exception) {
            // Preserve the original value for validation.
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'first_name' => [
                'required',
                'string',
                'max:100',
            ],

            'last_name' => [
                'required',
                'string',
                'max:100',
            ],

            'username' => [
                'required',
                'string',
                'max:50',
                'unique:users,username',
            ],

            'email' => [
                'required',
                'email',
                'unique:users,email',
            ],

            'phone' => [
                'bail',
                'required',
                'string',
                function ($attribute, $value, $fail) {
                    $country = $this->input('country');

                    if (! in_array($country, [
                        'Nigeria',
                        'Niger',
                        'Chad',
                    ], true)) {
                        return;
                    }

                    try {
                        app(PhoneNumberService::class)
                            ->normalizeForCountry($value, $country);
                    } catch (InvalidArgumentException $exception) {
                        $fail(
                            'Enter a valid phone number for the selected country.'
                        );
                    }
                },
                Rule::unique('users', 'phone'),
            ],

            'country' => [
                'required',
                'string',
                Rule::in(['Nigeria', 'Niger', 'Chad']),
            ],

            'password' => [
                'required',
                'confirmed',
                'min:8',
            ],

            'device_name' => [
                'nullable',
                'string',
            ],

            'referral_code' => [
                'nullable',
                'string',
            ],
        ];
    }
}
