<?php

namespace App\Services;

use InvalidArgumentException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Throwable;

class PhoneNumberService
{
    private PhoneNumberUtil $phoneUtil;

    private array $countries = [
        'nigeria' => [
            'region' => 'NG',
            'name' => 'Nigeria',
        ],
        'niger' => [
            'region' => 'NE',
            'name' => 'Niger',
        ],
        'niger republic' => [
            'region' => 'NE',
            'name' => 'Niger',
        ],
        'chad' => [
            'region' => 'TD',
            'name' => 'Chad',
        ],
    ];

    public function __construct()
    {
        $this->phoneUtil = PhoneNumberUtil::getInstance();
    }

    /**
     * Normalize a phone number and ensure it belongs
     * to the selected country.
     */
    public function normalizeForCountry(
        string $phone,
        string $country
    ): string {
        $countryKey = strtolower(trim($country));

        if (! isset($this->countries[$countryKey])) {
            throw new InvalidArgumentException(
                'Unsupported country. Select Nigeria, Niger or Chad.'
            );
        }

        $region = $this->countries[$countryKey]['region'];

        try {
            $number = $this->phoneUtil->parse(
                trim($phone),
                $region
            );

            if (! $this->phoneUtil->isValidNumber($number)) {
                throw new InvalidArgumentException(
                    'Enter a valid phone number.'
                );
            }

            $actualRegion = $this->phoneUtil
                ->getRegionCodeForNumber($number);

            if ($actualRegion !== $region) {
                throw new InvalidArgumentException(
                    'The phone number does not match the selected country.'
                );
            }

            return $this->phoneUtil->format(
                $number,
                PhoneNumberFormat::E164
            );
        } catch (InvalidArgumentException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new InvalidArgumentException(
                'Enter a valid phone number for the selected country.'
            );
        }
    }

    /**
     * Try to normalize a login phone number against
     * the three supported countries.
     *
     * Returns all possible E.164 candidates.
     */
    public function normalizeLoginCandidates(string $phone): array
    {
        $phone = trim($phone);

        $candidates = [];

        foreach (['NG', 'NE', 'TD'] as $region) {
            try {
                $number = $this->phoneUtil->parse(
                    $phone,
                    $region
                );

                if (! $this->phoneUtil->isValidNumber($number)) {
                    continue;
                }

                $actualRegion = $this->phoneUtil
                    ->getRegionCodeForNumber($number);

                if ($actualRegion !== $region) {
                    continue;
                }

                $formatted = $this->phoneUtil->format(
                    $number,
                    PhoneNumberFormat::E164
                );

                $candidates[] = $formatted;
            } catch (Throwable $exception) {
                continue;
            }
        }

        return array_values(array_unique($candidates));
    }
}